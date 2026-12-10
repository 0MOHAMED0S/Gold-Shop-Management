<?php

namespace App\Services\Ledger;

use App\Enums\BusinessPeriodStatus;
use App\Enums\LedgerAccountRole;
use App\Exceptions\InactiveAccountException;
use App\Exceptions\LedgerException;
use App\Exceptions\TenantContextException;
use App\Models\BusinessPeriod;
use App\Models\DailyClosing;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Merchant;
use App\Models\Shop;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Recovery\DurableOperationRecorder;
use App\Support\Ledger\LedgerBranchProvenance;
use App\Support\Tenancy\OperatingContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\DB;

class BusinessPeriodService
{
    private readonly DurableOperationRecorder $durableOperationRecorder;

    public function __construct(
        private readonly LedgerAccountService $ledgerAccountService,
        private readonly AuditLogger $auditLogger,
        ?DurableOperationRecorder $durableOperationRecorder = null,
    ) {
        $this->durableOperationRecorder = $durableOperationRecorder ?? app(DurableOperationRecorder::class);
    }

    /**
     * Open a new business period for the shop.
     *
     * Canonical lock order: shops -> users -> business_periods (latest FOR UPDATE).
     *
     * @param  array<string, mixed>  $data
     */
    public function openPeriod(OperatingContext $context, array $data, User $actor): BusinessPeriod
    {
        return DB::transaction(function () use ($context, $data, $actor): BusinessPeriod {
            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->lockForUpdate()->findOrFail($context->shopId);

            if (! $lockedShop->isOperational()) {
                throw TenantContextException::inactiveShop();
            }

            $lockedActor = $this->lockAndValidateActor($lockedShop, $actor);

            /** @var BusinessPeriod|null $latestPeriod */
            $latestPeriod = BusinessPeriod::query()
                ->where('shop_id', $lockedShop->id)
                ->orderByDesc('period_number')
                ->lockForUpdate()
                ->first();

            if ($latestPeriod !== null && $latestPeriod->status !== BusinessPeriodStatus::CLOSED) {
                throw LedgerException::openBusinessPeriodExists((int) $latestPeriod->period_number);
            }

            $businessDate = $this->resolveNextBusinessDate($lockedShop, $latestPeriod, $data['business_date'] ?? null);
            $nextNumber = $latestPeriod !== null ? ((int) $latestPeriod->period_number + 1) : 1;

            $period = BusinessPeriod::query()->create([
                'shop_id' => $lockedShop->id,
                'period_number' => $nextNumber,
                'business_date' => $businessDate->toDateString(),
                'status' => BusinessPeriodStatus::OPEN,
                'opened_by' => $lockedActor->id,
                'opened_at' => now(),
                'notes' => isset($data['notes']) ? trim((string) $data['notes']) : null,
            ]);

            $this->auditLogger->log(
                action: 'ledger.period.opened',
                auditable: $period,
                shopId: $lockedShop->id,
                actor: $lockedActor,
                newValues: [
                    'period_number' => (int) $period->period_number,
                    'business_date' => $period->business_date->toDateString(),
                    'status' => $period->status->value,
                ],
            );

            return $period->fresh(['dailyClosing']);
        }, 5);
    }

    /**
     * Resolve and lock the active open business period inside an existing locked Shop transaction.
     */
    public function resolveAndLockOpenPeriod(
        Shop $lockedShop,
        ?int $requestedPeriodId = null,
        bool $throwIfNoPeriods = true,
    ): ?BusinessPeriod {
        if ($requestedPeriodId !== null) {
            /** @var BusinessPeriod|null $requested */
            $requested = BusinessPeriod::query()
                ->where('shop_id', $lockedShop->id)
                ->where('id', $requestedPeriodId)
                ->lockForUpdate()
                ->first();

            if ($requested === null) {
                throw LedgerException::invalidOperation('Requested business period does not exist in this shop.', 422);
            }

            if ($requested->status !== BusinessPeriodStatus::OPEN) {
                throw LedgerException::businessPeriodClosed();
            }

            return $requested;
        }

        /** @var BusinessPeriod|null $latest */
        $latest = BusinessPeriod::query()
            ->where('shop_id', $lockedShop->id)
            ->orderByDesc('period_number')
            ->lockForUpdate()
            ->first();

        if ($latest === null) {
            if ($throwIfNoPeriods) {
                throw LedgerException::noOpenBusinessPeriod();
            }

            return null;
        }

        if ($latest->status !== BusinessPeriodStatus::OPEN) {
            throw LedgerException::businessPeriodClosed();
        }

        return $latest;
    }

