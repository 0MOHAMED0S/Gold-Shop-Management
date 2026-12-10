<?php

namespace App\Services\Recovery;

use App\Enums\BusinessPeriodStatus;
use App\Enums\JournalEntryType;
use App\Enums\OperatingScope;
use App\Enums\RecoveryDiscrepancyStatus;
use App\Enums\RecoveryDiscrepancyType;
use App\Enums\RecoveryStepName;
use App\Enums\RecoveryStepStatus;
use App\Enums\SyncOperationStatus;
use App\Enums\SyncOperationType;
use App\Enums\SyncResolutionType;
use App\Exceptions\RecoveryException;
use App\Http\Resources\Sales\InvoiceResource;
use App\Models\Branch;
use App\Models\BusinessPeriod;
use App\Models\DailyClosing;
use App\Models\GoldItem;
use App\Models\IdempotencyKey;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\PosDevice;
use App\Models\RecoveryDiscrepancy;
use App\Models\RecoveryRun;
use App\Models\RecoveryRunStep;
use App\Models\Shop;
use App\Models\SyncOperation;
use App\Models\Treasury;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Ledger\BusinessPeriodService;
use App\Services\Sales\SaleService;
use App\Services\Sync\SyncOperationExecutor;
use App\Services\Treasury\TreasuryMovementRecorder;
use App\Support\Recovery\ClosingSemanticComparator;
use App\Support\Recovery\DurableClosingRecord;
use App\Support\Recovery\DurableOperationRecord;
use App\Support\Recovery\IdRemapRegistry;
use App\Support\Tenancy\OperatingContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Replays approved durable cashier sale operations (shop-owned & consigned, online & offline-synced)
 * and daily period closings inside short, shop-isolated InnoDB transactions (DR-Q3, DR-Q4, DR-Q6).
 *
 * Guarantees:
 * - Preserves original primary keys ONLY when unoccupied and safe; NEVER overwrites an occupied PK.
 * - Allocates fresh PKs and records explicit old_id -> new_id mappings in IdRemapRegistry whenever occupied.
 * - Restores completed idempotency_keys & sync_operations pointing to the exact recovered invoice_id so
 *   post-recovery cashier resends replay cleanly without duplicating financial postings.
 * - Never fabricates financial postings or forces a daily closing when semantic parity fails.
 */
