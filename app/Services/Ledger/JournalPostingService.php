<?php

namespace App\Services\Ledger;

use App\Enums\BusinessPeriodStatus;
use App\Enums\JournalEntryType;
use App\Enums\LedgerAccountRole;
use App\Enums\LedgerUnit;
use App\Exceptions\InactiveAccountException;
use App\Exceptions\InventoryException;
use App\Exceptions\LedgerException;
use App\Exceptions\TenantContextException;
use App\Models\Branch;
use App\Models\BranchUser;
use App\Models\BusinessPeriod;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\LedgerAccount;
use App\Models\Merchant;
use App\Models\Shop;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Tenancy\OperatingContext;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class JournalPostingService
{
    /**
     * Workflow-exclusive control/clearing accounts that cannot be posted to via manual journal entries (F-P3-02).
     *
     * @var list<LedgerAccountRole>
     */
    private const MANUAL_PROTECTED_ROLES = [
        LedgerAccountRole::CASH_TREASURY_ASSET,
        LedgerAccountRole::GOLD_CONVERSION_CLEARING,
        LedgerAccountRole::CONSIGNMENT_COST_CLEARING,
    ];

    public function __construct(
        private readonly LedgerAccountService $ledgerAccountService,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Post a validated dual-unit balanced journal entry inside an existing locked DB transaction.
     *
     * Enforces:
     * - LEDGER-001: Integer-only money (piasters) and gold (mg) with safe overflow bounds.
     * - LEDGER-002: Independent dual-unit balancing AND per-karat gold balancing (F-P3-05).
     * - F-P3-02: Strict account unit compatibility (MONEY accounts reject mg; GOLD accounts reject piasters).
     * - LEDGER-004: Append-only immutable rows.
     * - LEDGER-012: Tenant-scoped numbering.
     *
     * @param  list<array{
     *     ledger_account_id: int,
     *     debit_piasters?: int,
     *     credit_piasters?: int,
     *     debit_mg?: int,
     *     credit_mg?: int,
     *     karat?: int|null,
     *     memo?: string|null
     * }>  $lines
     * @param  array<string, mixed>|null  $metadata
     */
    public function postWithinTransaction(
        Shop $lockedShop,
        BusinessPeriod $lockedOpenPeriod,
        JournalEntryType $entryType,
        string $description,
        array $lines,
        User $lockedActor,
        ?int $merchantId = null,
        ?int $branchId = null,
        ?Model $source = null,
        ?int $reversedEntryId = null,
        ?string $requestedEntryNumber = null,
        ?array $metadata = null,
    ): JournalEntry {
        return $this->executePostWithinTransaction(
            lockedShop: $lockedShop,
            lockedOpenPeriod: $lockedOpenPeriod,
            entryType: $entryType,
            description: $description,
            lines: $lines,
            lockedActor: $lockedActor,
            merchantId: $merchantId,
            branchId: $branchId,
            source: $source,
            reversedEntryId: $reversedEntryId,
            requestedEntryNumber: $requestedEntryNumber,
            metadata: $metadata,
        );
    }

    /**
     * Phase 5 (DR-Q3) recovery-replay entrypoint preserving safe unoccupied journal_entries.id
     * and historical posted_at timestamp without changing postWithinTransaction()'s public signature.
     *
     * @param  list<array{
     *     ledger_account_id: int,
     *     debit_piasters?: int,
     *     credit_piasters?: int,
     *     debit_mg?: int,
     *     credit_mg?: int,
     *     karat?: int|null,
     *     memo?: string|null
     * }>  $lines
     * @param  array<string, mixed>|null  $metadata
     */
    public function postWithinTransactionForRecovery(
        Shop $lockedShop,
        BusinessPeriod $lockedOpenPeriod,
        JournalEntryType $entryType,
        string $description,
        array $lines,
        User $lockedActor,
        ?int $merchantId = null,
        ?int $branchId = null,
        ?Model $source = null,
        ?int $reversedEntryId = null,
        ?string $requestedEntryNumber = null,
        ?array $metadata = null,
        ?int $journalEntryIdOverride = null,
        ?CarbonInterface $postedAtOverride = null,
    ): JournalEntry {
        return $this->executePostWithinTransaction(
            lockedShop: $lockedShop,
            lockedOpenPeriod: $lockedOpenPeriod,
            entryType: $entryType,
            description: $description,
            lines: $lines,
            lockedActor: $lockedActor,
            merchantId: $merchantId,
            branchId: $branchId,
            source: $source,
            reversedEntryId: $reversedEntryId,
            requestedEntryNumber: $requestedEntryNumber,
            metadata: $metadata,
            journalEntryIdOverride: $journalEntryIdOverride,
            postedAtOverride: $postedAtOverride,
        );
    }

    /**
     * @param  list<array{
     *     ledger_account_id: int,
     *     debit_piasters?: int,
     *     credit_piasters?: int,
     *     debit_mg?: int,
     *     credit_mg?: int,
     *     karat?: int|null,
     *     memo?: string|null
     * }>  $lines
     * @param  array<string, mixed>|null  $metadata
     */
    private function executePostWithinTransaction(
        Shop $lockedShop,
        BusinessPeriod $lockedOpenPeriod,
        JournalEntryType $entryType,
        string $description,
        array $lines,
        User $lockedActor,
        ?int $merchantId = null,
        ?int $branchId = null,
        ?Model $source = null,
        ?int $reversedEntryId = null,
        ?string $requestedEntryNumber = null,
        ?array $metadata = null,
        ?int $journalEntryIdOverride = null,
        ?CarbonInterface $postedAtOverride = null,
    ): JournalEntry {
        if ((int) $lockedOpenPeriod->shop_id !== (int) $lockedShop->id) {
            throw LedgerException::invalidOperation('Business period does not belong to this shop.');
        }

        if ($lockedOpenPeriod->status !== BusinessPeriodStatus::OPEN) {
            throw LedgerException::businessPeriodClosed();
        }

        if (count($lines) < 2) {
            throw LedgerException::invalidJournalLines('A journal entry must contain at least 2 lines.');
        }

        $accountIds = array_values(array_unique(array_map(
            static fn (array $line): int => (int) $line['ledger_account_id'],
            $lines
        )));
        sort($accountIds, SORT_NUMERIC);

        /** @var Collection<int, LedgerAccount> $accounts */
        $accounts = LedgerAccount::query()
            ->where('shop_id', $lockedShop->id)
            ->whereIn('id', $accountIds)
            ->get()
            ->keyBy('id');

        if ($accounts->count() !== count($accountIds)) {
            throw LedgerException::invalidJournalLines('One or more ledger accounts do not belong to this shop.');
        }

        $defaultKarat = (int) ($lockedShop->settings?->default_karat ?? 21);

        $totalDebitPiasters = 0;
        $totalCreditPiasters = 0;
        $totalDebitMg = 0;
        $totalCreditMg = 0;
        /** @var array<int, int> $goldDebitByKarat */
        $goldDebitByKarat = [];
        /** @var array<int, int> $goldCreditByKarat */
        $goldCreditByKarat = [];
        $normalizedLines = [];

        foreach ($lines as $index => $line) {
            $accountId = (int) $line['ledger_account_id'];
            /** @var LedgerAccount $account */
            $account = $accounts->get($accountId);

            if (! $account->is_active) {
                throw LedgerException::invalidJournalLines("Ledger account '{$account->code}' is inactive.");
            }

            $debitPiasters = $this->requireNonNegativeInt($line['debit_piasters'] ?? 0, 'debit_piasters');
            $creditPiasters = $this->requireNonNegativeInt($line['credit_piasters'] ?? 0, 'credit_piasters');
            $debitMg = $this->requireNonNegativeInt($line['debit_mg'] ?? 0, 'debit_mg');
            $creditMg = $this->requireNonNegativeInt($line['credit_mg'] ?? 0, 'credit_mg');

            if ($debitPiasters > 0 && $creditPiasters > 0) {
                throw LedgerException::invalidJournalLines('A single journal line cannot contain both debit_piasters and credit_piasters.');
            }

            if ($debitMg > 0 && $creditMg > 0) {
                throw LedgerException::invalidJournalLines('A single journal line cannot contain both debit_mg and credit_mg.');
            }

            if ($debitPiasters === 0 && $creditPiasters === 0 && $debitMg === 0 && $creditMg === 0) {
                throw LedgerException::invalidJournalLines('Each journal line must have at least one positive money or gold amount.');
            }

            // F-P3-02: Enforce strict account unit compatibility so mis-posted units never vanish from statements.
            if ($account->unit === LedgerUnit::MONEY && ($debitMg > 0 || $creditMg > 0)) {
                throw LedgerException::invalidAccountUnit($account->code, LedgerUnit::MONEY->value);
            }

            if ($account->unit === LedgerUnit::GOLD && ($debitPiasters > 0 || $creditPiasters > 0)) {
                throw LedgerException::invalidAccountUnit($account->code, LedgerUnit::GOLD->value);
            }

            $hasGold = $debitMg > 0 || $creditMg > 0;
            $lineKarat = null;
            if ($hasGold) {
                $lineKarat = isset($line['karat']) && $line['karat'] !== null
                    ? (int) $line['karat']
                    : ($account->karat !== null ? (int) $account->karat : $defaultKarat);

                if ($lineKarat < 1 || $lineKarat > 24) {
                    throw LedgerException::invalidJournalLines('Gold journal lines must specify a valid karat purity between 1 and 24.');
                }

                $goldDebitByKarat[$lineKarat] = $this->safeAdd($goldDebitByKarat[$lineKarat] ?? 0, $debitMg);
                $goldCreditByKarat[$lineKarat] = $this->safeAdd($goldCreditByKarat[$lineKarat] ?? 0, $creditMg);
            }

            $totalDebitPiasters = $this->safeAdd($totalDebitPiasters, $debitPiasters);
            $totalCreditPiasters = $this->safeAdd($totalCreditPiasters, $creditPiasters);
            $totalDebitMg = $this->safeAdd($totalDebitMg, $debitMg);
            $totalCreditMg = $this->safeAdd($totalCreditMg, $creditMg);

            $normalizedLines[] = [
                'line_number' => $index + 1,
                'ledger_account_id' => (int) $account->id,
                'merchant_id' => $account->merchant_id !== null ? (int) $account->merchant_id : null,
                'karat' => $lineKarat,
                'debit_piasters' => $debitPiasters,
                'credit_piasters' => $creditPiasters,
                'debit_mg' => $debitMg,
                'credit_mg' => $creditMg,
                'memo' => isset($line['memo']) ? substr(trim((string) $line['memo']), 0, 255) : null,
            ];
        }

        // LEDGER-002: Independent dual-unit double-entry balancing (1 mg or 1 piaster imbalance rejects entire entry!)
        if ($totalDebitPiasters !== $totalCreditPiasters || $totalDebitMg !== $totalCreditMg) {
            throw LedgerException::unbalancedJournal(
                debitPiasters: $totalDebitPiasters,
                creditPiasters: $totalCreditPiasters,
                debitMg: $totalDebitMg,
                creditMg: $totalCreditMg,
            );
        }

        // F-P3-05: Independent per-karat gold balancing (cannot debit 18k and credit 24k in the same entry!)
        $allKarats = array_unique(array_merge(array_keys($goldDebitByKarat), array_keys($goldCreditByKarat)));
        sort($allKarats, SORT_NUMERIC);
        foreach ($allKarats as $karat) {
            $kDebit = $goldDebitByKarat[$karat] ?? 0;
            $kCredit = $goldCreditByKarat[$karat] ?? 0;
            if ($kDebit !== $kCredit) {
                throw LedgerException::unbalancedKaratJournal($karat, $kDebit, $kCredit);
            }
        }

        if ($totalDebitPiasters === 0 && $totalDebitMg === 0) {
            throw LedgerException::invalidJournalLines('Journal entry totals must be greater than zero.');
        }

        $entryNumber = $this->resolveEntryNumber($lockedShop->id, $requestedEntryNumber);
        $postedAt = $postedAtOverride ?? now();

        $entryAttributes = [
            'shop_id' => $lockedShop->id,
            'branch_id' => $branchId,
            'business_period_id' => $lockedOpenPeriod->id,
            'entry_number' => $entryNumber,
            'entry_type' => $entryType,
            'merchant_id' => $merchantId,
            'source_type' => $source?->getMorphClass(),
            'source_id' => $source?->getKey(),
            'reversed_entry_id' => $reversedEntryId,
            'description' => substr(trim($description), 0, 500),
            'total_debit_piasters' => $totalDebitPiasters,
            'total_credit_piasters' => $totalCreditPiasters,
            'total_debit_mg' => $totalDebitMg,
            'total_credit_mg' => $totalCreditMg,
            'posted_by' => $lockedActor->id,
            'posted_at' => $postedAt,
            'metadata' => $metadata !== null && $metadata !== [] ? $metadata : null,
            'created_at' => $postedAt,
        ];

        if ($journalEntryIdOverride !== null && $journalEntryIdOverride > 0) {
            $entry = new JournalEntry;
            $entry->forceFill(array_merge(['id' => $journalEntryIdOverride], $entryAttributes));
            $entry->save();
        } else {
            $entry = JournalEntry::query()->create($entryAttributes);
        }

        foreach ($normalizedLines as $lineData) {
            JournalLine::query()->create([
                'shop_id' => $lockedShop->id,
                'journal_entry_id' => $entry->id,
                'line_number' => $lineData['line_number'],
                'ledger_account_id' => $lineData['ledger_account_id'],
                'merchant_id' => $lineData['merchant_id'],
                'karat' => $lineData['karat'],
                'debit_piasters' => $lineData['debit_piasters'],
                'credit_piasters' => $lineData['credit_piasters'],
                'debit_mg' => $lineData['debit_mg'],
                'credit_mg' => $lineData['credit_mg'],
                'memo' => $lineData['memo'],
                'created_at' => $postedAt,
            ]);
        }

        return $entry->load(['lines.ledgerAccount', 'businessPeriod', 'merchant']);
    }

    /**
     * Post an exact historical mirror reversal entry in the current active open period (LEDGER-007).
     *
     * Copies exact original amounts, weights, and karats from the original journal lines (swapping debits and credits),
     * completely independent of any current gold market prices.
     *
     * @param  array<string, mixed>  $extraMetadata
     */
    public function reverseEntryWithinTransaction(
        Shop $lockedShop,
        BusinessPeriod $lockedOpenPeriod,
        JournalEntry $lockedOriginal,
        User $lockedActor,
        string $reason,
        ?Model $source = null,
        array $extraMetadata = [],
    ): JournalEntry {
        if ((int) $lockedOriginal->shop_id !== (int) $lockedShop->id) {
            throw LedgerException::invalidOperation('Journal entry does not belong to this shop.');
        }

        if ($lockedOriginal->entry_type === JournalEntryType::REVERSAL) {
            throw LedgerException::cannotReverseReversalEntry();
        }

        $alreadyReversed = JournalEntry::query()
            ->where('shop_id', $lockedShop->id)
            ->where('reversed_entry_id', $lockedOriginal->id)
            ->lockForUpdate()
            ->exists();

        if ($alreadyReversed) {
            throw LedgerException::alreadyReversed("Journal entry '{$lockedOriginal->entry_number}'");
        }

        $originalLines = JournalLine::query()
            ->where('shop_id', $lockedShop->id)
            ->where('journal_entry_id', $lockedOriginal->id)
            ->orderBy('line_number')
            ->get();

        if ($originalLines->count() < 2) {
            throw LedgerException::invalidJournalLines('Original journal entry has insufficient lines to reverse.');
        }

        $reversalLines = [];
        foreach ($originalLines as $line) {
            $reversalLines[] = [
                'ledger_account_id' => (int) $line->ledger_account_id,
                'debit_piasters' => (int) $line->credit_piasters,
                'credit_piasters' => (int) $line->debit_piasters,
                'debit_mg' => (int) $line->credit_mg,
                'credit_mg' => (int) $line->debit_mg,
                'karat' => $line->karat !== null ? (int) $line->karat : null,
                'memo' => $line->memo !== null ? 'Reversal: '.$line->memo : "Reversal of {$lockedOriginal->entry_number}",
            ];
        }

        return $this->postWithinTransaction(
            lockedShop: $lockedShop,
            lockedOpenPeriod: $lockedOpenPeriod,
            entryType: JournalEntryType::REVERSAL,
            description: "Reversal of {$lockedOriginal->entry_number}: ".trim($reason),
            lines: $reversalLines,
            lockedActor: $lockedActor,
            merchantId: $lockedOriginal->merchant_id !== null ? (int) $lockedOriginal->merchant_id : null,
            branchId: $lockedOriginal->branch_id !== null ? (int) $lockedOriginal->branch_id : null,
            source: $source,
            reversedEntryId: (int) $lockedOriginal->id,
            metadata: array_merge([
                'reversed_entry_number' => $lockedOriginal->entry_number,
                'reversed_period_id' => (int) $lockedOriginal->business_period_id,
                'reason' => trim($reason),
            ], $extraMetadata),
        );
    }

    /**
     * Post a standalone manual dual-unit journal entry (POST /api/v1/ledger/journals).
     *
     * Remediates F-P3-02, F-P3-05, F-P3-06, F-P3-07:
     * - Rejects workflow-exclusive control/clearing accounts (CASH_TREASURY_ASSET, GOLD_CONVERSION_CLEARING, CONSIGNMENT_COST_CLEARING).
     * - Rejects single-account self-offsetting entries.
     * - Locks all touched merchants in one deterministic ascending ID query and rejects inactive merchants.
     * - Rejects client-supplied merchant_id mismatches.
     * - Prevents manual debits from driving merchant money or per-karat unreserved gold payable balances negative.
     *
     * Canonical lock order: shops -> users -> branches -> branch_user -> business_periods -> merchants (id ASC) -> gold_items (if checking reserve).
     *
     * @param  array<string, mixed>  $data
     */
    public function postManualEntry(OperatingContext $context, array $data, User $actor): JournalEntry
    {
        return DB::transaction(function () use ($context, $data, $actor): JournalEntry {
            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->with('settings')->lockForUpdate()->findOrFail($context->shopId);

            if (! $lockedShop->isOperational()) {
                throw TenantContextException::inactiveShop();
            }

            $lockedActor = $this->lockAndValidateActor($lockedShop, $actor);

            $branchId = isset($data['branch_id']) ? (int) $data['branch_id'] : null;
            if ($branchId !== null) {
                $this->lockAndValidateOptionalBranch($lockedShop, $lockedActor, $branchId);
            }

            /** @var BusinessPeriod|null $latestPeriod */
            $latestPeriod = BusinessPeriod::query()
                ->where('shop_id', $lockedShop->id)
                ->orderByDesc('period_number')
                ->lockForUpdate()
                ->first();

            if ($latestPeriod === null) {
                throw LedgerException::noOpenBusinessPeriod();
            }

            if ($latestPeriod->status !== BusinessPeriodStatus::OPEN) {
                throw LedgerException::businessPeriodClosed();
            }

            $lines = $data['lines'] ?? [];
            $accountIds = array_values(array_unique(array_map(
                static fn (array $line): int => (int) $line['ledger_account_id'],
                $lines
            )));
            sort($accountIds, SORT_NUMERIC);

            if (count($accountIds) < 2) {
                throw LedgerException::invalidJournalLines('A manual journal entry must reference at least 2 distinct ledger accounts.');
            }

            /** @var Collection<int, LedgerAccount> $accounts */
            $accounts = LedgerAccount::query()
                ->where('shop_id', $lockedShop->id)
                ->whereIn('id', $accountIds)
                ->get()
                ->keyBy('id');

            if ($accounts->count() !== count($accountIds)) {
                throw LedgerException::invalidJournalLines('One or more ledger accounts do not belong to this shop.');
            }

            // F-P3-02: Block manual postings to workflow-exclusive system control/clearing accounts.
            foreach ($accounts as $account) {
                if (in_array($account->account_role, self::MANUAL_PROTECTED_ROLES, true)) {
                    throw LedgerException::protectedLedgerAccount($account->code, $account->account_role->value);
                }
            }

            $accountMerchantIds = $accounts
                ->pluck('merchant_id')
                ->filter(static fn ($id): bool => $id !== null)
                ->map(static fn ($id): int => (int) $id)
                ->unique()
                ->values()
                ->all();
            sort($accountMerchantIds, SORT_NUMERIC);

            $requestedMerchantId = isset($data['merchant_id']) ? (int) $data['merchant_id'] : null;
            if ($requestedMerchantId !== null) {
                if ($accountMerchantIds === []) {
                    throw LedgerException::invalidJournalLines('Cannot specify merchant_id when no merchant ledger account is referenced.');
                }

                if (! in_array($requestedMerchantId, $accountMerchantIds, true)) {
                    throw LedgerException::invalidJournalLines('Provided merchant_id does not match the merchant ledger accounts referenced in lines.');
                }
            }

            // F-P3-07: Single deterministic ascending lock on all touched merchants (no secondary out-of-order lock!).
            if ($accountMerchantIds !== []) {
                /** @var Collection<int, Merchant> $lockedMerchants */
                $lockedMerchants = Merchant::query()
                    ->where('shop_id', $lockedShop->id)
                    ->whereIn('id', $accountMerchantIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                if ($lockedMerchants->count() !== count($accountMerchantIds)) {
                    throw LedgerException::merchantNotFound();
                }

                // F-P3-02: Reject manual postings involving inactive merchants.
                foreach ($lockedMerchants as $lockedMerchant) {
                    if (! $lockedMerchant->is_active) {
                        throw LedgerException::merchantInactive($lockedMerchant->code);
                    }
                }
            }

            // F-P3-11: Reject self-offsetting / zero-net wash lines on the same account & unit/karat inside one manual entry.
            $this->assertNoSelfOffsettingManualLines(
                shop: $lockedShop,
                lines: $lines,
                accounts: $accounts,
            );

            // F-P3-02 / F-P3-05 / F-P3-06: Ensure manual debits cannot drive merchant money or per-karat unreserved gold negative.
            $this->assertMerchantBalancesNonNegativeAfterLines(
                shop: $lockedShop,
                lines: $lines,
                accounts: $accounts,
                isReversal: false,
            );

            $resolvedMerchantId = count($accountMerchantIds) === 1
                ? $accountMerchantIds[0]
                : $requestedMerchantId;

            $entry = $this->postWithinTransaction(
                lockedShop: $lockedShop,
                lockedOpenPeriod: $latestPeriod,
                entryType: JournalEntryType::MANUAL_ADJUSTMENT,
                description: (string) $data['description'],
                lines: $lines,
                lockedActor: $lockedActor,
                merchantId: $resolvedMerchantId,
                branchId: $branchId,
                requestedEntryNumber: $data['entry_number'] ?? null,
                metadata: ['origin' => 'manual_api'],
            );

            $this->auditLogger->log(
                action: 'ledger.journal.posted',
                auditable: $entry,
                shopId: $lockedShop->id,
                branchId: $branchId,
                actor: $lockedActor,
                newValues: [
                    'entry_number' => $entry->entry_number,
                    'business_period_id' => (int) $latestPeriod->id,
                    'merchant_id' => $resolvedMerchantId,
                    'total_debit_piasters' => (int) $entry->total_debit_piasters,
                    'total_debit_mg' => (int) $entry->total_debit_mg,
                ],
            );

            return $entry;
        }, 5);
    }

    /**
     * Reverse a manual adjustment journal entry strictly (whitelists ONLY JournalEntryType::MANUAL_ADJUSTMENT — F-P3-01).
     *
     * Canonical lock order: shops -> users -> branches -> branch_user -> business_periods -> merchants (id ASC) -> journal_entries.
     *
     * @param  array<string, mixed>  $data
     */
    public function reverseManualEntry(OperatingContext $context, JournalEntry $journalEntry, array $data, User $actor): JournalEntry
    {
        return DB::transaction(function () use ($context, $journalEntry, $data, $actor): JournalEntry {
            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->with('settings')->lockForUpdate()->findOrFail($context->shopId);

            if (! $lockedShop->isOperational()) {
                throw TenantContextException::inactiveShop();
            }

            $lockedActor = $this->lockAndValidateActor($lockedShop, $actor);

            // Pre-read immutable branch_id and line merchant IDs so locks follow strict canonical top-down order.
            if ($journalEntry->branch_id !== null) {
                $this->lockAndValidateOptionalBranch($lockedShop, $lockedActor, (int) $journalEntry->branch_id);
            }

            /** @var BusinessPeriod|null $latestPeriod */
            $latestPeriod = BusinessPeriod::query()
                ->where('shop_id', $lockedShop->id)
                ->orderByDesc('period_number')
                ->lockForUpdate()
                ->first();

            if ($latestPeriod === null) {
                throw LedgerException::noOpenBusinessPeriod();
            }

            if ($latestPeriod->status !== BusinessPeriodStatus::OPEN) {
                throw LedgerException::businessPeriodClosed();
            }

            $lineMerchantIds = JournalLine::query()
                ->where('shop_id', $lockedShop->id)
                ->where('journal_entry_id', $journalEntry->id)
                ->whereNotNull('merchant_id')
                ->pluck('merchant_id')
                ->map(static fn ($id): int => (int) $id)
                ->unique()
                ->values()
                ->all();
            sort($lineMerchantIds, SORT_NUMERIC);

            if ($lineMerchantIds !== []) {
                Merchant::query()
                    ->where('shop_id', $lockedShop->id)
                    ->whereIn('id', $lineMerchantIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
            }

            /** @var JournalEntry|null $lockedOriginal */
            $lockedOriginal = JournalEntry::query()
                ->where('shop_id', $lockedShop->id)
                ->where('id', $journalEntry->id)
                ->lockForUpdate()
                ->first();

            if ($lockedOriginal === null) {
                throw LedgerException::invalidOperation('Journal entry does not belong to this shop.', 404);
            }

            if ($lockedOriginal->entry_type === JournalEntryType::REVERSAL) {
                throw LedgerException::cannotReverseReversalEntry();
            }

            // F-P3-01: Strictly whitelist ONLY MANUAL_ADJUSTMENT for generic journal reversal.
            // MERCHANT_PURCHASE, MERCHANT_SETTLEMENT, MERCHANT_PAYMENT, and CONSIGNMENT_SALE_PAYABLE
            // MUST go through their dedicated document workflows to keep sub-ledger documents and GL synchronized.
            if ($lockedOriginal->entry_type !== JournalEntryType::MANUAL_ADJUSTMENT) {
                throw LedgerException::useDocumentReversalEndpoint($lockedOriginal->entry_type->value);
            }

            // F-P3-11: Deterministic error precedence — report ALREADY_REVERSED before balance sufficiency checks.
            $alreadyReversed = JournalEntry::query()
                ->where('shop_id', $lockedShop->id)
                ->where('reversed_entry_id', $lockedOriginal->id)
                ->lockForUpdate()
                ->exists();

            if ($alreadyReversed) {
                throw LedgerException::alreadyReversed("Journal entry '{$lockedOriginal->entry_number}'");
            }

            $originalLines = JournalLine::query()
                ->where('shop_id', $lockedShop->id)
                ->where('journal_entry_id', $lockedOriginal->id)
                ->with('ledgerAccount')
                ->orderBy('line_number')
                ->get();

            $accountsById = $originalLines->pluck('ledgerAccount')->filter()->keyBy('id');
            $mirrorLines = $originalLines->map(static fn (JournalLine $line): array => [
                'ledger_account_id' => (int) $line->ledger_account_id,
                'debit_piasters' => (int) $line->credit_piasters,
                'credit_piasters' => (int) $line->debit_piasters,
                'debit_mg' => (int) $line->credit_mg,
                'credit_mg' => (int) $line->debit_mg,
                'karat' => $line->karat !== null ? (int) $line->karat : null,
            ])->all();

            // Prevent reversing a manual adjustment if dependent settlements/payments already consumed its credits.
            $this->assertMerchantBalancesNonNegativeAfterLines(
                shop: $lockedShop,
                lines: $mirrorLines,
                accounts: $accountsById,
                isReversal: true,
            );

            $reason = trim((string) ($data['reason'] ?? 'Manual journal reversal'));

            $reversal = $this->reverseEntryWithinTransaction(
                lockedShop: $lockedShop,
                lockedOpenPeriod: $latestPeriod,
                lockedOriginal: $lockedOriginal,
                lockedActor: $lockedActor,
                reason: $reason,
            );

            $this->auditLogger->log(
                action: 'ledger.journal.reversed',
                auditable: $reversal,
                shopId: $lockedShop->id,
                branchId: $lockedOriginal->branch_id,
                actor: $lockedActor,
                newValues: [
                    'entry_number' => $reversal->entry_number,
                    'reversed_entry_id' => (int) $lockedOriginal->id,
                    'business_period_id' => (int) $latestPeriod->id,
                    'reason' => $reason,
                ],
            );

            return $reversal;
        }, 5);
    }

    /**
     * Reject manual journal entries that both debit and credit the same account (in money or in the same karat of gold),
     * preventing zero-net wash / turnover-padding entries while preserving legitimate split-memo and multi-karat entries (F-P3-11).
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  Collection<int, LedgerAccount>  $accounts
     */
    private function assertNoSelfOffsettingManualLines(Shop $shop, array $lines, Collection $accounts): void
    {
        $defaultKarat = (int) ($shop->settings?->default_karat ?? 21);

        /** @var array<int, bool> $moneyDebits */
        $moneyDebits = [];
        /** @var array<int, bool> $moneyCredits */
        $moneyCredits = [];
        /** @var array<int, array<int, bool>> $goldDebits */
        $goldDebits = [];
        /** @var array<int, array<int, bool>> $goldCredits */
        $goldCredits = [];

        foreach ($lines as $line) {
            $accountId = (int) $line['ledger_account_id'];
            /** @var LedgerAccount|null $account */
            $account = $accounts->get($accountId);
            if ($account === null) {
                continue;
            }

            $debitPiasters = (int) ($line['debit_piasters'] ?? 0);
            $creditPiasters = (int) ($line['credit_piasters'] ?? 0);
            $debitMg = (int) ($line['debit_mg'] ?? 0);
            $creditMg = (int) ($line['credit_mg'] ?? 0);

            if ($debitPiasters > 0) {
                $moneyDebits[$accountId] = true;
            }
            if ($creditPiasters > 0) {
                $moneyCredits[$accountId] = true;
            }

            if (($moneyDebits[$accountId] ?? false) && ($moneyCredits[$accountId] ?? false)) {
                throw LedgerException::selfOffsettingJournal($account->code, 'money');
            }

            if ($debitMg > 0 || $creditMg > 0) {
                $karat = isset($line['karat']) && $line['karat'] !== null
                    ? (int) $line['karat']
                    : ($account->karat !== null ? (int) $account->karat : $defaultKarat);

                if ($debitMg > 0) {
                    $goldDebits[$accountId][$karat] = true;
                }
                if ($creditMg > 0) {
                    $goldCredits[$accountId][$karat] = true;
                }

                if (($goldDebits[$accountId][$karat] ?? false) && ($goldCredits[$accountId][$karat] ?? false)) {
                    throw LedgerException::selfOffsettingJournal($account->code, "{$karat}k gold");
                }
            }
        }
    }

    /**
     * Validate that applying the given journal lines never drives any merchant's money payable or
     * per-karat unreserved gold payable balance negative (F-P3-02, F-P3-05, F-P3-06).
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  Collection<int, LedgerAccount>|\Illuminate\Support\Collection<int, LedgerAccount>  $accounts
     */
    private function assertMerchantBalancesNonNegativeAfterLines(
        Shop $shop,
        array $lines,
        $accounts,
        bool $isReversal,
    ): void {
        $defaultKarat = (int) ($shop->settings?->default_karat ?? 21);

        /** @var array<int, int> $moneyDeltas */
        $moneyDeltas = [];
        /** @var array<int, array<int, int>> $goldDeltasByMerchantKarat */
        $goldDeltasByMerchantKarat = [];

        foreach ($lines as $line) {
            /** @var LedgerAccount|null $account */
            $account = $accounts->get((int) $line['ledger_account_id']);
            if ($account === null || $account->merchant_id === null) {
                continue;
            }

            $merchantId = (int) $account->merchant_id;

            if ($account->account_role === LedgerAccountRole::MERCHANT_PAYABLE_MONEY) {
                $delta = (int) ($line['credit_piasters'] ?? 0) - (int) ($line['debit_piasters'] ?? 0);
                $moneyDeltas[$merchantId] = ($moneyDeltas[$merchantId] ?? 0) + $delta;
            } elseif ($account->account_role === LedgerAccountRole::MERCHANT_PAYABLE_GOLD) {
                $debitMg = (int) ($line['debit_mg'] ?? 0);
                $creditMg = (int) ($line['credit_mg'] ?? 0);
                if ($debitMg > 0 || $creditMg > 0) {
                    $karat = isset($line['karat']) && $line['karat'] !== null
                        ? (int) $line['karat']
                        : ($account->karat !== null ? (int) $account->karat : $defaultKarat);
                    $delta = $creditMg - $debitMg;
                    $goldDeltasByMerchantKarat[$merchantId][$karat] = ($goldDeltasByMerchantKarat[$merchantId][$karat] ?? 0) + $delta;
                }
            }
        }

        $touchedMerchants = array_unique(array_merge(array_keys($moneyDeltas), array_keys($goldDeltasByMerchantKarat)));
        sort($touchedMerchants, SORT_NUMERIC);

        foreach ($touchedMerchants as $merchantId) {
            $moneyDelta = $moneyDeltas[$merchantId] ?? 0;
            $karatDeltas = $goldDeltasByMerchantKarat[$merchantId] ?? [];

            $needsGoldCheck = false;
            foreach ($karatDeltas as $delta) {
                if ($delta < 0) {
                    $needsGoldCheck = true;
                    break;
                }
            }

            if ($moneyDelta >= 0 && ! $needsGoldCheck) {
                continue;
            }

            $balances = $this->ledgerAccountService->deriveMerchantBalances($shop->id, $merchantId);

            if ($moneyDelta < 0 && ($balances['money_payable_piasters'] + $moneyDelta) < 0) {
                $required = abs($moneyDelta);
                throw $isReversal
                    ? LedgerException::insufficientMoneyForReversal($balances['money_payable_piasters'], $required)
                    : LedgerException::insufficientMerchantMoneyBalance($balances['money_payable_piasters'], $required);
            }

            if ($needsGoldCheck) {
                $reservedByKarat = $this->ledgerAccountService->derivePendingConsignmentGoldByKarat($shop->id, $merchantId, lockForUpdate: true);

                foreach ($karatDeltas as $karat => $delta) {
                    if ($delta >= 0) {
                        continue;
                    }

                    $requiredMg = abs($delta);
                    $availableTotal = (int) ($balances['gold_payable_by_karat'][$karat] ?? 0);
                    $reservedMg = (int) ($reservedByKarat[$karat] ?? 0);
                    $availableUnreserved = max(0, $availableTotal - $reservedMg);

                    if ($requiredMg > $availableTotal) {
                        throw $isReversal
                            ? LedgerException::insufficientGoldForReversal($karat, $availableUnreserved, $requiredMg)
                            : LedgerException::insufficientMerchantGoldBalance($availableTotal, $requiredMg, $karat);
                    }

                    if ($requiredMg > $availableUnreserved) {
                        throw $isReversal
                            ? LedgerException::insufficientGoldForReversal($karat, $availableUnreserved, $requiredMg)
                            : LedgerException::goldReservedForConsignment($karat, $availableUnreserved, $reservedMg, $requiredMg);
                    }
                }
            }
        }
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

    private function lockAndValidateOptionalBranch(Shop $lockedShop, User $lockedActor, int $branchId): void
    {
        if (! $lockedShop->has_branches) {
            throw InventoryException::invalidBranchForOperation(
                'Branchless shops cannot attach a branch_id to journal entries.'
            );
        }

        /** @var Branch|null $lockedBranch */
        $lockedBranch = Branch::query()
            ->where('shop_id', $lockedShop->id)
            ->where('id', $branchId)
            ->lockForUpdate()
            ->first();

        if ($lockedBranch === null) {
            throw InventoryException::invalidBranchForOperation('Branch is inactive or does not belong to this shop.');
        }

        // F-P3-14: Verify active branch membership BEFORE exposing inactive branch status.
        if (! $lockedActor->hasAllBranchesAccess()) {
            $hasAccess = BranchUser::query()
                ->where('shop_id', $lockedShop->id)
                ->where('branch_id', $lockedBranch->id)
                ->where('user_id', $lockedActor->id)
                ->where('is_active', true)
                ->lockForUpdate()
                ->exists();

            if (! $hasAccess) {
                throw TenantContextException::unauthorizedBranch();
            }
        }

        if (! $lockedBranch->is_active) {
            throw InventoryException::invalidBranchForOperation('Branch is inactive or does not belong to this shop.');
        }
    }

    private function requireNonNegativeInt(mixed $value, string $field): int
    {
        if (is_float($value) || (is_string($value) && ! ctype_digit($value))) {
            throw LedgerException::invalidJournalLines("Field '{$field}' must be a non-negative integer.");
        }

        if (! is_int($value) && ! is_string($value)) {
            throw LedgerException::invalidJournalLines("Field '{$field}' must be a non-negative integer.");
        }

        $intValue = (int) $value;
        if ($intValue < 0) {
            throw LedgerException::invalidJournalLines("Field '{$field}' cannot be negative.");
        }

        return $intValue;
    }

    private function safeAdd(int $a, int $b): int
    {
        if ($b > PHP_INT_MAX - $a) {
            throw LedgerException::invalidJournalLines('Journal entry line totals exceed safe integer arithmetic bounds.');
        }

        return $a + $b;
    }

    private function resolveEntryNumber(int $shopId, ?string $requested): string
    {
        if ($requested !== null && trim($requested) !== '') {
            $normalized = strtoupper(trim($requested));
            $exists = JournalEntry::query()
                ->where('shop_id', $shopId)
                ->where('entry_number', $normalized)
                ->exists();

            if ($exists) {
                throw LedgerException::duplicateDocumentNumber('Journal entry number', $normalized);
            }

            return $normalized;
        }

        $seq = JournalEntry::query()->where('shop_id', $shopId)->count() + 1;

        do {
            $candidate = sprintf('JE-%06d', $seq);
            $exists = JournalEntry::query()
                ->where('shop_id', $shopId)
                ->where('entry_number', $candidate)
                ->exists();
            $seq++;
        } while ($exists);

        return $candidate;
    }
}