    /**
     * Close the active (or targeted) business period atomically, generating an immutable DailyClosing snapshot.
     *
     * Canonical lock order: shops -> [optional beforeCloseGuard, e.g. recovery_runs] -> users -> business_periods (FOR UPDATE).
     *
     * @param  array<string, mixed>  $data
     * @param  (Closure(Shop): void)|null  $beforeCloseGuard  Optional transactional guard executed immediately after Shop lock
     * @param  (Closure(DailyClosing, BusinessPeriod): void)|null  $afterCloseWithinTransaction  Optional callback executed inside the exact same InnoDB transaction before commit
     * @return array{closed_period: BusinessPeriod, daily_closing: DailyClosing, next_period: ?BusinessPeriod}
     */
    public function closePeriod(
        OperatingContext $context,
        ?BusinessPeriod $targetPeriod,
        array $data,
        User $actor,
        bool $suppressDurableLogAppend = false,
        ?CarbonInterface $closedAtOverride = null,
        ?Closure $beforeCloseGuard = null,
        ?Closure $afterCloseWithinTransaction = null,
    ): array {
        return DB::transaction(function () use (
            $context,
            $targetPeriod,
            $data,
            $actor,
            $suppressDurableLogAppend,
            $closedAtOverride,
            $beforeCloseGuard,
            $afterCloseWithinTransaction
        ): array {
            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->with('settings')->lockForUpdate()->findOrFail($context->shopId);

            if ($beforeCloseGuard !== null) {
                $beforeCloseGuard($lockedShop);
            }

            if (! $lockedShop->isOperational()) {
                throw TenantContextException::inactiveShop();
            }

            $lockedActor = $this->lockAndValidateActor($lockedShop, $actor);

            if ($targetPeriod !== null) {
                /** @var BusinessPeriod|null $lockedPeriod */
                $lockedPeriod = BusinessPeriod::query()
                    ->where('shop_id', $lockedShop->id)
                    ->where('id', $targetPeriod->id)
                    ->lockForUpdate()
                    ->first();

                if ($lockedPeriod === null) {
                    throw LedgerException::invalidOperation('Business period does not belong to this shop.', 404);
                }
            } else {
                /** @var BusinessPeriod|null $lockedPeriod */
                $lockedPeriod = BusinessPeriod::query()
                    ->where('shop_id', $lockedShop->id)
                    ->orderByDesc('period_number')
                    ->lockForUpdate()
                    ->first();

                if ($lockedPeriod === null) {
                    throw LedgerException::noOpenBusinessPeriod();
                }
            }

            if ($lockedPeriod->status !== BusinessPeriodStatus::OPEN) {
                throw LedgerException::periodAlreadyClosed((int) $lockedPeriod->period_number);
            }

            $snapshot = $this->buildPeriodSnapshot($lockedShop->id, $lockedPeriod);

            if (! $snapshot['trial_balance']['is_balanced']) {
                throw LedgerException::invalidOperation(
                    'Cannot close business period: ledger trial balance is not balanced.',
                    409
                );
            }

            $closedAt = $closedAtOverride ?? now();

            $lockedPeriod->update([
                'status' => BusinessPeriodStatus::CLOSED,
                'closed_by' => $lockedActor->id,
                'closed_at' => $closedAt,
                'notes' => isset($data['notes']) ? trim((string) $data['notes']) : $lockedPeriod->notes,
            ]);

            $merchantStatements = $snapshot['merchant_statements'];
            $summaryPayload = [
                'period_number' => (int) $lockedPeriod->period_number,
                'business_date' => $lockedPeriod->business_date->toDateString(),
                'trial_balance' => $snapshot['trial_balance'],
                'journal_entries_count' => $snapshot['journal_entries_count'],
                'invoices_count' => $snapshot['invoices_count'],
                'invoices_total_piasters' => $snapshot['invoices_total_piasters'],
                'total_merchant_payable_gold_mg' => $snapshot['total_merchant_payable_gold_mg'],
                'total_merchant_payable_money_piasters' => $snapshot['total_merchant_payable_money_piasters'],
            ];

            $checksum = $this->computeLedgerIntegrityHash($lockedShop->id, $lockedPeriod, $snapshot);

            $dailyClosing = DailyClosing::query()->create([
                'shop_id' => $lockedShop->id,
                'business_period_id' => $lockedPeriod->id,
                'period_number' => (int) $lockedPeriod->period_number,
                'business_date' => $lockedPeriod->business_date->toDateString(),
                'journal_entries_count' => $snapshot['journal_entries_count'],
                'invoices_count' => $snapshot['invoices_count'],
                'invoices_total_piasters' => $snapshot['invoices_total_piasters'],
                'total_merchant_payable_gold_mg' => $snapshot['total_merchant_payable_gold_mg'],
                'total_merchant_payable_money_piasters' => $snapshot['total_merchant_payable_money_piasters'],
                'merchant_statements' => $merchantStatements,
                'summary_payload' => $summaryPayload,
                'snapshot_checksum' => $checksum,
                'closed_by' => $lockedActor->id,
                'closed_at' => $closedAt,
                'created_at' => $closedAt,
            ]);

            $nextPeriod = null;
            if ((bool) ($lockedShop->settings?->auto_open_next_period_on_close ?? false)) {
                $nextDate = CarbonImmutable::parse($lockedPeriod->business_date->toDateString())->addDay();
                $nextPeriod = BusinessPeriod::query()->create([
                    'shop_id' => $lockedShop->id,
                    'period_number' => (int) $lockedPeriod->period_number + 1,
                    'business_date' => $nextDate->toDateString(),
                    'status' => BusinessPeriodStatus::OPEN,
                    'opened_by' => $lockedActor->id,
                    'opened_at' => $closedAt,
                    'notes' => 'Auto-opened upon period close per shop_settings.',
                ]);
            }

            $this->auditLogger->log(
                action: 'ledger.period.closed',
                auditable: $lockedPeriod,
                shopId: $lockedShop->id,
                actor: $lockedActor,
                newValues: [
                    'period_number' => (int) $lockedPeriod->period_number,
                    'business_date' => $lockedPeriod->business_date->toDateString(),
                    'daily_closing_id' => (int) $dailyClosing->id,
                    'snapshot_checksum' => $checksum,
                    'journal_entries_count' => $snapshot['journal_entries_count'],
                    'total_merchant_payable_gold_mg' => $snapshot['total_merchant_payable_gold_mg'],
                    'total_merchant_payable_money_piasters' => $snapshot['total_merchant_payable_money_piasters'],
                    'auto_opened_next_period_id' => $nextPeriod?->id,
                ],
            );

            if ($afterCloseWithinTransaction !== null) {
                $afterCloseWithinTransaction($dailyClosing, $lockedPeriod);
            }

            // Phase 5 (DR-Q1, DR-Q6): Capture durable daily closing strictly AFTER InnoDB commit.
            if (! $suppressDurableLogAppend) {
                $this->durableOperationRecorder->scheduleDailyClosingCapture(
                    shopId: (int) $lockedShop->id,
                    dailyClosingId: (int) $dailyClosing->id,
                );
            }

            return [
                'closed_period' => $lockedPeriod->fresh(['dailyClosing']),
                'daily_closing' => $dailyClosing,
                'next_period' => $nextPeriod,
            ];
        }, 5);
    }