class DurableOperationReplayService
{
    public function __construct(
        private readonly SaleService $saleService,
        private readonly TreasuryMovementRecorder $treasuryMovementRecorder,
        private readonly BusinessPeriodService $businessPeriodService,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Replay a single approved durable cashier sale operation atomically with its checkpoint step.
     *
     * @return array{
     *     action: string,
     *     operation_number: string,
     *     invoice_id: ?int,
     *     remapped: bool,
     *     discrepancy_type: ?string
     * }
     */
    public function replayOperation(
        RecoveryRun $run,
        string $leaseToken,
        DurableOperationRecord $operation,
        IdRemapRegistry $idMap,
        ?User $recoveryActor = null,
    ): array {
        $shopId = (int) $run->shop_id;
        $itemKey = strtoupper(trim($operation->operationNumber));

        return DB::transaction(function () use ($shopId, $run, $leaseToken, $operation, $idMap, $recoveryActor, $itemKey): array {
            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->with('settings')->lockForUpdate()->findOrFail($shopId);

            /** @var RecoveryRun $lockedRun */
            $lockedRun = $this->lockAndVerifyRunLease($shopId, (int) $run->id, $leaseToken);

            $existingStep = RecoveryRunStep::query()
                ->where('shop_id', $shopId)
                ->where('recovery_run_id', $lockedRun->id)
                ->where('step_name', RecoveryStepName::REPLAY_OP->value)
                ->where('item_key', $itemKey)
                ->lockForUpdate()
                ->first();

            if ($existingStep !== null && in_array($existingStep->status, [RecoveryStepStatus::COMPLETED, RecoveryStepStatus::SKIPPED], true)) {
                $this->renewRunLease($lockedRun);
                $existingResult = $existingStep->decodedResult() ?? [];

                return [
                    'action' => 'already_checkpointed',
                    'operation_number' => $itemKey,
                    'invoice_id' => isset($existingResult['invoice_id']) ? (int) $existingResult['invoice_id'] : null,
                    'remapped' => (bool) ($existingResult['remapped'] ?? false),
                    'discrepancy_type' => null,
                ];
            }

            $opNum = strtoupper(trim($operation->operationNumber));
            $invNum = strtoupper(trim($operation->invoiceNumber));

            // Idempotent deduplication check on BOTH operation_number and invoice_number within this shop.
            $byOp = Invoice::query()
                ->with(['items.goldItem', 'treasuryMovements', 'receiptDelivery'])
                ->where('shop_id', $shopId)
                ->where('operation_number', $opNum)
                ->lockForUpdate()
                ->first();

            $byInv = Invoice::query()
                ->with(['items.goldItem', 'treasuryMovements', 'receiptDelivery'])
                ->where('shop_id', $shopId)
                ->where('invoice_number', $invNum)
                ->lockForUpdate()
                ->first();

            // Identity conflict: operation_number and invoice_number point to different existing invoices or disagree.
            if ($byOp !== null && $byInv !== null && (int) $byOp->id !== (int) $byInv->id) {
                $this->recordDiscrepancy(
                    shopId: $shopId,
                    runId: (int) $lockedRun->id,
                    type: RecoveryDiscrepancyType::OPERATION_INVOICE_IDENTITY_CONFLICT,
                    branchId: $this->resolveExistingBranchId($shopId, $operation->branchId, $idMap),
                    operationNumber: $opNum,
                    invoiceNumber: $invNum,
                    receiptIdempotencyKey: $operation->receiptIdempotencyKey,
                    externalReceiptRef: null,
                    details: [
                        'reason' => 'Durable operation identifiers point to two different existing database invoices.',
                        'invoice_id_by_operation_number' => (int) $byOp->id,
                        'invoice_id_by_invoice_number' => (int) $byInv->id,
                    ],
                );
                $this->upsertStep($shopId, (int) $lockedRun->id, RecoveryStepName::REPLAY_OP, $itemKey, RecoveryStepStatus::FAILED, [
                    'conflict' => RecoveryDiscrepancyType::OPERATION_INVOICE_IDENTITY_CONFLICT->value,
                ], 'Operation and invoice identifiers conflict with distinct existing invoices.');
                $this->renewRunLease($lockedRun);

                return [
                    'action' => 'conflict',
                    'operation_number' => $opNum,
                    'invoice_id' => null,
                    'remapped' => false,
                    'discrepancy_type' => RecoveryDiscrepancyType::OPERATION_INVOICE_IDENTITY_CONFLICT->value,
                ];
            }

            $existingInvoice = $byOp ?? $byInv;
            if ($existingInvoice !== null) {
                $existingOpNum = strtoupper(trim((string) ($existingInvoice->operation_number ?? $existingInvoice->invoice_number)));
                $existingInvNum = strtoupper(trim((string) $existingInvoice->invoice_number));

                if ($existingOpNum !== $opNum || $existingInvNum !== $invNum) {
                    $this->recordDiscrepancy(
                        shopId: $shopId,
                        runId: (int) $lockedRun->id,
                        type: RecoveryDiscrepancyType::OPERATION_INVOICE_IDENTITY_CONFLICT,
                        branchId: $existingInvoice->branch_id !== null ? (int) $existingInvoice->branch_id : null,
                        operationNumber: $opNum,
                        invoiceNumber: $invNum,
                        receiptIdempotencyKey: $operation->receiptIdempotencyKey,
                        externalReceiptRef: $existingInvoice->receiptDelivery?->external_receipt_ref,
                        details: [
                            'expected_operation_number' => $opNum,
                            'actual_operation_number' => $existingOpNum,
                            'expected_invoice_number' => $invNum,
                            'actual_invoice_number' => $existingInvNum,
                            'existing_invoice_id' => (int) $existingInvoice->id,
                        ],
                    );
                    $this->upsertStep($shopId, (int) $lockedRun->id, RecoveryStepName::REPLAY_OP, $itemKey, RecoveryStepStatus::FAILED, [
                        'conflict' => RecoveryDiscrepancyType::OPERATION_INVOICE_IDENTITY_CONFLICT->value,
                    ], 'Existing invoice identity disagrees with durable operation log.');
                    $this->renewRunLease($lockedRun);

                    return [
                        'action' => 'conflict',
                        'operation_number' => $opNum,
                        'invoice_id' => (int) $existingInvoice->id,
                        'remapped' => false,
                        'discrepancy_type' => RecoveryDiscrepancyType::OPERATION_INVOICE_IDENTITY_CONFLICT->value,
                    ];
                }

                $semanticDiffs = $this->compareInvoiceWithOperation($existingInvoice, $operation);
                if ($semanticDiffs !== []) {
                    $this->recordDiscrepancy(
                        shopId: $shopId,
                        runId: (int) $lockedRun->id,
                        type: RecoveryDiscrepancyType::AMOUNT_OR_WEIGHT_MISMATCH,
                        branchId: $existingInvoice->branch_id !== null ? (int) $existingInvoice->branch_id : null,
                        operationNumber: $opNum,
                        invoiceNumber: $invNum,
                        receiptIdempotencyKey: $operation->receiptIdempotencyKey,
                        externalReceiptRef: $existingInvoice->receiptDelivery?->external_receipt_ref,
                        details: [
                            'reason' => 'Existing database invoice disagrees with durable cashier operation.',
                            'existing_invoice_id' => (int) $existingInvoice->id,
                            'diffs' => $semanticDiffs,
                        ],
                    );
                    $this->upsertStep($shopId, (int) $lockedRun->id, RecoveryStepName::REPLAY_OP, $itemKey, RecoveryStepStatus::FAILED, [
                        'conflict' => RecoveryDiscrepancyType::AMOUNT_OR_WEIGHT_MISMATCH->value,
                        'diffs' => $semanticDiffs,
                    ], 'Existing invoice amounts/items conflict with durable operation log.');
                    $this->renewRunLease($lockedRun);

                    return [
                        'action' => 'conflict',
                        'operation_number' => $opNum,
                        'invoice_id' => (int) $existingInvoice->id,
                        'remapped' => false,
                        'discrepancy_type' => RecoveryDiscrepancyType::AMOUNT_OR_WEIGHT_MISMATCH->value,
                    ];
                }

                if ($operation->originalInvoiceId !== null) {
                    $idMap->record('invoices', $operation->originalInvoiceId, (int) $existingInvoice->id);
                }
                $this->recordConsignmentJournalRemaps($shopId, $existingInvoice, $operation, $idMap);

                // Ensure idempotency_keys & sync_operations are present and pointed to existingInvoice.
                $this->restoreIdempotencyKey($shopId, $existingInvoice, $operation);
                $this->restoreSyncOperation($shopId, $existingInvoice, $operation, $idMap);

                $remapped = $operation->originalInvoiceId !== null && $operation->originalInvoiceId !== (int) $existingInvoice->id;
                $this->persistCheckpointIdMap($lockedRun, $idMap, $opNum);
                $this->upsertStep($shopId, (int) $lockedRun->id, RecoveryStepName::REPLAY_OP, $itemKey, RecoveryStepStatus::SKIPPED, [
                    'invoice_id' => (int) $existingInvoice->id,
                    'original_invoice_id' => $operation->originalInvoiceId,
                    'remapped' => $remapped,
                    'reason' => 'already_present_verified',
                ]);

                return [
                    'action' => 'skipped_existing',
                    'operation_number' => $opNum,
                    'invoice_id' => (int) $existingInvoice->id,
                    'remapped' => $remapped,
                    'discrepancy_type' => null,
                ];
            }

            // Operation is missing from DB: replay it safely through SaleService::createSaleWithinLockedTenantTransaction.
            $lockedActor = $this->resolveAndLockSaleActor($lockedShop, $operation, $idMap, $recoveryActor);
            $lockedBranch = $this->resolveAndLockBranch($lockedShop, $operation, $idMap);
            $lockedPeriod = $this->resolveAndLockPeriod($lockedShop, $operation, $idMap);

            $saleInput = is_array($operation->payload['sale_input'] ?? null)
                ? $operation->payload['sale_input']
                : [];
            $itemCodes = is_array($saleInput['item_codes'] ?? null)
                ? array_values(array_map(static fn (string $c): string => strtoupper(trim($c)), $saleInput['item_codes']))
                : [];

            $saleData = [
                'item_codes' => $itemCodes,
                'payment_method' => (string) ($saleInput['payment_method'] ?? 'cash'),
                'invoice_number' => $invNum,
                'operation_number' => $opNum,
                'customer_name' => $saleInput['customer_name'] ?? null,
                'customer_phone' => $saleInput['customer_phone'] ?? null,
                'notes' => $saleInput['notes'] ?? null,
            ];

            $soldAt = CarbonImmutable::parse((string) ($saleInput['sold_at'] ?? $operation->committedAt));

            // DR-Q3: Preserve original PK ONLY when unoccupied and safe; NEVER overwrite an occupied PK!
            $invoiceIdOverride = null;
            if ($operation->originalInvoiceId !== null && $operation->originalInvoiceId > 0) {
                $invoiceOccupied = DB::table('invoices')->where('id', $operation->originalInvoiceId)->exists();
                if (! $invoiceOccupied) {
                    $invoiceIdOverride = $operation->originalInvoiceId;
                }
            }

            $consignmentOverrides = $this->buildConsignmentJournalOverrides($shopId, $operation, $idMap, allowOriginalIds: true);

            $mappedTreasuryId = $idMap->resolve('treasuries', $operation->treasuryId);
            $resolveTreasuryCallback = function (Shop $shop, ?Branch $branch) use ($mappedTreasuryId): Treasury {
                $target = Treasury::withTrashed()
                    ->where('shop_id', $shop->id)
                    ->where('id', $mappedTreasuryId)
                    ->lockForUpdate()
                    ->first();

                if ($target !== null && $target->deleted_at === null && $target->is_active) {
                    return $target;
                }

                return $this->treasuryMovementRecorder->resolveAndLockTreasury($shop, $branch);
            };

            $auditMetadata = [
                'recovery_replayed' => true,
                'recovery_run_id' => (int) $lockedRun->id,
                'recovery_run_key' => (string) $lockedRun->run_key,
                'source_channel' => $operation->sourceChannel,
            ];

            try {
                $invoice = $this->executeReplaySaleWithPkCollisionFallback(
                    lockedShop: $lockedShop,
                    lockedActor: $lockedActor,
                    lockedBranch: $lockedBranch,
                    lockedPeriod: $lockedPeriod,
                    saleData: $saleData,
                    soldAt: $soldAt,
                    resolveTreasuryCallback: $resolveTreasuryCallback,
                    auditMetadata: $auditMetadata,
                    invoiceUuidOverride: $operation->invoiceUuid,
                    invoiceIdOverride: $invoiceIdOverride,
                    consignmentOverrides: $consignmentOverrides,
                    operation: $operation,
                    idMap: $idMap,
                );
            } catch (Throwable $replayError) {
                // Never commit fabricated or inconsistent financial state.
                $this->recordDiscrepancy(
                    shopId: $shopId,
                    runId: (int) $lockedRun->id,
                    type: RecoveryDiscrepancyType::AMOUNT_OR_WEIGHT_MISMATCH,
                    branchId: $lockedBranch?->id,
                    operationNumber: $opNum,
                    invoiceNumber: $invNum,
                    receiptIdempotencyKey: $operation->receiptIdempotencyKey,
                    externalReceiptRef: null,
                    details: [
                        'reason' => 'Durable cashier operation could not be replayed cleanly against current shop state.',
                        'error' => $replayError->getMessage(),
                        'expected_total_piasters' => $operation->totalPiasters,
                        'expected_total_weight_mg' => $operation->totalWeightMg,
                        'item_codes' => $itemCodes,
                    ],
                );
                $this->upsertStep($shopId, (int) $lockedRun->id, RecoveryStepName::REPLAY_OP, $itemKey, RecoveryStepStatus::FAILED, [
                    'error' => $replayError->getMessage(),
                ], $replayError->getMessage());
                $this->renewRunLease($lockedRun);

                return [
                    'action' => 'failed_replay',
                    'operation_number' => $opNum,
                    'invoice_id' => null,
                    'remapped' => false,
                    'discrepancy_type' => RecoveryDiscrepancyType::AMOUNT_OR_WEIGHT_MISMATCH->value,
                ];
            }

            // Verify exact semantic business-fact parity of replayed invoice; rollback via savepoint if mismatched!
            $semanticDiffs = $this->compareInvoiceWithOperation($invoice, $operation);
            if ($semanticDiffs !== []) {
                throw RecoveryException::durableLogCorrupted(
                    "Replayed invoice '{$invNum}' disagreed with durable cashier operation totals/weights.",
                    ['diffs' => $semanticDiffs]
                );
            }

            // Record DR-Q3 old_id -> new_id mappings for invoice and any consignment journals.
            if ($operation->originalInvoiceId !== null) {
                $idMap->record('invoices', $operation->originalInvoiceId, (int) $invoice->id);
            }
            $this->recordConsignmentJournalRemaps($shopId, $invoice, $operation, $idMap);

            // Restore completed idempotency_keys and sync_operations pointing strictly to recovered invoice.id.
            $this->restoreIdempotencyKey($shopId, $invoice, $operation);
            $this->restoreSyncOperation($shopId, $invoice, $operation, $idMap);

            $remapped = $operation->originalInvoiceId !== null && $operation->originalInvoiceId !== (int) $invoice->id;
            $this->persistCheckpointIdMap($lockedRun, $idMap, $opNum);

            $stepResult = [
                'invoice_id' => (int) $invoice->id,
                'original_invoice_id' => $operation->originalInvoiceId,
                'remapped' => $remapped,
                'invoice_number' => (string) $invoice->invoice_number,
                'operation_number' => (string) $invoice->operation_number,
                'total_piasters' => (int) $invoice->total_piasters,
                'total_weight_mg' => (int) $invoice->total_weight_mg,
                'source_channel' => $operation->sourceChannel,
            ];

            $this->upsertStep($shopId, (int) $lockedRun->id, RecoveryStepName::REPLAY_OP, $itemKey, RecoveryStepStatus::COMPLETED, $stepResult);

            $this->auditLogger->log(
                action: 'recovery.operation.replayed',
                auditable: $invoice,
                shopId: $shopId,
                branchId: $invoice->branch_id !== null ? (int) $invoice->branch_id : null,
                actor: $recoveryActor ?? $lockedActor,
                newValues: array_merge($stepResult, [
                    'recovery_run_id' => (int) $lockedRun->id,
                ]),
            );

            return [
                'action' => 'replayed',
                'operation_number' => $opNum,
                'invoice_id' => (int) $invoice->id,
                'remapped' => $remapped,
                'discrepancy_type' => null,
            ];
        }, 5);
    }

    /**
     * Re-apply a durable daily closing record ONLY when live business-period snapshot matches semantically
     * and zero blocking missing/conflicting discrepancies compromise the period (RECOVERY-003, RECOVERY-008, DR-Q3).
     *
     * @param  (Closure(RecoveryRun, int): void)|null  $beforeClosePeriodHook  Optional test seam right before closePeriod()
     * @return array{action: string, period_number: int, daily_closing_id: ?int, diffs: list<array<string, mixed>>}
     */
    public function replayDailyClosing(
        RecoveryRun $run,
        string $leaseToken,
        DurableClosingRecord $closingRecord,
        IdRemapRegistry $idMap,
        bool $hasBlockingDiscrepancies,
        ?User $recoveryActor = null,
        ?Closure $beforeClosePeriodHook = null,
    ): array {
        $shopId = (int) $run->shop_id;
        $stepKey = 'period:'.$closingRecord->periodNumber;

        // F-P5-04: Pre-flight active & unexpired lease verification before inspecting or mutating period state.
        $this->assertActiveRunLease($shopId, (int) $run->id, $leaseToken);

        /** @var Shop $shop */
        $shop = Shop::query()->with('settings')->findOrFail($shopId);
        $context = new OperatingContext(
            shopId: $shopId,
            shop: $shop,
            hasBranches: (bool) $shop->has_branches,
            scope: OperatingScope::SHOP,
            branchId: null,
            branch: null,
        );

        /** @var BusinessPeriod|null $period */
        $period = BusinessPeriod::query()
            ->where('shop_id', $shopId)
            ->where('period_number', $closingRecord->periodNumber)
            ->first();

        if ($period === null) {
            $diffs = [[
                'field' => 'business_period',
                'expected' => ['period_number' => $closingRecord->periodNumber, 'business_date' => $closingRecord->businessDate],
                'actual' => null,
            ]];

            $this->recordFencedClosingOutcome(
                shopId: $shopId,
                runId: (int) $run->id,
                leaseToken: $leaseToken,
                stepKey: $stepKey,
                stepStatus: RecoveryStepStatus::FAILED,
                stepResult: ['diffs' => $diffs],
                stepErrorMessage: 'Target business period missing in database.',
                discrepancyType: RecoveryDiscrepancyType::CLOSING_STATEMENT_MISMATCH,
                discrepancyDetails: [
                    'period_number' => $closingRecord->periodNumber,
                    'business_date' => $closingRecord->businessDate,
                    'reason' => 'Target business period does not exist in database for durable daily closing replay.',
                    'diffs' => $diffs,
                ],
                operationNumber: 'PERIOD-'.$closingRecord->periodNumber,
            );

            return [
                'action' => 'held_mismatch',
                'period_number' => $closingRecord->periodNumber,
                'daily_closing_id' => null,
                'diffs' => $diffs,
            ];
        }

        // Case A: Period is already closed — verify live integrity + semantic parity without duplicating closing.
        if ($period->isClosed()) {
            $statement = $this->businessPeriodService->getPeriodStatement($context, $period);
            $liveSnapshot = $this->businessPeriodService->buildPeriodSnapshot($shopId, $period);
            $diffs = ClosingSemanticComparator::compare($closingRecord, $liveSnapshot, $idMap);

            if (! (bool) ($statement['integrity_verified'] ?? false)) {
                $this->recordFencedClosingOutcome(
                    shopId: $shopId,
                    runId: (int) $run->id,
                    leaseToken: $leaseToken,
                    stepKey: $stepKey,
                    stepStatus: RecoveryStepStatus::FAILED,
                    stepResult: ['integrity_verified' => false],
                    stepErrorMessage: 'Existing daily closing failed integrity verification.',
                    discrepancyType: RecoveryDiscrepancyType::CLOSING_INTEGRITY_UNVERIFIED,
                    discrepancyDetails: [
                        'period_number' => $closingRecord->periodNumber,
                        'business_date' => $closingRecord->businessDate,
                        'daily_closing_id' => $statement['daily_closing_id'] ?? null,
                        'reason' => 'Existing closed-day statement failed live ledger integrity hash verification.',
                    ],
                    operationNumber: 'PERIOD-'.$closingRecord->periodNumber,
                );

                return [
                    'action' => 'unverifiable_integrity',
                    'period_number' => $closingRecord->periodNumber,
                    'daily_closing_id' => isset($statement['daily_closing_id']) ? (int) $statement['daily_closing_id'] : null,
                    'diffs' => [['field' => 'integrity_verified', 'expected' => true, 'actual' => false]],
                ];
            }

            if ($diffs !== []) {
                $this->recordFencedClosingOutcome(
                    shopId: $shopId,
                    runId: (int) $run->id,
                    leaseToken: $leaseToken,
                    stepKey: $stepKey,
                    stepStatus: RecoveryStepStatus::FAILED,
                    stepResult: ['diffs' => $diffs],
                    stepErrorMessage: 'Existing closed period disagrees with durable closing snapshot.',
                    discrepancyType: RecoveryDiscrepancyType::CLOSING_STATEMENT_MISMATCH,
                    discrepancyDetails: [
                        'period_number' => $closingRecord->periodNumber,
                        'business_date' => $closingRecord->businessDate,
                        'daily_closing_id' => $statement['daily_closing_id'] ?? null,
                        'reason' => 'Existing closed-day statement disagrees with durable daily closing record.',
                        'diffs' => $diffs,
                    ],
                    operationNumber: 'PERIOD-'.$closingRecord->periodNumber,
                );

                return [
                    'action' => 'held_mismatch',
                    'period_number' => $closingRecord->periodNumber,
                    'daily_closing_id' => isset($statement['daily_closing_id']) ? (int) $statement['daily_closing_id'] : null,
                    'diffs' => $diffs,
                ];
            }

            $this->recordFencedClosingOutcome(
                shopId: $shopId,
                runId: (int) $run->id,
                leaseToken: $leaseToken,
                stepKey: $stepKey,
                stepStatus: RecoveryStepStatus::SKIPPED,
                stepResult: [
                    'daily_closing_id' => isset($statement['daily_closing_id']) ? (int) $statement['daily_closing_id'] : null,
                    'integrity_verified' => true,
                ],
            );

            return [
                'action' => 'skipped_already_closed',
                'period_number' => $closingRecord->periodNumber,
                'daily_closing_id' => isset($statement['daily_closing_id']) ? (int) $statement['daily_closing_id'] : null,
                'diffs' => [],
            ];
        }

        // Case B: Period is OPEN — compute live snapshot and verify strict semantic parity BEFORE closing!
        $liveSnapshot = $this->businessPeriodService->buildPeriodSnapshot($shopId, $period);
        $diffs = ClosingSemanticComparator::compare($closingRecord, $liveSnapshot, $idMap);

        if ($hasBlockingDiscrepancies || $diffs !== []) {
            $reason = $diffs !== []
                ? 'Holding daily period close because recovered ledger/sales totals disagree with pre-failure durable closing.'
                : 'Holding daily period close because unresolved missing/conflicting discrepancies exist for this recovery run.';

            $this->recordFencedClosingOutcome(
                shopId: $shopId,
                runId: (int) $run->id,
                leaseToken: $leaseToken,
                stepKey: $stepKey,
                stepStatus: RecoveryStepStatus::FAILED,
                stepResult: [
                    'held' => true,
                    'diffs' => $diffs,
                ],
                stepErrorMessage: $reason,
                discrepancyType: RecoveryDiscrepancyType::CLOSING_STATEMENT_MISMATCH,
                discrepancyDetails: [
                    'period_number' => $closingRecord->periodNumber,
                    'business_date' => $closingRecord->businessDate,
                    'reason' => $reason,
                    'has_blocking_discrepancies' => $hasBlockingDiscrepancies,
                    'expected_invoices_count' => $closingRecord->invoicesCount,
                    'actual_invoices_count' => (int) ($liveSnapshot['invoices_count'] ?? 0),
                    'expected_invoices_total_piasters' => $closingRecord->invoicesTotalPiasters,
                    'actual_invoices_total_piasters' => (int) ($liveSnapshot['invoices_total_piasters'] ?? 0),
                    'diffs' => $diffs,
                ],
                operationNumber: 'PERIOD-'.$closingRecord->periodNumber,
            );

            return [
                'action' => 'held_mismatch',
                'period_number' => $closingRecord->periodNumber,
                'daily_closing_id' => null,
                'diffs' => $diffs,
            ];
        }

        // Semantic parity is 100% verified — re-apply daily closing via BusinessPeriodService atomically under
        // the verified recovery lease lock (F-P5-04: ZERO unfenced gap before or after closePeriod()).
        $closingActor = $this->resolveClosingActor($shop, $closingRecord, $idMap, $recoveryActor);
        $closedAt = CarbonImmutable::parse($closingRecord->closedAt);

        if ($beforeClosePeriodHook !== null) {
            $beforeClosePeriodHook($run, $closingRecord->periodNumber);
        }

        /** @var RecoveryRun|null $lockedRunRef */
        $lockedRunRef = null;
        $closed = $this->businessPeriodService->closePeriod(
            context: $context,
            targetPeriod: $period,
            data: ['notes' => $closingRecord->notes],
            actor: $closingActor,
            suppressDurableLogAppend: true,
            closedAtOverride: $closedAt,
            beforeCloseGuard: function () use ($shopId, $run, $leaseToken, &$lockedRunRef): void {
                // Canonical lock order honored: Shop::lockForUpdate() already held -> RecoveryRun::lockForUpdate() -> users -> business_periods.
                $lockedRunRef = $this->lockAndVerifyRunLease($shopId, (int) $run->id, $leaseToken);
            },
            afterCloseWithinTransaction: function (DailyClosing $dailyClosing) use ($shopId, $run, $leaseToken, $stepKey, $closingRecord, $recoveryActor, $closingActor, &$lockedRunRef): void {
                /** @var RecoveryRun $lockedRun */
                $lockedRun = $lockedRunRef ?? $this->lockAndVerifyRunLease($shopId, (int) $run->id, $leaseToken);

                $this->upsertStep($shopId, (int) $lockedRun->id, RecoveryStepName::CLOSE_PERIOD, $stepKey, RecoveryStepStatus::COMPLETED, [
                    'daily_closing_id' => (int) $dailyClosing->id,
                    'period_number' => (int) $dailyClosing->period_number,
                    'snapshot_checksum' => (string) $dailyClosing->snapshot_checksum,
                    'checksum_matches_original' => hash_equals($closingRecord->snapshotChecksum, (string) $dailyClosing->snapshot_checksum),
                ]);

                $this->renewRunLease($lockedRun);

                $this->auditLogger->log(
                    action: 'recovery.period.closed',
                    auditable: $dailyClosing,
                    shopId: $shopId,
                    actor: $recoveryActor ?? $closingActor,
                    newValues: [
                        'recovery_run_id' => (int) $lockedRun->id,
                        'period_number' => (int) $dailyClosing->period_number,
                        'daily_closing_id' => (int) $dailyClosing->id,
                        'snapshot_checksum' => (string) $dailyClosing->snapshot_checksum,
                    ],
                );
            },
        );

        /** @var DailyClosing $dailyClosing */
        $dailyClosing = $closed['daily_closing'];

        return [
            'action' => 'closed',
            'period_number' => (int) $dailyClosing->period_number,
            'daily_closing_id' => (int) $dailyClosing->id,
            'diffs' => [],
        ];
    }

    /**
     * Execute SaleService replay inside a savepoint so a concurrent foreign-tenant PRIMARY key race
     * cleanly falls back to fresh AUTO_INCREMENT PK allocation without aborting the replay (DR-Q3).
     *
     * @param  array<string, mixed>  $saleData
     * @param  array<string, mixed>  $auditMetadata
     * @param  array<int, array{journal_entry_id?: ?int, entry_number?: ?string, posted_at?: ?CarbonImmutable}>  $consignmentOverrides
     */
    private function executeReplaySaleWithPkCollisionFallback(
        Shop $lockedShop,
        User $lockedActor,
        ?Branch $lockedBranch,
        ?BusinessPeriod $lockedPeriod,
        array $saleData,
        CarbonImmutable $soldAt,
        callable $resolveTreasuryCallback,
        array $auditMetadata,
        string $invoiceUuidOverride,
        ?int $invoiceIdOverride,
        array $consignmentOverrides,
        DurableOperationRecord $operation,
        IdRemapRegistry $idMap,
    ): Invoice {
        $hasAnyIdOverride = $invoiceIdOverride !== null
            || array_filter($consignmentOverrides, static fn (array $ov): bool => isset($ov['journal_entry_id']) && $ov['journal_entry_id'] !== null) !== [];

        if (! $hasAnyIdOverride) {
            return $this->saleService->createSaleWithinLockedTenantTransaction(
                lockedShop: $lockedShop,
                lockedActor: $lockedActor,
                lockedBranch: $lockedBranch,
                data: $saleData,
                soldAtOverride: $soldAt,
                periodResolvedExplicitly: true,
                explicitActivePeriod: $lockedPeriod,
                explicitLatestPeriod: $lockedPeriod,
                resolveAndLockTreasury: $resolveTreasuryCallback(...),
                auditMetadata: $auditMetadata,
                suppressDurableLogAppend: true,
                invoiceUuidOverride: $invoiceUuidOverride,
                invoiceIdOverride: null,
                consignmentJournalOverridesByItemId: $consignmentOverrides,
            );
        }

        try {
            return DB::transaction(fn (): Invoice => $this->saleService->createSaleWithinLockedTenantTransaction(
                lockedShop: $lockedShop,
                lockedActor: $lockedActor,
                lockedBranch: $lockedBranch,
                data: $saleData,
                soldAtOverride: $soldAt,
                periodResolvedExplicitly: true,
                explicitActivePeriod: $lockedPeriod,
                explicitLatestPeriod: $lockedPeriod,
                resolveAndLockTreasury: $resolveTreasuryCallback(...),
                auditMetadata: $auditMetadata,
                suppressDurableLogAppend: true,
                invoiceUuidOverride: $invoiceUuidOverride,
                invoiceIdOverride: $invoiceIdOverride,
                consignmentJournalOverridesByItemId: $consignmentOverrides,
            ));
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'PRIMARY')) {
                throw $e;
            }

            // Concurrent tenant claimed the original PK between check and insert — allocate fresh PKs cleanly!
            $fallbackConsignmentOverrides = $this->buildConsignmentJournalOverrides(
                (int) $lockedShop->id,
                $operation,
                $idMap,
                allowOriginalIds: false
            );

            return $this->saleService->createSaleWithinLockedTenantTransaction(
                lockedShop: $lockedShop,
                lockedActor: $lockedActor,
                lockedBranch: $lockedBranch,
                data: $saleData,
                soldAtOverride: $soldAt,
                periodResolvedExplicitly: true,
                explicitActivePeriod: $lockedPeriod,
                explicitLatestPeriod: $lockedPeriod,
                resolveAndLockTreasury: $resolveTreasuryCallback(...),
                auditMetadata: $auditMetadata,
                suppressDurableLogAppend: true,
                invoiceUuidOverride: $invoiceUuidOverride,
                invoiceIdOverride: null,
                consignmentJournalOverridesByItemId: $fallbackConsignmentOverrides,
            );
        }
    }

    /**
     * @return array<int, array{journal_entry_id?: ?int, entry_number?: ?string, posted_at?: ?CarbonImmutable}>
     */
    private function buildConsignmentJournalOverrides(
        int $shopId,
        DurableOperationRecord $operation,
        IdRemapRegistry $idMap,
        bool $allowOriginalIds,
    ): array {
        $rawJournals = is_array($operation->payload['consignment_journals'] ?? null)
            ? $operation->payload['consignment_journals']
            : [];

        if ($rawJournals === []) {
            return [];
        }

        // Map original gold_item_id -> current gold_item_id using id_map + item_code lookup.
        $itemCodeByOrigId = [];
        foreach (is_array($operation->payload['items'] ?? null) ? $operation->payload['items'] : [] as $itemSnap) {
            if (is_array($itemSnap) && isset($itemSnap['gold_item_id'], $itemSnap['item_code'])) {
                $itemCodeByOrigId[(int) $itemSnap['gold_item_id']] = strtoupper(trim((string) $itemSnap['item_code']));
            }
        }

        $overrides = [];
        foreach ($rawJournals as $cj) {
            if (! is_array($cj)) {
                continue;
            }

            $origItemId = isset($cj['gold_item_id']) ? (int) $cj['gold_item_id'] : 0;
            $mappedItemId = $origItemId > 0 ? $idMap->resolve('gold_items', $origItemId) : 0;

            if ($origItemId > 0 && isset($itemCodeByOrigId[$origItemId])) {
                $byCode = GoldItem::query()
                    ->where('shop_id', $shopId)
                    ->where('code', $itemCodeByOrigId[$origItemId])
                    ->value('id');
                if ($byCode !== null) {
                    $mappedItemId = (int) $byCode;
                }
            }

            if ($mappedItemId <= 0) {
                continue;
            }

            $origJeId = isset($cj['journal_entry_id']) ? (int) $cj['journal_entry_id'] : null;
            $jeIdOverride = null;
            if ($allowOriginalIds && $origJeId !== null && $origJeId > 0) {
                $jeOccupied = DB::table('journal_entries')->where('id', $origJeId)->exists();
                if (! $jeOccupied) {
                    $jeIdOverride = $origJeId;
                }
            }

            $overrides[$mappedItemId] = [
                'journal_entry_id' => $jeIdOverride,
                'entry_number' => isset($cj['entry_number']) && is_string($cj['entry_number']) ? $cj['entry_number'] : null,
                'posted_at' => isset($cj['posted_at']) && is_string($cj['posted_at']) ? CarbonImmutable::parse($cj['posted_at']) : null,
            ];
        }

        return $overrides;
    }

    private function recordConsignmentJournalRemaps(
        int $shopId,
        Invoice $invoice,
        DurableOperationRecord $operation,
        IdRemapRegistry $idMap,
    ): void {
        $rawJournals = is_array($operation->payload['consignment_journals'] ?? null)
            ? $operation->payload['consignment_journals']
            : [];

        if ($rawJournals === []) {
            return;
        }

        $itemIds = $invoice->items->pluck('gold_item_id')->map(static fn ($id): int => (int) $id)->all();
        if ($itemIds === []) {
            return;
        }

        $actualJournals = JournalEntry::query()
            ->where('shop_id', $shopId)
            ->where('entry_type', JournalEntryType::CONSIGNMENT_SALE_PAYABLE->value)
            ->where('source_type', (new GoldItem)->getMorphClass())
            ->whereIn('source_id', $itemIds)
            ->get();

        $byEntryNumber = $actualJournals->keyBy('entry_number');
        $bySourceId = $actualJournals->keyBy('source_id');

        foreach ($rawJournals as $cj) {
            if (! is_array($cj) || ! isset($cj['journal_entry_id'])) {
                continue;
            }

            $origJeId = (int) $cj['journal_entry_id'];
            $entryNumber = isset($cj['entry_number']) ? (string) $cj['entry_number'] : null;
            $origGoldItemId = isset($cj['gold_item_id']) ? (int) $cj['gold_item_id'] : 0;
            $mappedGoldItemId = $origGoldItemId > 0 ? $idMap->resolve('gold_items', $origGoldItemId) : 0;

            /** @var JournalEntry|null $matched */
            $matched = ($entryNumber !== null ? $byEntryNumber->get($entryNumber) : null)
                ?? ($mappedGoldItemId > 0 ? $bySourceId->get($mappedGoldItemId) : null);

            if ($matched !== null && $origJeId > 0) {
                $idMap->record('journal_entries', $origJeId, (int) $matched->id);
            }
        }
    }

    /**
     * Restore completed idempotency_keys pointing strictly to recovered invoice.id (DR-Q3, RECOVERY-004).
     */
    private function restoreIdempotencyKey(
        int $shopId,
        Invoice $invoice,
        DurableOperationRecord $operation,
    ): void {
        $idemMeta = is_array($operation->payload['idempotency'] ?? null)
            ? $operation->payload['idempotency']
            : null;

        $key = is_string($idemMeta['idempotency_key'] ?? null) && $idemMeta['idempotency_key'] !== ''
            ? $idemMeta['idempotency_key']
            : $operation->idempotencyKey;

        $requestHash = is_string($idemMeta['request_hash'] ?? null) && $idemMeta['request_hash'] !== ''
            ? $idemMeta['request_hash']
            : $operation->requestHash;

        if ($key === null || $key === '' || $requestHash === null || $requestHash === '') {
            return;
        }

        $operationType = is_string($idemMeta['operation_type'] ?? null) && $idemMeta['operation_type'] !== ''
            ? $idemMeta['operation_type']
            : 'sales.invoice.create';
        $responseStatus = (int) ($idemMeta['response_status'] ?? 201);

        $responseBody = $this->buildPatchedIdempotencyResponseBody(
            $invoice,
            is_array($idemMeta['response_body'] ?? null) ? $idemMeta['response_body'] : null,
        );

        $existing = IdempotencyKey::query()
            ->where('shop_id', $shopId)
            ->where('operation_type', $operationType)
            ->where('idempotency_key', $key)
            ->lockForUpdate()
            ->first();

        if ($existing !== null) {
            $existing->update([
                'request_hash' => $requestHash,
                'status' => 'completed',
                'resource_type' => $invoice->getMorphClass(),
                'resource_id' => (int) $invoice->id,
                'response_status' => $responseStatus,
                'response_body' => json_encode($responseBody, JSON_THROW_ON_ERROR),
                'expires_at' => now()->addDays(7),
            ]);

            return;
        }

        IdempotencyKey::query()->create([
            'shop_id' => $shopId,
            'operation_type' => $operationType,
            'idempotency_key' => $key,
            'request_hash' => $requestHash,
            'status' => 'completed',
            'resource_type' => $invoice->getMorphClass(),
            'resource_id' => (int) $invoice->id,
            'response_status' => $responseStatus,
            'response_body' => json_encode($responseBody, JSON_THROW_ON_ERROR),
            'expires_at' => now()->addDays(7),
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $originalBody
     * @return array<string, mixed>
     */
    private function buildPatchedIdempotencyResponseBody(Invoice $invoice, ?array $originalBody): array
    {
        $invoice->loadMissing(['branch', 'treasury', 'items', 'soldBy', 'treasuryMovements', 'receiptDelivery']);

        if ($originalBody !== null && is_array($originalBody['data'] ?? null)) {
            $patched = $originalBody;
            $patched['data']['id'] = (int) $invoice->id;

            if (is_array($patched['data']['items'] ?? null)) {
                $itemsByCode = $invoice->items->keyBy(static fn ($it): string => strtoupper((string) $it->item_code));
                foreach ($patched['data']['items'] as $idx => $itemRow) {
                    if (! is_array($itemRow)) {
                        continue;
                    }
                    $code = strtoupper((string) ($itemRow['item_code'] ?? ''));
                    $actualItem = $itemsByCode->get($code);
                    if ($actualItem !== null) {
                        $patched['data']['items'][$idx]['id'] = (int) $actualItem->id;
                        if (array_key_exists('invoice_id', $itemRow)) {
                            $patched['data']['items'][$idx]['invoice_id'] = (int) $invoice->id;
                        }
                        if (array_key_exists('gold_item_id', $itemRow)) {
                            $patched['data']['items'][$idx]['gold_item_id'] = (int) $actualItem->gold_item_id;
                        }
                    }
                }
            }

            if (is_array($patched['data']['treasury_movements'] ?? null)) {
                $actualMovement = $invoice->treasuryMovements->first();
                foreach ($patched['data']['treasury_movements'] as $idx => $tmRow) {
                    if (! is_array($tmRow)) {
                        continue;
                    }
                    if ($actualMovement !== null) {
                        $patched['data']['treasury_movements'][$idx]['id'] = (int) $actualMovement->id;
                    }
                    if (array_key_exists('source_id', $tmRow)) {
                        $patched['data']['treasury_movements'][$idx]['source_id'] = (int) $invoice->id;
                    }
                }
            }

            if (is_array($patched['data']['receipt_delivery'] ?? null) && $invoice->receiptDelivery !== null) {
                $patched['data']['receipt_delivery']['id'] = (int) $invoice->receiptDelivery->id;
                if (array_key_exists('invoice_id', $patched['data']['receipt_delivery'])) {
                    $patched['data']['receipt_delivery']['invoice_id'] = (int) $invoice->id;
                }
            }

            return $patched;
        }

        return [
            'success' => true,
            'message' => 'Sale invoice created successfully.',
            'data' => (new InvoiceResource($invoice))->resolve(),
        ];
    }

    /**
     * Restore completed sync_operations row and device cursor for offline-synced sales (DR-Q3, DR-Q6, F-P5-06).
     *
     * Writes strictly real `sync_operations` and `pos_devices` schema columns so recovery replay produces
     * full semantic parity with SyncOperationExecutor / SyncPeriodResolutionService / SyncTreasuryResolutionService
     * and remains idempotent when replayed multiple times.
     */
    private function restoreSyncOperation(
        int $shopId,
        Invoice $invoice,
        DurableOperationRecord $operation,
        IdRemapRegistry $idMap,
    ): void {
        $syncMeta = is_array($operation->payload['offline_sync'] ?? null)
            ? $operation->payload['offline_sync']
            : null;

        if ($syncMeta === null) {
            return;
        }

        $origDeviceId = isset($syncMeta['device_id']) ? (int) $syncMeta['device_id'] : 0;
        $mappedDeviceId = $origDeviceId > 0 ? $idMap->resolve('pos_devices', $origDeviceId) : 0;

        /** @var PosDevice|null $device */
        $device = null;
        if ($mappedDeviceId > 0) {
            $device = PosDevice::query()
                ->where('shop_id', $shopId)
                ->where('id', $mappedDeviceId)
                ->lockForUpdate()
                ->first();
        }
        if ($device === null && is_string($syncMeta['device_code'] ?? null) && $syncMeta['device_code'] !== '') {
            $device = PosDevice::query()
                ->where('shop_id', $shopId)
                ->where('device_code', $syncMeta['device_code'])
                ->lockForUpdate()
                ->first();
        }

        if ($device === null) {
            return;
        }

        $sequenceNumber = (int) ($syncMeta['sequence_number'] ?? 0);
        if ($sequenceNumber <= 0) {
            return;
        }

        $origSubmittedBy = isset($syncMeta['submitted_by_user_id']) ? (int) $syncMeta['submitted_by_user_id'] : 0;
        $mappedSubmittedBy = $origSubmittedBy > 0 ? $idMap->resolve('users', $origSubmittedBy) : (int) $invoice->sold_by;
        if (! User::withTrashed()->where('shop_id', $shopId)->where('id', $mappedSubmittedBy)->exists()) {
            $mappedSubmittedBy = (int) $invoice->sold_by;
        }

        $existingSync = SyncOperation::query()
            ->where('shop_id', $shopId)
            ->where('device_id', $device->id)
            ->where('sequence_number', $sequenceNumber)
            ->lockForUpdate()
            ->first();

        $invoice->loadMissing('receiptDelivery');

        $clientCreatedAt = isset($syncMeta['client_created_at']) && is_string($syncMeta['client_created_at']) && $syncMeta['client_created_at'] !== ''
            ? CarbonImmutable::parse($syncMeta['client_created_at'])
            : ($invoice->sold_at ?? now());
        $intendedBusinessDate = isset($syncMeta['intended_business_date']) && is_string($syncMeta['intended_business_date']) && $syncMeta['intended_business_date'] !== ''
            ? $syncMeta['intended_business_date']
            : ($operation->businessDate ?? $clientCreatedAt->toDateString());
        $receivedAt = isset($syncMeta['received_at']) && is_string($syncMeta['received_at']) && $syncMeta['received_at'] !== ''
            ? CarbonImmutable::parse($syncMeta['received_at'])
            : $clientCreatedAt;
        $processedAt = isset($syncMeta['processed_at']) && is_string($syncMeta['processed_at']) && $syncMeta['processed_at'] !== ''
            ? CarbonImmutable::parse($syncMeta['processed_at'])
            : CarbonImmutable::parse($operation->committedAt);

        $operationType = is_string($syncMeta['operation_type'] ?? null)
            ? (SyncOperationType::tryFrom($syncMeta['operation_type']) ?? SyncOperationType::SALE)
            : SyncOperationType::SALE;

        $payloadJson = is_string($syncMeta['payload_json'] ?? null) && $syncMeta['payload_json'] !== ''
            ? $syncMeta['payload_json']
            : json_encode($operation->payload['sale_input'] ?? [], JSON_THROW_ON_ERROR);
        $payloadHash = is_string($syncMeta['payload_hash'] ?? null) && strlen($syncMeta['payload_hash']) === 64
            ? $syncMeta['payload_hash']
            : hash('sha256', $payloadJson);

        $attemptCount = max(1, (int) ($syncMeta['attempt_count'] ?? 1));

        // Map & validate nullable resolution metadata FKs against current shop rows to honor composite FKs cleanly.
        $resolutionType = is_string($syncMeta['resolution_type'] ?? null)
            ? SyncResolutionType::tryFrom($syncMeta['resolution_type'])
            : null;
        $blockedPeriodId = $this->resolveExistingPeriodId(
            $shopId,
            isset($syncMeta['blocked_business_period_id']) && $syncMeta['blocked_business_period_id'] !== null
                ? (int) $syncMeta['blocked_business_period_id']
                : null,
            $idMap
        );
        $blockedTreasuryId = $this->resolveExistingTreasuryId(
            $shopId,
            isset($syncMeta['blocked_treasury_id']) && $syncMeta['blocked_treasury_id'] !== null
                ? (int) $syncMeta['blocked_treasury_id']
                : null,
            $idMap
        );
        $selectedTreasuryId = $this->resolveExistingTreasuryId(
            $shopId,
            isset($syncMeta['selected_treasury_id']) && $syncMeta['selected_treasury_id'] !== null
                ? (int) $syncMeta['selected_treasury_id']
                : null,
            $idMap
        );
        $resolvedByUserId = $this->resolveExistingUserId(
            $shopId,
            isset($syncMeta['resolved_by_user_id']) && $syncMeta['resolved_by_user_id'] !== null
                ? (int) $syncMeta['resolved_by_user_id']
                : null,
            $idMap
        );
        $resolutionAction = is_string($syncMeta['resolution_action'] ?? null) && $syncMeta['resolution_action'] !== ''
            ? mb_substr($syncMeta['resolution_action'], 0, 32)
            : null;
        $resolutionReason = is_string($syncMeta['resolution_reason'] ?? null) && $syncMeta['resolution_reason'] !== ''
            ? mb_substr($syncMeta['resolution_reason'], 0, 500)
            : null;
        $resolvedAt = isset($syncMeta['resolved_at']) && is_string($syncMeta['resolved_at']) && $syncMeta['resolved_at'] !== ''
            ? CarbonImmutable::parse($syncMeta['resolved_at'])
            : null;

        // Build authoritative succeeded result_payload aligned with SyncOperationExecutor and resolution services.
        $resultPayload = SyncOperationExecutor::buildSucceededResultPayload($invoice);
        $capturedResultPayload = is_array($syncMeta['result_payload'] ?? null) ? $syncMeta['result_payload'] : [];
        if (($capturedResultPayload['late_offline_sale'] ?? false) === true) {
            $resultPayload['late_offline_sale'] = true;
            $resultPayload['original_business_date'] = is_string($capturedResultPayload['original_business_date'] ?? null)
                ? $capturedResultPayload['original_business_date']
                : $intendedBusinessDate;
        }
        if (($capturedResultPayload['treasury_override'] ?? false) === true) {
            $resultPayload['treasury_override'] = true;
            $resultPayload['blocked_treasury_id'] = $blockedTreasuryId;
            $resultPayload['selected_treasury_id'] = $selectedTreasuryId ?? (int) $invoice->treasury_id;
        }
        $encodedResultPayload = json_encode($resultPayload, JSON_THROW_ON_ERROR);

        if ($existingSync !== null) {
            $alreadyRestoredCleanly = $existingSync->status === SyncOperationStatus::SUCCEEDED
                && (int) $existingSync->result_invoice_id === (int) $invoice->id
                && $existingSync->posted_business_period_id === $invoice->business_period_id
                && $existingSync->result_payload !== null
                && $existingSync->result_payload !== ''
                && $existingSync->processing_lease_token === null
                && $existingSync->processing_started_at === null
                && $existingSync->next_retry_at === null
                && $existingSync->error_code === null
                && $existingSync->error_message === null;

            if (! $alreadyRestoredCleanly) {
                $existingSync->update([
                    'status' => SyncOperationStatus::SUCCEEDED,
                    'resolution_type' => $resolutionType ?? $existingSync->resolution_type,
                    'processing_lease_token' => null,
                    'processing_started_at' => null,
                    'attempt_count' => max((int) $existingSync->attempt_count, $attemptCount),
                    'next_retry_at' => null,
                    'result_invoice_id' => (int) $invoice->id,
                    'posted_business_period_id' => $invoice->business_period_id,
                    'result_payload' => $encodedResultPayload,
                    'error_code' => null,
                    'error_message' => null,
                    'blocked_business_period_id' => $blockedPeriodId ?? $existingSync->blocked_business_period_id,
                    'blocked_treasury_id' => $blockedTreasuryId ?? $existingSync->blocked_treasury_id,
                    'selected_treasury_id' => $selectedTreasuryId ?? $existingSync->selected_treasury_id,
                    'resolution_action' => $resolutionAction ?? $existingSync->resolution_action,
                    'resolved_by_user_id' => $resolvedByUserId ?? $existingSync->resolved_by_user_id,
                    'resolution_reason' => $resolutionReason ?? $existingSync->resolution_reason,
                    'resolved_at' => $resolvedAt ?? $existingSync->resolved_at,
                    'processed_at' => $existingSync->processed_at ?? $processedAt,
                ]);
            }
        } else {
            SyncOperation::query()->create([
                'shop_id' => $shopId,
                'branch_id' => $invoice->branch_id,
                'device_id' => $device->id,
                'submitted_by_user_id' => $mappedSubmittedBy,
                'sequence_number' => $sequenceNumber,
                'operation_type' => $operationType,
                'client_operation_id' => $syncMeta['client_operation_id'] ?? null,
                'client_created_at' => $clientCreatedAt,
                'intended_business_date' => $intendedBusinessDate,
                'received_at' => $receivedAt,
                'payload_json' => $payloadJson,
                'payload_hash' => $payloadHash,
                'status' => SyncOperationStatus::SUCCEEDED,
                'resolution_type' => $resolutionType,
                'processing_lease_token' => null,
                'processing_started_at' => null,
                'attempt_count' => $attemptCount,
                'next_retry_at' => null,
                'result_invoice_id' => (int) $invoice->id,
                'posted_business_period_id' => $invoice->business_period_id,
                'result_payload' => $encodedResultPayload,
                'error_code' => null,
                'error_message' => null,
                'blocked_business_period_id' => $blockedPeriodId,
                'blocked_treasury_id' => $blockedTreasuryId,
                'selected_treasury_id' => $selectedTreasuryId,
                'resolution_action' => $resolutionAction,
                'resolved_by_user_id' => $resolvedByUserId,
                'resolution_reason' => $resolutionReason,
                'resolved_at' => $resolvedAt,
                'processed_at' => $processedAt,
            ]);
        }

        if ((int) $device->last_processed_sequence < $sequenceNumber) {
            $device->update([
                'last_processed_sequence' => $sequenceNumber,
                'last_synced_at' => $processedAt,
            ]);
        } elseif ($device->last_synced_at === null) {
            $device->update([
                'last_synced_at' => $processedAt,
            ]);
        }
    }

    private function resolveExistingPeriodId(int $shopId, ?int $periodId, IdRemapRegistry $idMap): ?int
    {
        if ($periodId === null || $periodId <= 0) {
            return null;
        }

        $mapped = $idMap->resolve('business_periods', $periodId);

        return BusinessPeriod::query()->where('shop_id', $shopId)->where('id', $mapped)->exists() ? $mapped : null;
    }

    private function resolveExistingTreasuryId(int $shopId, ?int $treasuryId, IdRemapRegistry $idMap): ?int
    {
        if ($treasuryId === null || $treasuryId <= 0) {
            return null;
        }

        $mapped = $idMap->resolve('treasuries', $treasuryId);

        return Treasury::withTrashed()->where('shop_id', $shopId)->where('id', $mapped)->exists() ? $mapped : null;
    }

    private function resolveExistingUserId(int $shopId, ?int $userId, IdRemapRegistry $idMap): ?int
    {
        if ($userId === null || $userId <= 0) {
            return null;
        }

        $mapped = $idMap->resolve('users', $userId);

        return User::withTrashed()->where('shop_id', $shopId)->where('id', $mapped)->exists() ? $mapped : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function compareInvoiceWithOperation(Invoice $invoice, DurableOperationRecord $operation): array
    {
        $diffs = [];

        if ((int) $invoice->total_piasters !== $operation->totalPiasters) {
            $diffs[] = [
                'field' => 'total_piasters',
                'expected' => $operation->totalPiasters,
                'actual' => (int) $invoice->total_piasters,
            ];
        }

        if ((int) $invoice->total_weight_mg !== $operation->totalWeightMg) {
            $diffs[] = [
                'field' => 'total_weight_mg',
                'expected' => $operation->totalWeightMg,
                'actual' => (int) $invoice->total_weight_mg,
            ];
        }

        $expectedCodes = array_values(array_map(
            static fn (string $c): string => strtoupper(trim($c)),
            is_array($operation->payload['sale_input']['item_codes'] ?? null)
                ? $operation->payload['sale_input']['item_codes']
                : []
        ));
        sort($expectedCodes, SORT_STRING);

        $actualCodes = $invoice->items->pluck('item_code')
            ->map(static fn (string $c): string => strtoupper(trim($c)))
            ->all();
        sort($actualCodes, SORT_STRING);

        if ($expectedCodes !== [] && $expectedCodes !== $actualCodes) {
            $diffs[] = [
                'field' => 'item_codes',
                'expected' => $expectedCodes,
                'actual' => $actualCodes,
            ];
        }

        return $diffs;
    }

    private function resolveAndLockSaleActor(
        Shop $lockedShop,
        DurableOperationRecord $operation,
        IdRemapRegistry $idMap,
        ?User $recoveryActor,
    ): User {
        $candidateIds = [];
        if ($operation->actorUserId !== null && $operation->actorUserId > 0) {
            $candidateIds[] = $idMap->resolve('users', $operation->actorUserId);
            $candidateIds[] = $operation->actorUserId;
        }
        if ($recoveryActor !== null && (int) $recoveryActor->shop_id === (int) $lockedShop->id) {
            $candidateIds[] = (int) $recoveryActor->id;
        }
        if ($lockedShop->owner_user_id !== null) {
            $candidateIds[] = (int) $lockedShop->owner_user_id;
        }

        foreach (array_values(array_unique($candidateIds)) as $candidateId) {
            /** @var User|null $user */
            $user = User::query()
                ->where('shop_id', $lockedShop->id)
                ->where('id', $candidateId)
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();

            if ($user !== null) {
                return $user;
            }
        }

        /** @var User $fallback */
        $fallback = User::query()
            ->where('shop_id', $lockedShop->id)
            ->where('is_active', true)
            ->orderBy('id')
            ->lockForUpdate()
            ->firstOrFail();

        return $fallback;
    }

    private function resolveClosingActor(
        Shop $shop,
        DurableClosingRecord $closingRecord,
        IdRemapRegistry $idMap,
        ?User $recoveryActor,
    ): User {
        $candidateIds = [];
        if ($closingRecord->closedBy !== null && $closingRecord->closedBy > 0) {
            $candidateIds[] = $idMap->resolve('users', $closingRecord->closedBy);
            $candidateIds[] = $closingRecord->closedBy;
        }
        if ($recoveryActor !== null && (int) $recoveryActor->shop_id === (int) $shop->id) {
            $candidateIds[] = (int) $recoveryActor->id;
        }
        if ($shop->owner_user_id !== null) {
            $candidateIds[] = (int) $shop->owner_user_id;
        }

        foreach (array_values(array_unique($candidateIds)) as $candidateId) {
            /** @var User|null $user */
            $user = User::query()
                ->where('shop_id', $shop->id)
                ->where('id', $candidateId)
                ->where('is_active', true)
                ->first();

            if ($user !== null) {
                return $user;
            }
        }

        return User::query()
            ->where('shop_id', $shop->id)
            ->where('is_active', true)
            ->orderBy('id')
            ->firstOrFail();
    }

    private function resolveAndLockBranch(
        Shop $lockedShop,
        DurableOperationRecord $operation,
        IdRemapRegistry $idMap,
    ): ?Branch {
        if (! $lockedShop->has_branches || $operation->branchId === null) {
            return null;
        }

        $mappedBranchId = $idMap->resolve('branches', $operation->branchId);

        /** @var Branch|null $branch */
        $branch = Branch::query()
            ->where('shop_id', $lockedShop->id)
            ->where('id', $mappedBranchId)
            ->lockForUpdate()
            ->first();

        return $branch;
    }

    private function resolveAndLockPeriod(
        Shop $lockedShop,
        DurableOperationRecord $operation,
        IdRemapRegistry $idMap,
    ): ?BusinessPeriod {
        if ($operation->businessPeriodId !== null && $operation->businessPeriodId > 0) {
            $mappedPeriodId = $idMap->resolve('business_periods', $operation->businessPeriodId);

            /** @var BusinessPeriod|null $period */
            $period = BusinessPeriod::query()
                ->where('shop_id', $lockedShop->id)
                ->where('id', $mappedPeriodId)
                ->lockForUpdate()
                ->first();

            if ($period !== null) {
                return $period;
            }
        }

        if ($operation->businessDate !== null && $operation->businessDate !== '') {
            /** @var BusinessPeriod|null $byDate */
            $byDate = BusinessPeriod::query()
                ->where('shop_id', $lockedShop->id)
                ->where('business_date', $operation->businessDate)
                ->lockForUpdate()
                ->first();

            if ($byDate !== null) {
                return $byDate;
            }
        }

        /** @var BusinessPeriod|null $latest */
        $latest = BusinessPeriod::query()
            ->where('shop_id', $lockedShop->id)
            ->where('status', BusinessPeriodStatus::OPEN->value)
            ->orderByDesc('period_number')
            ->lockForUpdate()
            ->first();

        return $latest;
    }

    private function resolveExistingBranchId(int $shopId, ?int $branchId, IdRemapRegistry $idMap): ?int
    {
        if ($branchId === null) {
            return null;
        }

        $mapped = $idMap->resolve('branches', $branchId);
        $exists = Branch::query()->where('shop_id', $shopId)->where('id', $mapped)->exists();

        return $exists ? $mapped : null;
    }

    private function resolveLeaseSeconds(): int
    {
        return max(1, (int) config('recovery.lease_seconds', 120));
    }

    private function assertActiveRunLease(int $shopId, int $runId, string $leaseToken): void
    {
        /** @var RecoveryRun|null $run */
        $run = RecoveryRun::query()
            ->where('shop_id', $shopId)
            ->where('id', $runId)
            ->first();

        if (
            $run === null
            || ! $run->status->isActive()
            || $run->lease_token === null
            || ! hash_equals($run->lease_token, $leaseToken)
            || $run->leased_until === null
            || ! $run->leased_until->gt(now())
        ) {
            throw RecoveryException::recoveryLeaseLost($shopId);
        }
    }

    private function lockAndVerifyRunLease(int $shopId, int $runId, string $leaseToken): RecoveryRun
    {
        /** @var RecoveryRun $lockedRun */
        $lockedRun = RecoveryRun::query()
            ->where('shop_id', $shopId)
            ->where('id', $runId)
            ->lockForUpdate()
            ->firstOrFail();

        if (
            ! $lockedRun->status->isActive()
            || $lockedRun->lease_token === null
            || ! hash_equals($lockedRun->lease_token, $leaseToken)
            || $lockedRun->leased_until === null
            || ! $lockedRun->leased_until->gt(now())
        ) {
            throw RecoveryException::recoveryLeaseLost($shopId);
        }

        return $lockedRun;
    }

    private function renewRunLease(RecoveryRun $lockedRun): void
    {
        $lockedRun->update([
            'leased_until' => now()->addSeconds($this->resolveLeaseSeconds()),
        ]);
    }

    private function persistCheckpointIdMap(RecoveryRun $lockedRun, IdRemapRegistry $idMap, string $lastOpNumber): void
    {
        $checkpoint = $lockedRun->decodedCheckpoint();
        $checkpoint['id_map'] = $idMap->toArray();
        $checkpoint['last_replayed_operation'] = $lastOpNumber;

        $replayedOps = is_array($checkpoint['replayed_operations'] ?? null) ? $checkpoint['replayed_operations'] : [];
        if (! in_array($lastOpNumber, $replayedOps, true)) {
            $replayedOps[] = $lastOpNumber;
        }
        $checkpoint['replayed_operations'] = $replayedOps;

        $lockedRun->update([
            'checkpoint_json' => json_encode($checkpoint, JSON_THROW_ON_ERROR),
            'leased_until' => now()->addSeconds($this->resolveLeaseSeconds()),
        ]);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function upsertStep(
        int $shopId,
        int $runId,
        RecoveryStepName $stepName,
        string $itemKey,
        RecoveryStepStatus $status,
        array $result = [],
        ?string $errorMessage = null,
    ): void {
        $step = RecoveryRunStep::query()
            ->where('shop_id', $shopId)
            ->where('recovery_run_id', $runId)
            ->where('step_name', $stepName->value)
            ->where('item_key', $itemKey)
            ->first();

        $now = now();
        $encoded = $result !== [] ? json_encode($result, JSON_THROW_ON_ERROR) : null;

        if ($step !== null) {
            $step->update([
                'status' => $status,
                'attempt_count' => (int) $step->attempt_count + 1,
                'result_json' => $encoded,
                'error_message' => $errorMessage !== null ? mb_substr($errorMessage, 0, 1000) : null,
                'completed_at' => in_array($status, [RecoveryStepStatus::COMPLETED, RecoveryStepStatus::SKIPPED, RecoveryStepStatus::FAILED], true) ? $now : null,
            ]);

            return;
        }

        RecoveryRunStep::query()->create([
            'shop_id' => $shopId,
            'recovery_run_id' => $runId,
            'step_name' => $stepName,
            'item_key' => $itemKey,
            'status' => $status,
            'attempt_count' => 1,
            'result_json' => $encoded,
            'error_message' => $errorMessage !== null ? mb_substr($errorMessage, 0, 1000) : null,
            'started_at' => $now,
            'completed_at' => in_array($status, [RecoveryStepStatus::COMPLETED, RecoveryStepStatus::SKIPPED, RecoveryStepStatus::FAILED], true) ? $now : null,
        ]);
    }

    /**
     * Atomically verify active unexpired run lease, optionally record a closing discrepancy,
     * checkpoint the CLOSE_PERIOD step, and renew the lease in a single transaction (F-P5-04).
     *
     * @param  array<string, mixed>  $stepResult
     * @param  array<string, mixed>  $discrepancyDetails
     */
    private function recordFencedClosingOutcome(
        int $shopId,
        int $runId,
        string $leaseToken,
        string $stepKey,
        RecoveryStepStatus $stepStatus,
        array $stepResult = [],
        ?string $stepErrorMessage = null,
        ?RecoveryDiscrepancyType $discrepancyType = null,
        array $discrepancyDetails = [],
        ?string $operationNumber = null,
    ): void {
        DB::transaction(function () use (
            $shopId,
            $runId,
            $leaseToken,
            $stepKey,
            $stepStatus,
            $stepResult,
            $stepErrorMessage,
            $discrepancyType,
            $discrepancyDetails,
            $operationNumber,
        ): void {
            Shop::query()->lockForUpdate()->findOrFail($shopId);
            $lockedRun = $this->lockAndVerifyRunLease($shopId, $runId, $leaseToken);

            if ($discrepancyType !== null) {
                $this->recordDiscrepancy(
                    shopId: $shopId,
                    runId: (int) $lockedRun->id,
                    type: $discrepancyType,
                    branchId: null,
                    operationNumber: $operationNumber,
                    invoiceNumber: null,
                    receiptIdempotencyKey: null,
                    externalReceiptRef: null,
                    details: $discrepancyDetails,
                );
            }

            $this->upsertStep(
                $shopId,
                (int) $lockedRun->id,
                RecoveryStepName::CLOSE_PERIOD,
                $stepKey,
                $stepStatus,
                $stepResult,
                $stepErrorMessage,
            );

            $this->renewRunLease($lockedRun);
        }, 5);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function recordDiscrepancy(
        int $shopId,
        int $runId,
        RecoveryDiscrepancyType $type,
        ?int $branchId,
        ?string $operationNumber,
        ?string $invoiceNumber,
        ?string $receiptIdempotencyKey,
        ?string $externalReceiptRef,
        array $details,
    ): RecoveryDiscrepancy {
        $fingerprint = RecoveryDiscrepancy::buildFingerprint(
            shopId: $shopId,
            type: $type,
            operationNumber: $operationNumber,
            invoiceNumber: $invoiceNumber,
            receiptIdempotencyKey: $receiptIdempotencyKey,
            externalReceiptRef: $externalReceiptRef,
        );

        return RecoveryDiscrepancy::query()->firstOrCreate(
            [
                'shop_id' => $shopId,
                'recovery_run_id' => $runId,
                'discrepancy_fingerprint' => $fingerprint,
            ],
            [
                'branch_id' => $branchId,
                'category' => $type->category(),
                'discrepancy_type' => $type,
                'status' => RecoveryDiscrepancyStatus::MANUAL_REVIEW_REQUIRED,
                'operation_number' => $operationNumber,
                'invoice_number' => $invoiceNumber,
                'receipt_idempotency_key' => $receiptIdempotencyKey,
                'external_receipt_ref' => $externalReceiptRef,
                'details_json' => json_encode($details, JSON_THROW_ON_ERROR),
            ],
        );
    }
}
