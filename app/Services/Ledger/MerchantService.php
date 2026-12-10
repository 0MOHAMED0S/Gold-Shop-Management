<?php

namespace App\Services\Ledger;

use App\Enums\LedgerAccountRole;
use App\Exceptions\InactiveAccountException;
use App\Exceptions\LedgerException;
use App\Exceptions\TenantContextException;
use App\Models\BusinessPeriod;
use App\Models\Merchant;
use App\Models\Shop;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Ledger\LedgerBranchProvenance;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Support\Facades\DB;

class MerchantService
{
    public function __construct(
        private readonly LedgerAccountService $ledgerAccountService,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Create a shop-level merchant and provision its gold & money payable accounts atomically.
     *
     * Canonical lock order: shops -> users -> merchants.
     *
     * @param  array<string, mixed>  $data
     */
    public function createMerchant(OperatingContext $context, array $data, User $actor): Merchant
    {
        return DB::transaction(function () use ($context, $data, $actor): Merchant {
            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->with('settings')->lockForUpdate()->findOrFail($context->shopId);

            if (! $lockedShop->isOperational()) {
                throw TenantContextException::inactiveShop();
            }

            $lockedActor = $this->lockAndValidateActor($lockedShop, $actor);

            $code = strtoupper(trim((string) $data['code']));
            $exists = Merchant::withTrashed()
                ->where('shop_id', $lockedShop->id)
                ->where('code', $code)
                ->exists();

            if ($exists) {
                throw LedgerException::duplicateDocumentNumber('Merchant code', $code);
            }

            $merchant = Merchant::query()->create([
                'shop_id' => $lockedShop->id,
                'code' => $code,
                'name' => trim((string) $data['name']),
                'phone' => isset($data['phone']) ? trim((string) $data['phone']) : null,
                'email' => isset($data['email']) ? strtolower(trim((string) $data['email'])) : null,
                'address' => isset($data['address']) ? trim((string) $data['address']) : null,
                'notes' => isset($data['notes']) ? trim((string) $data['notes']) : null,
                'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
                'created_by' => $lockedActor->id,
            ]);

            $this->ledgerAccountService->ensureSystemAccounts($lockedShop);
            $this->ledgerAccountService->ensureMerchantPayableAccounts($lockedShop, $merchant);

            $this->auditLogger->log(
                action: 'ledger.merchant.created',
                auditable: $merchant,
                shopId: $lockedShop->id,
                actor: $lockedActor,
                newValues: [
                    'code' => $merchant->code,
                    'name' => $merchant->name,
                    'is_active' => $merchant->is_active,
                ],
            );

            return $merchant->fresh(['ledgerAccounts']);
        }, 5);
    }

    /**
     * Update mutable merchant contact/status fields.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateMerchant(OperatingContext $context, Merchant $merchant, array $data, User $actor): Merchant
    {
        return DB::transaction(function () use ($context, $merchant, $data, $actor): Merchant {
            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->lockForUpdate()->findOrFail($context->shopId);

            if (! $lockedShop->isOperational()) {
                throw TenantContextException::inactiveShop();
            }

            $lockedActor = $this->lockAndValidateActor($lockedShop, $actor);

            /** @var Merchant|null $lockedMerchant */
            $lockedMerchant = Merchant::query()
                ->where('shop_id', $lockedShop->id)
                ->where('id', $merchant->id)
                ->lockForUpdate()
                ->first();

            if ($lockedMerchant === null) {
                throw LedgerException::merchantNotFound();
            }

            $oldValues = $lockedMerchant->only(['name', 'phone', 'email', 'address', 'notes', 'is_active']);

            $updates = [];
            foreach (['name', 'phone', 'email', 'address', 'notes'] as $field) {
                if (array_key_exists($field, $data)) {
                    $val = $data[$field];
                    $updates[$field] = $val !== null ? ($field === 'email' ? strtolower(trim((string) $val)) : trim((string) $val)) : null;
                }
            }

            if (array_key_exists('is_active', $data)) {
                $updates['is_active'] = (bool) $data['is_active'];
            }

            if ($updates !== []) {
                $lockedMerchant->update($updates);
            }

            $this->auditLogger->log(
                action: 'ledger.merchant.updated',
                auditable: $lockedMerchant,
                shopId: $lockedShop->id,
                actor: $lockedActor,
                oldValues: $oldValues,
                newValues: $lockedMerchant->only(['name', 'phone', 'email', 'address', 'notes', 'is_active']),
            );

            return $lockedMerchant->fresh(['ledgerAccounts']);
        }, 5);
    }

    /**
     * Generate a 100% ledger-derived merchant statement from immutable journal_lines (LEDGER-005, F-P3-12).
     *
     * Aggregate merchant balances remain complete and mathematically reconciled at shop level;
     * for branch-restricted viewers, entries originating from unauthorized branches have their
     * identifying metadata and descriptions redacted while preserving exact running balances.
     *
     * @return array<string, mixed>
     */
    public function getStatement(
        OperatingContext $context,
        Merchant $merchant,
        ?BusinessPeriod $asOfPeriod = null,
        ?User $viewer = null,
    ): array {
        if ((int) $merchant->shop_id !== $context->shopId) {
            throw LedgerException::merchantNotFound();
        }

        if ($asOfPeriod !== null && (int) $asOfPeriod->shop_id !== $context->shopId) {
            throw LedgerException::invalidOperation('Business period does not belong to this shop.', 403);
        }

        $upToPeriodNumber = $asOfPeriod !== null ? (int) $asOfPeriod->period_number : null;

        $query = DB::table('journal_lines as jl')
            ->join('ledger_accounts as la', 'la.id', '=', 'jl.ledger_account_id')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->join('business_periods as bp', 'bp.id', '=', 'je.business_period_id')
            ->where('jl.shop_id', $context->shopId)
            ->where('jl.merchant_id', $merchant->id)
            ->whereIn('la.account_role', [
                LedgerAccountRole::MERCHANT_PAYABLE_GOLD->value,
                LedgerAccountRole::MERCHANT_PAYABLE_MONEY->value,
            ]);

        if ($upToPeriodNumber !== null) {
            $query->where('bp.period_number', '<=', $upToPeriodNumber);
        }

        $rows = $query
            ->groupBy(
                'je.id',
                'je.entry_number',
                'je.entry_type',
                'je.business_period_id',
                'bp.period_number',
                'bp.business_date',
                'je.source_type',
                'je.source_id',
                'je.reversed_entry_id',
                'je.description',
                'je.posted_at'
            )
            ->orderBy('bp.period_number')
            ->orderBy('je.id')
            ->selectRaw(
                'je.id as journal_entry_id, je.entry_number, je.entry_type, je.business_period_id, bp.period_number, bp.business_date, '
                .'je.source_type, je.source_id, je.reversed_entry_id, je.description, je.posted_at, '
                .'COALESCE(SUM(CASE WHEN la.account_role = ? THEN jl.debit_mg ELSE 0 END), 0) AS gold_debit_mg, '
                .'COALESCE(SUM(CASE WHEN la.account_role = ? THEN jl.credit_mg ELSE 0 END), 0) AS gold_credit_mg, '
                .'COALESCE(SUM(CASE WHEN la.account_role = ? THEN jl.debit_piasters ELSE 0 END), 0) AS money_debit_piasters, '
                .'COALESCE(SUM(CASE WHEN la.account_role = ? THEN jl.credit_piasters ELSE 0 END), 0) AS money_credit_piasters',
                [
                    LedgerAccountRole::MERCHANT_PAYABLE_GOLD->value,
                    LedgerAccountRole::MERCHANT_PAYABLE_GOLD->value,
                    LedgerAccountRole::MERCHANT_PAYABLE_MONEY->value,
                    LedgerAccountRole::MERCHANT_PAYABLE_MONEY->value,
                ]
            )
            ->get();

        $restrictByBranch = $viewer !== null && $context->hasBranches && ! $viewer->hasAllBranchesAccess();
        $authorizedBranchIds = $restrictByBranch
            ? LedgerBranchProvenance::authorizedBranchIdsForUser($viewer, $context->shopId)
            : [];
        $entryBranchMap = $restrictByBranch && $rows->isNotEmpty()
            ? LedgerBranchProvenance::resolveJournalEntriesBranchIds(
                $context->shopId,
                $rows->pluck('journal_entry_id')->map(static fn ($id): int => (int) $id)->all()
            )
            : [];

        $runningGoldMg = 0;
        $runningMoneyPiasters = 0;
        $redactedOtherBranchEntriesCount = 0;
        $entries = [];

        foreach ($rows as $row) {
            $journalEntryId = (int) $row->journal_entry_id;
            $goldDebit = (int) $row->gold_debit_mg;
            $goldCredit = (int) $row->gold_credit_mg;
            $goldDelta = $goldCredit - $goldDebit;
            $runningGoldMg += $goldDelta;

            $moneyDebit = (int) $row->money_debit_piasters;
            $moneyCredit = (int) $row->money_credit_piasters;
            $moneyDelta = $moneyCredit - $moneyDebit;
            $runningMoneyPiasters += $moneyDelta;

            $isRedactedOtherBranch = $restrictByBranch && ! LedgerBranchProvenance::userCanAccessBranches(
                user: $viewer,
                shopHasBranches: true,
                requiredBranchIds: $entryBranchMap[$journalEntryId] ?? [],
                preloadedAuthorizedBranchIds: $authorizedBranchIds,
            );

            if ($isRedactedOtherBranch) {
                $redactedOtherBranchEntriesCount++;
            }

            $entries[] = [
                'journal_entry_id' => $isRedactedOtherBranch ? null : $journalEntryId,
                'entry_number' => $isRedactedOtherBranch ? null : (string) $row->entry_number,
                'entry_type' => (string) $row->entry_type,
                'business_period_id' => (int) $row->business_period_id,
                'period_number' => (int) $row->period_number,
                'business_date' => (string) $row->business_date,
                'source_type' => $isRedactedOtherBranch ? null : $row->source_type,
                'source_id' => $isRedactedOtherBranch ? null : ($row->source_id !== null ? (int) $row->source_id : null),
                'reversed_entry_id' => $isRedactedOtherBranch ? null : ($row->reversed_entry_id !== null ? (int) $row->reversed_entry_id : null),
                'description' => $isRedactedOtherBranch ? 'Other branch ledger movement (redacted)' : (string) $row->description,
                'is_redacted_other_branch' => $isRedactedOtherBranch,
                'gold_debit_mg' => $goldDebit,
                'gold_credit_mg' => $goldCredit,
                'gold_delta_mg' => $goldDelta,
                'running_gold_payable_mg' => $runningGoldMg,
                'money_debit_piasters' => $moneyDebit,
                'money_credit_piasters' => $moneyCredit,
                'money_delta_piasters' => $moneyDelta,
                'running_money_payable_piasters' => $runningMoneyPiasters,
                'posted_at' => (string) $row->posted_at,
            ];
        }

        $derivedBalances = $this->ledgerAccountService->deriveMerchantBalances(
            shopId: $context->shopId,
            merchantId: (int) $merchant->id,
            upToPeriodNumber: $upToPeriodNumber,
        );

        $trialBalance = $this->ledgerAccountService->verifyShopTrialBalance($context->shopId, $upToPeriodNumber);

        return [
            'merchant' => [
                'id' => (int) $merchant->id,
                'uuid' => $merchant->uuid,
                'code' => $merchant->code,
                'name' => $merchant->name,
                'is_active' => (bool) $merchant->is_active,
            ],
            'as_of_period' => $asOfPeriod !== null ? [
                'id' => (int) $asOfPeriod->id,
                'period_number' => (int) $asOfPeriod->period_number,
                'business_date' => $asOfPeriod->business_date->toDateString(),
                'status' => $asOfPeriod->status->value,
            ] : null,
            'balances' => [
                'gold_payable_mg' => $derivedBalances['gold_payable_mg'],
                'gold_payable_by_karat' => $derivedBalances['gold_payable_by_karat'],
                'money_payable_piasters' => $derivedBalances['money_payable_piasters'],
            ],
            'branch_scope_filtered' => $restrictByBranch,
            'redacted_other_branch_entries_count' => $redactedOtherBranchEntriesCount,
            'reconciled_with_lines' => $runningGoldMg === $derivedBalances['gold_payable_mg']
                && array_sum($derivedBalances['gold_payable_by_karat']) === $derivedBalances['gold_payable_mg']
                && $runningMoneyPiasters === $derivedBalances['money_payable_piasters'],
            'trial_balance_verified' => $trialBalance['is_balanced'],
            'entries_count' => count($entries),
            'entries' => $entries,
        ];
    }

    private function lockAndValidateActor(Shop $lockedShop, User $actor): User
    {
        /** @var User|null $lockedActor */
        $lockedActor = User::query()
            ->where('shop_id', $lockedShop->id)
            ->where('id', $actor->id)
            ->lockForUpdate()
            ->first();

        if ($lockedActor === null || ! $lockedActor->isTenantUser()) {
            throw TenantContextException::missingTenantEmployee();
        }

        if (! $lockedActor->is_active) {
            throw new InactiveAccountException('Your user account is inactive.');
        }

        return $lockedActor;
    }
}