    /**
     * Return immutable closed-day statement (verified live against immutable journal_lines) or live open period statement.
     *
     * For branch-restricted viewers, unauthorized-branch period entries are redacted on response projection
     * while preserving exact aggregate balances and immutable snapshot integrity verification (F-P3-12).
     *
     * @return array<string, mixed>
     */
    public function getPeriodStatement(
        OperatingContext $context,
        BusinessPeriod $period,
        ?int $merchantId = null,
        ?User $viewer = null,
    ): array {
        if ((int) $period->shop_id !== $context->shopId) {
            throw LedgerException::invalidOperation('Business period does not belong to this shop.', 403);
        }

        if ($period->isClosed()) {
            /** @var DailyClosing $closing */
            $closing = DailyClosing::query()
                ->where('shop_id', $context->shopId)
                ->where('business_period_id', $period->id)
                ->firstOrFail();

            $recomputed = $this->buildPeriodSnapshot($context->shopId, $period);
            $recomputedChecksum = $this->computeLedgerIntegrityHash($context->shopId, $period, $recomputed);
            $storedChecksum = $this->computeStoredClosingIntegrityHash($closing);

            $statements = $closing->merchant_statements ?? [];
            if ($merchantId !== null) {
                $statements = array_values(array_filter(
                    $statements,
                    static fn (array $row): bool => (int) ($row['merchant_id'] ?? 0) === $merchantId
                ));
            }

            [$statements, $branchScopeFiltered, $redactedCount] = $this->redactPeriodStatementsForViewer(
                $context,
                $statements,
                $viewer
            );

            return [
                'business_period' => [
                    'id' => (int) $period->id,
                    'period_number' => (int) $period->period_number,
                    'business_date' => $period->business_date->toDateString(),
                    'status' => $period->status->value,
                    'opened_at' => $period->opened_at?->toIso8601String(),
                    'closed_at' => $period->closed_at?->toIso8601String(),
                ],
                'is_closed' => true,
                'daily_closing_id' => (int) $closing->id,
                'snapshot_checksum' => $closing->snapshot_checksum,
                'integrity_verified' => hash_equals($closing->snapshot_checksum, $recomputedChecksum)
                    && $storedChecksum !== null
                    && hash_equals($closing->snapshot_checksum, $storedChecksum),
                'branch_scope_filtered' => $branchScopeFiltered,
                'redacted_other_branch_entries_count' => $redactedCount,
                'summary' => $closing->summary_payload,
                'merchant_statements' => $statements,
            ];
        }

        $live = $this->buildPeriodSnapshot($context->shopId, $period);
        $statements = $live['merchant_statements'];
        if ($merchantId !== null) {
            $statements = array_values(array_filter(
                $statements,
                static fn (array $row): bool => (int) ($row['merchant_id'] ?? 0) === $merchantId
            ));
        }

        [$statements, $branchScopeFiltered, $redactedCount] = $this->redactPeriodStatementsForViewer(
            $context,
            $statements,
            $viewer
        );

        return [
            'business_period' => [
                'id' => (int) $period->id,
                'period_number' => (int) $period->period_number,
                'business_date' => $period->business_date->toDateString(),
                'status' => $period->status->value,
                'opened_at' => $period->opened_at?->toIso8601String(),
                'closed_at' => null,
            ],
            'is_closed' => false,
            'daily_closing_id' => null,
            'snapshot_checksum' => null,
            'integrity_verified' => $live['trial_balance']['is_balanced'],
            'branch_scope_filtered' => $branchScopeFiltered,
            'redacted_other_branch_entries_count' => $redactedCount,
            'summary' => [
                'period_number' => (int) $period->period_number,
                'business_date' => $period->business_date->toDateString(),
                'trial_balance' => $live['trial_balance'],
                'journal_entries_count' => $live['journal_entries_count'],
                'invoices_count' => $live['invoices_count'],
                'invoices_total_piasters' => $live['invoices_total_piasters'],
                'total_merchant_payable_gold_mg' => $live['total_merchant_payable_gold_mg'],
                'total_merchant_payable_money_piasters' => $live['total_merchant_payable_money_piasters'],
            ],
            'merchant_statements' => $statements,
        ];
    }

    /**
     * Build deterministic period closing snapshot strictly derived from immutable journal_lines and invoices.
     *
     * @return array{
     *     trial_balance: array{total_debit_piasters: int, total_credit_piasters: int, total_debit_mg: int, total_credit_mg: int, is_balanced: bool},
     *     journal_entries_count: int,
     *     invoices_count: int,
     *     invoices_total_piasters: int,
     *     total_merchant_payable_gold_mg: int,
     *     total_merchant_payable_money_piasters: int,
     *     merchant_statements: list<array<string, mixed>>
     * }
     */
    public function buildPeriodSnapshot(int $shopId, BusinessPeriod $period): array
    {
        $periodNumber = (int) $period->period_number;

        $trialBalance = $this->ledgerAccountService->verifyShopTrialBalance($shopId, $periodNumber);

        $openingBalances = $periodNumber > 1
            ? $this->ledgerAccountService->deriveAllMerchantBalancesForShop($shopId, $periodNumber - 1)
            : [];
        $periodDeltas = $this->ledgerAccountService->deriveAllMerchantBalancesForShop($shopId, null, (int) $period->id);
        $closingBalances = $this->ledgerAccountService->deriveAllMerchantBalancesForShop($shopId, $periodNumber);

        $periodEntriesRows = DB::table('journal_lines as jl')
            ->join('ledger_accounts as la', 'la.id', '=', 'jl.ledger_account_id')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->where('jl.shop_id', $shopId)
            ->where('je.business_period_id', $period->id)
            ->whereNotNull('jl.merchant_id')
            ->whereIn('la.account_role', [
                LedgerAccountRole::MERCHANT_PAYABLE_GOLD->value,
                LedgerAccountRole::MERCHANT_PAYABLE_MONEY->value,
            ])
            ->groupBy(
                'jl.merchant_id',
                'je.id',
                'je.entry_number',
                'je.entry_type',
                'je.source_type',
                'je.source_id',
                'je.reversed_entry_id',
                'je.description',
                'je.posted_at'
            )
            ->orderBy('je.id')
            ->selectRaw(
                'jl.merchant_id, je.id as journal_entry_id, je.entry_number, je.entry_type, je.source_type, je.source_id, je.reversed_entry_id, je.description, je.posted_at, '
                .'COALESCE(SUM(CASE WHEN la.account_role = ? THEN CAST(jl.credit_mg AS SIGNED) - CAST(jl.debit_mg AS SIGNED) ELSE 0 END), 0) AS gold_delta_mg, '
                .'COALESCE(SUM(CASE WHEN la.account_role = ? THEN CAST(jl.credit_piasters AS SIGNED) - CAST(jl.debit_piasters AS SIGNED) ELSE 0 END), 0) AS money_delta_piasters',
                [
                    LedgerAccountRole::MERCHANT_PAYABLE_GOLD->value,
                    LedgerAccountRole::MERCHANT_PAYABLE_MONEY->value,
                ]
            )
            ->get();

        $entriesByMerchant = [];
        foreach ($periodEntriesRows as $row) {
            $mId = (int) $row->merchant_id;
            $entriesByMerchant[$mId][] = [
                'journal_entry_id' => (int) $row->journal_entry_id,
                'entry_number' => (string) $row->entry_number,
                'entry_type' => (string) $row->entry_type,
                'source_type' => $row->source_type,
                'source_id' => $row->source_id !== null ? (int) $row->source_id : null,
                'reversed_entry_id' => $row->reversed_entry_id !== null ? (int) $row->reversed_entry_id : null,
                'description' => (string) $row->description,
                'gold_delta_mg' => (int) $row->gold_delta_mg,
                'money_delta_piasters' => (int) $row->money_delta_piasters,
                'posted_at' => (string) $row->posted_at,
            ];
        }

        $merchants = Merchant::withTrashed()
            ->where('shop_id', $shopId)
            ->orderBy('id')
            ->get(['id', 'code', 'name']);

        $merchantStatements = [];
        $totalGoldMg = 0;
        $totalMoneyPiasters = 0;

        foreach ($merchants as $merchant) {
            $mId = (int) $merchant->id;
            $openingGold = (int) ($openingBalances[$mId]['gold_payable_mg'] ?? 0);
            $openingGoldByKarat = $openingBalances[$mId]['gold_payable_by_karat'] ?? [];
            $openingMoney = (int) ($openingBalances[$mId]['money_payable_piasters'] ?? 0);
            $deltaGold = (int) ($periodDeltas[$mId]['gold_payable_mg'] ?? 0);
            $deltaGoldByKarat = $periodDeltas[$mId]['gold_payable_by_karat'] ?? [];
            $deltaMoney = (int) ($periodDeltas[$mId]['money_payable_piasters'] ?? 0);
            $closingGold = (int) ($closingBalances[$mId]['gold_payable_mg'] ?? 0);
            $closingGoldByKarat = $closingBalances[$mId]['gold_payable_by_karat'] ?? [];
            $closingMoney = (int) ($closingBalances[$mId]['money_payable_piasters'] ?? 0);

            $totalGoldMg += $closingGold;
            $totalMoneyPiasters += $closingMoney;

            $merchantStatements[] = [
                'merchant_id' => $mId,
                'merchant_code' => $merchant->code,
                'merchant_name' => $merchant->name,
                'opening_gold_payable_mg' => $openingGold,
                'opening_gold_payable_by_karat' => $openingGoldByKarat,
                'period_gold_delta_mg' => $deltaGold,
                'period_gold_delta_by_karat' => $deltaGoldByKarat,
                'closing_gold_payable_mg' => $closingGold,
                'closing_gold_payable_by_karat' => $closingGoldByKarat,
                'opening_money_payable_piasters' => $openingMoney,
                'period_money_delta_piasters' => $deltaMoney,
                'closing_money_payable_piasters' => $closingMoney,
                'period_entries' => $entriesByMerchant[$mId] ?? [],
            ];
        }

        $journalEntriesCount = JournalEntry::query()
            ->where('shop_id', $shopId)
            ->where('business_period_id', $period->id)
            ->count();

        $invoiceSummary = Invoice::query()
            ->where('shop_id', $shopId)
            ->where('business_period_id', $period->id)
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(total_piasters), 0) as total_piasters')
            ->first();

        return [
            'trial_balance' => $trialBalance,
            'journal_entries_count' => (int) $journalEntriesCount,
            'invoices_count' => (int) ($invoiceSummary->cnt ?? 0),
            'invoices_total_piasters' => (int) ($invoiceSummary->total_piasters ?? 0),
            'total_merchant_payable_gold_mg' => $totalGoldMg,
            'total_merchant_payable_money_piasters' => $totalMoneyPiasters,
            'merchant_statements' => $merchantStatements,
        ];
    }

    /**
     * Compute a deterministic SHA-256 integrity checksum strictly over immutable ledger facts (F-P3-03).
     *
     * Excludes mutable merchant display attributes (name, code) and zero-activity merchants created in
     * subsequent business periods, while covering every ledger figure, per-karat balance, and period entry.
     *
     * @param  array<string, mixed>  $snapshot
     */
    private function computeLedgerIntegrityHash(int $shopId, BusinessPeriod $period, array $snapshot): string
    {
        $payload = [
            'schema_version' => 2,
            'shop_id' => $shopId,
            'business_period_id' => (int) $period->id,
            'period_number' => (int) $period->period_number,
            'business_date' => $period->business_date->toDateString(),
            'trial_balance' => [
                'total_debit_piasters' => (int) ($snapshot['trial_balance']['total_debit_piasters'] ?? 0),
                'total_credit_piasters' => (int) ($snapshot['trial_balance']['total_credit_piasters'] ?? 0),
                'total_debit_mg' => (int) ($snapshot['trial_balance']['total_debit_mg'] ?? 0),
                'total_credit_mg' => (int) ($snapshot['trial_balance']['total_credit_mg'] ?? 0),
                'gold_by_karat' => $this->canonicalizeTrialBalanceKaratMap(
                    is_array($snapshot['trial_balance']['gold_by_karat'] ?? null) ? $snapshot['trial_balance']['gold_by_karat'] : []
                ),
                'is_balanced' => (bool) ($snapshot['trial_balance']['is_balanced'] ?? false),
            ],
            'journal_entries_count' => (int) ($snapshot['journal_entries_count'] ?? 0),
            'invoices_count' => (int) ($snapshot['invoices_count'] ?? 0),
            'invoices_total_piasters' => (int) ($snapshot['invoices_total_piasters'] ?? 0),
            'total_merchant_payable_gold_mg' => (int) ($snapshot['total_merchant_payable_gold_mg'] ?? 0),
            'total_merchant_payable_money_piasters' => (int) ($snapshot['total_merchant_payable_money_piasters'] ?? 0),
            'merchant_ledger_rows' => $this->canonicalizeMerchantLedgerRows($snapshot['merchant_statements'] ?? []),
        ];

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /**
     * Recompute the canonical integrity checksum directly from stored DailyClosing columns & JSON
     * so tampering with either journal_lines OR stored daily_closings rows breaks verification (F-P3-03).
     */
    private function computeStoredClosingIntegrityHash(DailyClosing $closing): ?string
    {
        $summary = is_array($closing->summary_payload) ? $closing->summary_payload : [];

        // Scalar columns and JSON summary_payload must agree exactly.
        if (
            (int) $closing->period_number !== (int) ($summary['period_number'] ?? -1)
            || $closing->business_date->toDateString() !== (string) ($summary['business_date'] ?? '')
            || (int) $closing->journal_entries_count !== (int) ($summary['journal_entries_count'] ?? -1)
            || (int) $closing->invoices_count !== (int) ($summary['invoices_count'] ?? -1)
            || (int) $closing->invoices_total_piasters !== (int) ($summary['invoices_total_piasters'] ?? -1)
            || (int) $closing->total_merchant_payable_gold_mg !== (int) ($summary['total_merchant_payable_gold_mg'] ?? PHP_INT_MIN)
            || (int) $closing->total_merchant_payable_money_piasters !== (int) ($summary['total_merchant_payable_money_piasters'] ?? PHP_INT_MIN)
        ) {
            return null;
        }

        $trialBalance = is_array($summary['trial_balance'] ?? null) ? $summary['trial_balance'] : [];

        $payload = [
            'schema_version' => 2,
            'shop_id' => (int) $closing->shop_id,
            'business_period_id' => (int) $closing->business_period_id,
            'period_number' => (int) $closing->period_number,
            'business_date' => $closing->business_date->toDateString(),
            'trial_balance' => [
                'total_debit_piasters' => (int) ($trialBalance['total_debit_piasters'] ?? 0),
                'total_credit_piasters' => (int) ($trialBalance['total_credit_piasters'] ?? 0),
                'total_debit_mg' => (int) ($trialBalance['total_debit_mg'] ?? 0),
                'total_credit_mg' => (int) ($trialBalance['total_credit_mg'] ?? 0),
                'gold_by_karat' => $this->canonicalizeTrialBalanceKaratMap(
                    is_array($trialBalance['gold_by_karat'] ?? null) ? $trialBalance['gold_by_karat'] : []
                ),
                'is_balanced' => (bool) ($trialBalance['is_balanced'] ?? false),
            ],
            'journal_entries_count' => (int) $closing->journal_entries_count,
            'invoices_count' => (int) $closing->invoices_count,
            'invoices_total_piasters' => (int) $closing->invoices_total_piasters,
            'total_merchant_payable_gold_mg' => (int) $closing->total_merchant_payable_gold_mg,
            'total_merchant_payable_money_piasters' => (int) $closing->total_merchant_payable_money_piasters,
            'merchant_ledger_rows' => $this->canonicalizeMerchantLedgerRows(
                is_array($closing->merchant_statements) ? $closing->merchant_statements : []
            ),
        ];

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<int, mixed>  $merchantStatements
     * @return list<array<string, mixed>>
     */
    private function canonicalizeMerchantLedgerRows(array $merchantStatements): array
    {
        $rows = [];

        foreach ($merchantStatements as $row) {
            if (! is_array($row)) {
                continue;
            }

            $openingGold = (int) ($row['opening_gold_payable_mg'] ?? 0);
            $deltaGold = (int) ($row['period_gold_delta_mg'] ?? 0);
            $closingGold = (int) ($row['closing_gold_payable_mg'] ?? 0);
            $openingMoney = (int) ($row['opening_money_payable_piasters'] ?? 0);
            $deltaMoney = (int) ($row['period_money_delta_piasters'] ?? 0);
            $closingMoney = (int) ($row['closing_money_payable_piasters'] ?? 0);

            $openingByKarat = $this->canonicalizeKaratMap(
                is_array($row['opening_gold_payable_by_karat'] ?? null) ? $row['opening_gold_payable_by_karat'] : []
            );
            $deltaByKarat = $this->canonicalizeKaratMap(
                is_array($row['period_gold_delta_by_karat'] ?? null) ? $row['period_gold_delta_by_karat'] : []
            );
            $closingByKarat = $this->canonicalizeKaratMap(
                is_array($row['closing_gold_payable_by_karat'] ?? null) ? $row['closing_gold_payable_by_karat'] : []
            );

            $entries = [];
            foreach (is_array($row['period_entries'] ?? null) ? $row['period_entries'] : [] as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $entries[] = [
                    'journal_entry_id' => (int) ($entry['journal_entry_id'] ?? 0),
                    'entry_number' => (string) ($entry['entry_number'] ?? ''),
                    'entry_type' => (string) ($entry['entry_type'] ?? ''),
                    'source_type' => $entry['source_type'] ?? null,
                    'source_id' => isset($entry['source_id']) && $entry['source_id'] !== null ? (int) $entry['source_id'] : null,
                    'reversed_entry_id' => isset($entry['reversed_entry_id']) && $entry['reversed_entry_id'] !== null ? (int) $entry['reversed_entry_id'] : null,
                    'description' => (string) ($entry['description'] ?? ''),
                    'gold_delta_mg' => (int) ($entry['gold_delta_mg'] ?? 0),
                    'money_delta_piasters' => (int) ($entry['money_delta_piasters'] ?? 0),
                    'posted_at' => (string) ($entry['posted_at'] ?? ''),
                ];
            }

            // Exclude zero-activity, zero-balance merchants so creating new merchants in future periods
            // cannot invalidate historical closed period checksums.
            $hasLedgerFootprint = $openingGold !== 0
                || $deltaGold !== 0
                || $closingGold !== 0
                || $openingMoney !== 0
                || $deltaMoney !== 0
                || $closingMoney !== 0
                || $openingByKarat !== []
                || $deltaByKarat !== []
                || $closingByKarat !== []
                || $entries !== [];

            if (! $hasLedgerFootprint) {
                continue;
            }

            $rows[] = [
                'merchant_id' => (int) ($row['merchant_id'] ?? 0),
                'opening_gold_payable_mg' => $openingGold,
                'opening_gold_payable_by_karat' => $openingByKarat,
                'period_gold_delta_mg' => $deltaGold,
                'period_gold_delta_by_karat' => $deltaByKarat,
                'closing_gold_payable_mg' => $closingGold,
                'closing_gold_payable_by_karat' => $closingByKarat,
                'opening_money_payable_piasters' => $openingMoney,
                'period_money_delta_piasters' => $deltaMoney,
                'closing_money_payable_piasters' => $closingMoney,
                'period_entries' => $entries,
            ];
        }

        usort($rows, static fn (array $a, array $b): int => $a['merchant_id'] <=> $b['merchant_id']);

        return $rows;
    }

    /**
     * @param  array<int|string, mixed>  $map
     * @return list<array{karat: int, mg: int}>
     */
    private function canonicalizeKaratMap(array $map): array
    {
        $normalized = [];
        foreach ($map as $karat => $mg) {
            $mgInt = (int) $mg;
            if ($mgInt !== 0) {
                $normalized[(int) $karat] = $mgInt;
            }
        }
        ksort($normalized, SORT_NUMERIC);

        $list = [];
        foreach ($normalized as $karat => $mg) {
            $list[] = ['karat' => $karat, 'mg' => $mg];
        }

        return $list;
    }

    /**
     * @param  array<int|string, mixed>  $goldByKarat
     * @return list<array{karat: int, debit_mg: int, credit_mg: int, is_balanced: bool}>
     */
    private function canonicalizeTrialBalanceKaratMap(array $goldByKarat): array
    {
        $normalized = [];
        foreach ($goldByKarat as $karat => $stats) {
            if (! is_array($stats)) {
                continue;
            }

            $kInt = (int) $karat;
            $debit = (int) ($stats['debit_mg'] ?? 0);
            $credit = (int) ($stats['credit_mg'] ?? 0);
            if ($debit === 0 && $credit === 0) {
                continue;
            }

            $normalized[$kInt] = [
                'karat' => $kInt,
                'debit_mg' => $debit,
                'credit_mg' => $credit,
                'is_balanced' => (bool) ($stats['is_balanced'] ?? ($debit === $credit)),
            ];
        }

        ksort($normalized, SORT_NUMERIC);

        return array_values($normalized);
    }

    /**
     * Redact unauthorized-branch entry metadata on merchant statements for branch-restricted viewers (F-P3-12, F-P3-13).
     *
     * Operates purely on response arrays in memory; never mutates stored daily_closings rows or checksums.
     * Safe to invoke idempotently (including on cached idempotency replay bodies).
     *
     * @param  list<array<string, mixed>>  $statements
     * @return array{0: list<array<string, mixed>>, 1: bool, 2: int}
     */
    public function redactMerchantStatementsForViewer(
        int $shopId,
        bool $shopHasBranches,
        array $statements,
        ?User $viewer,
    ): array {
        $restrictByBranch = $viewer !== null && $shopHasBranches && ! $viewer->hasAllBranchesAccess();
        if (! $restrictByBranch) {
            foreach ($statements as $sIdx => $statement) {
                if (! is_array($statement['period_entries'] ?? null)) {
                    continue;
                }
                foreach ($statement['period_entries'] as $eIdx => $entry) {
                    if (! array_key_exists('is_redacted_other_branch', $entry)) {
                        $statements[$sIdx]['period_entries'][$eIdx]['is_redacted_other_branch'] = false;
                    }
                }
            }

            return [$statements, false, 0];
        }

        $authorizedBranchIds = LedgerBranchProvenance::authorizedBranchIdsForUser($viewer, $shopId);

        $allEntryIds = [];
        foreach ($statements as $statement) {
            foreach (is_array($statement['period_entries'] ?? null) ? $statement['period_entries'] : [] as $entry) {
                if (isset($entry['journal_entry_id']) && $entry['journal_entry_id'] !== null) {
                    $allEntryIds[] = (int) $entry['journal_entry_id'];
                }
            }
        }

        $entryBranchMap = $allEntryIds !== []
            ? LedgerBranchProvenance::resolveJournalEntriesBranchIds($shopId, $allEntryIds)
            : [];

        $redactedCount = 0;

        foreach ($statements as $sIdx => $statement) {
            if (! is_array($statement['period_entries'] ?? null)) {
                continue;
            }

            foreach ($statement['period_entries'] as $eIdx => $entry) {
                $alreadyRedacted = (bool) ($entry['is_redacted_other_branch'] ?? false);
                $jeId = isset($entry['journal_entry_id']) && $entry['journal_entry_id'] !== null
                    ? (int) $entry['journal_entry_id']
                    : 0;

                $isRedacted = $alreadyRedacted || ($jeId > 0 && ! LedgerBranchProvenance::userCanAccessBranches(
                    user: $viewer,
                    shopHasBranches: true,
                    requiredBranchIds: $entryBranchMap[$jeId] ?? [],
                    preloadedAuthorizedBranchIds: $authorizedBranchIds,
                ));

                if ($isRedacted) {
                    $redactedCount++;
                    $statements[$sIdx]['period_entries'][$eIdx]['journal_entry_id'] = null;
                    $statements[$sIdx]['period_entries'][$eIdx]['entry_number'] = null;
                    $statements[$sIdx]['period_entries'][$eIdx]['source_type'] = null;
                    $statements[$sIdx]['period_entries'][$eIdx]['source_id'] = null;
                    $statements[$sIdx]['period_entries'][$eIdx]['reversed_entry_id'] = null;
                    $statements[$sIdx]['period_entries'][$eIdx]['description'] = 'Other branch ledger movement (redacted)';
                    $statements[$sIdx]['period_entries'][$eIdx]['is_redacted_other_branch'] = true;
                } else {
                    $statements[$sIdx]['period_entries'][$eIdx]['is_redacted_other_branch'] = false;
                }
            }
        }

        return [$statements, true, $redactedCount];
    }

    /**
     * Redact any nested daily_closing.merchant_statements inside a period-close API response body
     * (protects both live period closes and cross-user idempotency replays — F-P3-13).
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function redactCloseResponseBodyForViewer(
        OperatingContext $context,
        array $body,
        ?User $viewer,
    ): array {
        if ($viewer === null || ! $context->hasBranches || $viewer->hasAllBranchesAccess()) {
            return $body;
        }

        $redactClosingPayload = function (mixed $closingPayload) use ($context, $viewer): mixed {
            if (! is_array($closingPayload) || ! is_array($closingPayload['merchant_statements'] ?? null)) {
                return $closingPayload;
            }

            [$statements, $branchScopeFiltered, $redactedCount] = $this->redactMerchantStatementsForViewer(
                shopId: $context->shopId,
                shopHasBranches: true,
                statements: $closingPayload['merchant_statements'],
                viewer: $viewer,
            );

            $closingPayload['branch_scope_filtered'] = $branchScopeFiltered;
            $closingPayload['redacted_other_branch_entries_count'] = $redactedCount;
            $closingPayload['merchant_statements'] = $statements;

            return $closingPayload;
        };

        if (is_array($body['data'] ?? null)) {
            if (array_key_exists('daily_closing', $body['data'])) {
                $body['data']['daily_closing'] = $redactClosingPayload($body['data']['daily_closing']);
            }

            if (is_array($body['data']['closed_period'] ?? null) && array_key_exists('daily_closing', $body['data']['closed_period'])) {
                $body['data']['closed_period']['daily_closing'] = $redactClosingPayload($body['data']['closed_period']['daily_closing']);
            }
        }

        return $body;
    }

    /**
     * Redact unauthorized-branch entry metadata on period statement responses for branch-restricted viewers (F-P3-12).
     *
     * @param  list<array<string, mixed>>  $statements
     * @return array{0: list<array<string, mixed>>, 1: bool, 2: int}
     */
    private function redactPeriodStatementsForViewer(
        OperatingContext $context,
        array $statements,
        ?User $viewer,
    ): array {
        return $this->redactMerchantStatementsForViewer(
            shopId: $context->shopId,
            shopHasBranches: $context->hasBranches,
            statements: $statements,
            viewer: $viewer,
        );
    }

    private function resolveNextBusinessDate(
        Shop $lockedShop,
        ?BusinessPeriod $latestPeriod,
        ?string $requestedDate,
    ): CarbonImmutable {
        if ($requestedDate !== null && trim($requestedDate) !== '') {
            $parsed = CarbonImmutable::parse($requestedDate)->startOfDay();

            if ($latestPeriod !== null) {
                $latestDate = CarbonImmutable::parse($latestPeriod->business_date->toDateString())->startOfDay();
                if ($parsed->lte($latestDate)) {
                    throw LedgerException::invalidPeriodDate(
                        "New business_date ({$parsed->toDateString()}) must be strictly after the previous period date ({$latestDate->toDateString()})."
                    );
                }
            }

            return $parsed;
        }

        if ($latestPeriod !== null) {
            return CarbonImmutable::parse($latestPeriod->business_date->toDateString())->addDay();
        }

        return CarbonImmutable::now($lockedShop->timezone ?: 'UTC')->startOfDay();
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
