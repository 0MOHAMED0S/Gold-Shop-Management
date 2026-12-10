<?php

namespace App\Services\Recovery;

use App\Contracts\Receipts\ExternalReceiptClient;
use App\Contracts\Recovery\DurableOperationStore;
use App\Contracts\Recovery\RecoveryExecutionHook;
use App\Enums\RecoveryDiscrepancyCategory;
use App\Enums\RecoveryDiscrepancyStatus;
use App\Enums\RecoveryDiscrepancyType;
use App\Enums\RecoveryRunStatus;
use App\Enums\RecoveryStepName;
use App\Enums\RecoveryStepStatus;
use App\Enums\RecoveryVerdict;
use App\Exceptions\ReceiptDeliveryException;
use App\Exceptions\RecoveryException;
use App\Models\Branch;
use App\Models\RecoveryDiscrepancy;
use App\Models\RecoveryRun;
use App\Models\RecoveryRunStep;
use App\Models\Shop;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Recovery\DurableClosingRecord;
use App\Support\Recovery\DurableOperationRecord;
use App\Support\Recovery\IdRemapRegistry;
use App\Support\Recovery\RecoveryPathGuard;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/**
 * Checkpointed, lease-fenced, resumable cross-source Disaster Recovery Orchestrator (Ticket 05).
 *
 * State machine:
 *   started -> validating_sources -> replaying_ops -> reconciling_receipts
 *     -> delivering_pending_receipts -> closing_period -> verifying_reconciliation
 *     -> completed | completed_with_discrepancies | failed
 *
 * Enforces:
 * - CONC-REC-02: Single active run per shop via UNIQUE(shop_id, active_slot) + lease fencing.
 * - CONC-REC-01: Zero cross-shop locking; Shop B operates concurrently throughout Shop A recovery.
 * - Invariant #2: Crash/interruption resumes cleanly from last committed step checkpoint (or expired lease).
 * - Invariant #6: External receipt outage or missing/corrupt SQLite store fails closed (verdict=unverifiable, NEVER completed).
 * - Invariant #7: Immutable audit logs recorded for every recovery lifecycle transition.
 */
class ShopRecoveryService
{
    public function __construct(
        private readonly DurableOperationStore $durableStore,
        private readonly ExternalReceiptClient $externalReceiptClient,
        private readonly DurableOperationReplayService $replayService,
        private readonly ReceiptReconciliationService $receiptReconciliationService,
        private readonly CrossSourceReconciler $reconciler,
        private readonly AuditLogger $auditLogger,
        private readonly RecoveryExecutionHook $executionHook,
    ) {}

    /**
     * Initiate (or idempotently return / resume by run_key) a cross-source recovery run for a single shop.
     */
    public function execute(
        int $shopId,
        ?string $backupSnapshotId = null,
        ?string $runKey = null,
        ?User $actor = null,
        ?RecoveryExecutionHook $hook = null,
    ): RecoveryRun {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('ShopRecoveryService::execute() must execute outside any open database transaction.');
        }

        $validatedBackupSnapshotId = $backupSnapshotId !== null && $backupSnapshotId !== ''
            ? RecoveryPathGuard::assertSafeIdentifier($backupSnapshotId, 'backup_snapshot_id', 128)
            : null;

        $effectiveRunKey = $runKey !== null && trim($runKey) !== ''
            ? trim($runKey)
            : 'rec_shop'.$shopId.'_'.now()->utc()->format('Ymd_His').'_'.Str::lower(Str::random(8));

        if (str_starts_with(strtolower($effectiveRunKey), 'restore:')) {
            throw RecoveryException::unsupportedRecoveryRunType($effectiveRunKey);
        }

        [$run, $leaseToken, $alreadyTerminal] = $this->claimOrAttachRun(
            shopId: $shopId,
            runKey: $effectiveRunKey,
            backupSnapshotId: $validatedBackupSnapshotId,
            actor: $actor,
        );

        if ($alreadyTerminal) {
            return $run->load(['steps', 'discrepancies.reviews', 'triggeredBy']);
        }

        return $this->driveRun(
            run: $run,
            leaseToken: $leaseToken,
            actor: $actor,
            hook: $hook ?? $this->executionHook,
        );
    }

    /**
     * Resume a failed, discrepancy-stopped, or expired-lease recovery run from its last committed checkpoint.
     */
    public function resume(
        RecoveryRun $run,
        ?User $actor = null,
        ?RecoveryExecutionHook $hook = null,
    ): RecoveryRun {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('ShopRecoveryService::resume() must execute outside any open database transaction.');
        }

        $shopId = (int) $run->shop_id;
        $leaseSeconds = $this->resolveLeaseSeconds();

        [$claimedRun, $leaseToken, $alreadyCompleted] = DB::transaction(function () use ($shopId, $run, $actor, $leaseSeconds): array {
            Shop::query()->lockForUpdate()->findOrFail($shopId);

            /** @var RecoveryRun $lockedRun */
            $lockedRun = RecoveryRun::query()
                ->where('shop_id', $shopId)
                ->where('id', $run->id)
                ->lockForUpdate()
                ->firstOrFail();

            // F-P5-07: Never permit selective restore runs (`restore:*` / `mode=selective_restore`)
            // or unknown run types to enter the cross-source recovery resume workflow!
            if (! $lockedRun->isCrossSourceRecoveryRun()) {
                throw RecoveryException::unsupportedRecoveryRunType((string) $lockedRun->run_key);
            }

            if ($lockedRun->status === RecoveryRunStatus::COMPLETED) {
                return [$lockedRun, '', true];
            }

            $now = now();
            if (
                $lockedRun->status->isActive()
                && $lockedRun->leased_until !== null
                && $lockedRun->leased_until->gt($now)
            ) {
                throw RecoveryException::recoveryAlreadyInProgress($shopId);
            }

            // Ensure no OTHER active run holds active_slot = 1 for this shop.
            $otherActive = RecoveryRun::query()
                ->where('shop_id', $shopId)
                ->where('id', '!=', $lockedRun->id)
                ->where('active_slot', 1)
                ->lockForUpdate()
                ->exists();

            if ($otherActive) {
                throw RecoveryException::recoveryAlreadyInProgress($shopId);
            }

            // Clear unreviewed transient outage discrepancies from prior failed attempt so a clean recovery
            // after external outage or durable store repair can converge to matched!
            $this->clearTransientOutageDiscrepancies($shopId, (int) $lockedRun->id);

            $newLeaseToken = (string) Str::uuid();
            $wasExpiredLease = $lockedRun->status->isActive();

            try {
                $lockedRun->update([
                    'status' => RecoveryRunStatus::VALIDATING_SOURCES,
                    'verdict' => RecoveryVerdict::PENDING,
                    'lease_token' => $newLeaseToken,
                    'leased_until' => $now->copy()->addSeconds($leaseSeconds),
                    'failure_code' => null,
                    'failure_reason' => null,
                    'completed_at' => null,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw RecoveryException::recoveryAlreadyInProgress($shopId);
            }

            $this->auditLogger->log(
                action: 'recovery.run.resumed',
                auditable: $lockedRun,
                shopId: $shopId,
                actor: $actor,
                newValues: [
                    'run_key' => $lockedRun->run_key,
                    'reclaimed_expired_lease' => $wasExpiredLease,
                ],
            );

            return [$lockedRun->fresh(), $newLeaseToken, false];
        }, 5);

        if ($alreadyCompleted) {
            return $claimedRun->load(['steps', 'discrepancies.reviews', 'triggeredBy']);
        }

        return $this->driveRun(
            run: $claimedRun,
            leaseToken: $leaseToken,
            actor: $actor,
            hook: $hook ?? $this->executionHook,
        );
    }

    /**
     * @return array{0: RecoveryRun, 1: string, 2: bool}
     */
    private function claimOrAttachRun(
        int $shopId,
        string $runKey,
        ?string $backupSnapshotId,
        ?User $actor,
    ): array {
        $leaseSeconds = $this->resolveLeaseSeconds();

        return DB::transaction(function () use ($shopId, $runKey, $backupSnapshotId, $actor, $leaseSeconds): array {
            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->lockForUpdate()->findOrFail($shopId);
            $now = now();

            /** @var RecoveryRun|null $existingByKey */
            $existingByKey = RecoveryRun::query()
                ->where('shop_id', $lockedShop->id)
                ->where('run_key', $runKey)
                ->lockForUpdate()
                ->first();

            if ($existingByKey !== null) {
                if (! $existingByKey->isCrossSourceRecoveryRun()) {
                    throw RecoveryException::unsupportedRecoveryRunType((string) $existingByKey->run_key);
                }

                if (in_array($existingByKey->status, [RecoveryRunStatus::COMPLETED, RecoveryRunStatus::COMPLETED_WITH_DISCREPANCIES], true)) {
                    return [$existingByKey, '', true];
                }

                if ($existingByKey->status->isActive() && $existingByKey->leased_until !== null && $existingByKey->leased_until->gt($now)) {
                    throw RecoveryException::recoveryAlreadyInProgress($shopId);
                }

                $otherActive = RecoveryRun::query()
                    ->where('shop_id', $lockedShop->id)
                    ->where('id', '!=', $existingByKey->id)
                    ->where('active_slot', 1)
                    ->lockForUpdate()
                    ->exists();

                if ($otherActive) {
                    throw RecoveryException::recoveryAlreadyInProgress($shopId);
                }

                // F-P5-07: Clear unreviewed transient outage discrepancies just like resume() so reclaiming a
                // failed run via same run_key after outage recovery can converge cleanly to matched!
                $this->clearTransientOutageDiscrepancies($shopId, (int) $existingByKey->id);

                // Reclaim failed or expired-lease run with the same run_key.
                $wasExpiredLease = $existingByKey->status->isActive();
                $newLease = (string) Str::uuid();
                try {
                    $existingByKey->update([
                        'status' => RecoveryRunStatus::STARTED,
                        'verdict' => RecoveryVerdict::PENDING,
                        'lease_token' => $newLease,
                        'leased_until' => $now->copy()->addSeconds($leaseSeconds),
                        'failure_code' => null,
                        'failure_reason' => null,
                        'completed_at' => null,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    throw RecoveryException::recoveryAlreadyInProgress($shopId);
                }

                $this->auditLogger->log(
                    action: 'recovery.run.resumed',
                    auditable: $existingByKey,
                    shopId: $shopId,
                    actor: $actor,
                    newValues: [
                        'run_key' => $runKey,
                        'via' => 'same_run_key',
                        'reclaimed_expired_lease' => $wasExpiredLease,
                    ],
                );

                return [$existingByKey->fresh(), $newLease, false];
            }

            // CONC-REC-02: Enforce strictly one active recovery run per shop.
            $activeRun = RecoveryRun::query()
                ->where('shop_id', $lockedShop->id)
                ->where('active_slot', 1)
                ->lockForUpdate()
                ->first();

            if ($activeRun !== null) {
                throw RecoveryException::recoveryAlreadyInProgress($shopId);
            }

            // Seed id_map from the latest completed restore run for this snapshot (if any) so restore-level remaps carry forward.
            $seedIdMap = [];
            if ($backupSnapshotId !== null && trim($backupSnapshotId) !== '') {
                $latestRestore = RecoveryRun::query()
                    ->where('shop_id', $lockedShop->id)
                    ->where('backup_snapshot_id', trim($backupSnapshotId))
                    ->where('run_key', 'like', 'restore:%')
                    ->where('status', RecoveryRunStatus::COMPLETED->value)
                    ->orderByDesc('id')
                    ->first();

                if ($latestRestore !== null) {
                    $restoreCheckpoint = $latestRestore->decodedCheckpoint();
                    if (is_array($restoreCheckpoint['id_map'] ?? null)) {
                        $seedIdMap = $restoreCheckpoint['id_map'];
                    }
                }
            }

            $leaseToken = (string) Str::uuid();
            $initialCheckpoint = [
                'mode' => 'cross_source_recovery',
                'stage' => RecoveryRunStatus::STARTED->value,
                'id_map' => $seedIdMap,
                'replayed_operations' => [],
            ];

            try {
                /** @var RecoveryRun $run */
                $run = RecoveryRun::query()->create([
                    'shop_id' => $lockedShop->id,
                    'run_key' => $runKey,
                    'backup_snapshot_id' => $backupSnapshotId,
                    'status' => RecoveryRunStatus::STARTED,
                    'verdict' => RecoveryVerdict::PENDING,
                    'lease_token' => $leaseToken,
                    'leased_until' => $now->copy()->addSeconds($leaseSeconds),
                    'checkpoint_json' => json_encode($initialCheckpoint, JSON_THROW_ON_ERROR),
                    'triggered_by' => $actor?->id,
                    'started_at' => $now,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw RecoveryException::recoveryAlreadyInProgress($shopId);
            }

            $this->auditLogger->log(
                action: 'recovery.run.started',
                auditable: $run,
                shopId: $shopId,
                actor: $actor,
                newValues: [
                    'run_key' => $runKey,
                    'backup_snapshot_id' => $backupSnapshotId,
                ],
            );

            return [$run->fresh(), $leaseToken, false];
        }, 5);
    }

    private function driveRun(
        RecoveryRun $run,
        string $leaseToken,
        ?User $actor,
        RecoveryExecutionHook $hook,
    ): RecoveryRun {
        $shopId = (int) $run->shop_id;
        $idMap = IdRemapRegistry::fromCheckpoint($run->decodedCheckpoint());

        try {
            // =================================================================
            // STAGE 1: VALIDATING_SOURCES (Fail-Closed on missing/corrupt store or unreachable receipt service)
            // =================================================================
            $run = $this->transitionStage($shopId, (int) $run->id, $leaseToken, RecoveryRunStatus::VALIDATING_SOURCES);

            $storeHealth = $this->durableStore->verifyIntegrity($shopId);
            // F-P5-03: Fail whole-store ONLY on physical/structural SQLite corruption (missing, empty,
            // PRAGMA integrity_check failure, or missing schema tables). Individual row checksum/HMAC
            // tampering is classified per-row as DURABLE_LOG_CHECKSUM_INVALID (never replayed/trusted)
            // while remaining valid operations are still inspected and replayed safely.
            if (
                ! $storeHealth['exists']
                || $storeHealth['integrity_check'] !== 'ok'
                || ! (bool) ($storeHealth['structurally_valid'] ?? true)
            ) {
                $this->recordStepAndDiscrepancyAndFailUnverifiable(
                    shopId: $shopId,
                    run: $run,
                    leaseToken: $leaseToken,
                    stepName: RecoveryStepName::VALIDATE_SOURCES,
                    discrepancyType: RecoveryDiscrepancyType::DURABLE_STORE_CORRUPTED,
                    failureCode: 'DURABLE_STORE_UNAVAILABLE_OR_CORRUPTED',
                    failureReason: (string) ($storeHealth['error'] ?? 'SQLite durable store missing or failed PRAGMA integrity_check.'),
                    details: $storeHealth,
                    actor: $actor,
                );

                return $run->fresh(['steps', 'discrepancies.reviews', 'triggeredBy']);
            }

            /** @var list<DurableOperationRecord> $validOps */
            $validOps = [];
            /** @var array<string, DurableOperationRecord> $validOpsByReceiptKey */
            $validOpsByReceiptKey = [];
            /** @var list<DurableClosingRecord> $validClosings */
            $validClosings = [];
            $corruptRowCount = 0;

            try {
                foreach ($this->durableStore->listOperationsForShop($shopId) as $entry) {
                    /** @var DurableOperationRecord $op */
                    $op = $entry['record'];
                    if (! $entry['checksum_valid'] || ! $entry['hmac_valid']) {
                        $corruptRowCount++;
                        $this->persistDiscrepancy(
                            shopId: $shopId,
                            runId: (int) $run->id,
                            leaseToken: $leaseToken,
                            type: RecoveryDiscrepancyType::DURABLE_LOG_CHECKSUM_INVALID,
                            branchId: $this->safeBranchId($shopId, $op->branchId, $idMap),
                            operationNumber: strtoupper(trim($op->operationNumber)),
                            invoiceNumber: strtoupper(trim($op->invoiceNumber)),
                            receiptIdempotencyKey: $op->receiptIdempotencyKey,
                            externalReceiptRef: null,
                            details: [
                                'reason' => 'Refused to replay tampered/corrupted durable cashier operation row.',
                                'checksum_valid' => $entry['checksum_valid'],
                                'hmac_valid' => $entry['hmac_valid'],
                            ],
                        );

                        continue;
                    }

                    $validOps[] = $op;
                    $validOpsByReceiptKey[$op->receiptIdempotencyKey] = $op;
                }

                foreach ($this->durableStore->listDailyClosingsForShop($shopId) as $entry) {
                    /** @var DurableClosingRecord $closing */
                    $closing = $entry['record'];
                    if (! $entry['checksum_valid'] || ! $entry['hmac_valid']) {
                        $corruptRowCount++;
                        $this->persistDiscrepancy(
                            shopId: $shopId,
                            runId: (int) $run->id,
                            leaseToken: $leaseToken,
                            type: RecoveryDiscrepancyType::DURABLE_LOG_CHECKSUM_INVALID,
                            branchId: null,
                            operationNumber: 'PERIOD-'.$closing->periodNumber,
                            invoiceNumber: null,
                            receiptIdempotencyKey: null,
                            externalReceiptRef: null,
                            details: [
                                'reason' => 'Refused to replay tampered/corrupted durable daily closing row.',
                                'period_number' => $closing->periodNumber,
                                'business_date' => $closing->businessDate,
                                'checksum_valid' => $entry['checksum_valid'],
                                'hmac_valid' => $entry['hmac_valid'],
                            ],
                        );

                        continue;
                    }

                    $validClosings[] = $closing;
                }
            } catch (Throwable $e) {
                $this->recordStepAndDiscrepancyAndFailUnverifiable(
                    shopId: $shopId,
                    run: $run,
                    leaseToken: $leaseToken,
                    stepName: RecoveryStepName::VALIDATE_SOURCES,
                    discrepancyType: RecoveryDiscrepancyType::DURABLE_STORE_CORRUPTED,
                    failureCode: 'DURABLE_STORE_UNAVAILABLE_OR_CORRUPTED',
                    failureReason: $e->getMessage(),
                    details: ['error' => $e->getMessage()],
                    actor: $actor,
                );

                return $run->fresh(['steps', 'discrepancies.reviews', 'triggeredBy']);
            }

            // Probe External Receipt Service reachability outside TX before mutating anything (fail-closed!).
            try {
                $this->externalReceiptClient->listForShop($shopId);
            } catch (Throwable $e) {
                $this->recordStepAndDiscrepancyAndFailUnverifiable(
                    shopId: $shopId,
                    run: $run,
                    leaseToken: $leaseToken,
                    stepName: RecoveryStepName::VALIDATE_SOURCES,
                    discrepancyType: RecoveryDiscrepancyType::EXTERNAL_RECEIPT_SERVICE_UNVERIFIABLE,
                    failureCode: 'EXTERNAL_RECEIPT_SERVICE_UNVERIFIABLE',
                    failureReason: $e->getMessage(),
                    details: ['error' => $e->getMessage()],
                    actor: $actor,
                );

                return $run->fresh(['steps', 'discrepancies.reviews', 'triggeredBy']);
            }

            $this->markStep($shopId, (int) $run->id, $leaseToken, RecoveryStepName::VALIDATE_SOURCES, '__step__', RecoveryStepStatus::COMPLETED, [
                'valid_operations' => count($validOps),
                'valid_closings' => count($validClosings),
                'corrupted_rows' => $corruptRowCount,
            ]);

            // =================================================================
            // STAGE 2: REPLAYING_OPS (Ordered deterministically, checkpointed per op)
            // =================================================================
            $run = $this->transitionStage($shopId, (int) $run->id, $leaseToken, RecoveryRunStatus::REPLAYING_OPS);

            usort($validOps, static function (DurableOperationRecord $a, DurableOperationRecord $b): int {
                $cmp = strcmp($a->committedAt, $b->committedAt);

                return $cmp !== 0 ? $cmp : strcmp($a->operationNumber, $b->operationNumber);
            });

            foreach ($validOps as $operation) {
                $itemKey = strtoupper(trim($operation->operationNumber));
                if ($this->isStepCompletedOrSkipped($shopId, (int) $run->id, RecoveryStepName::REPLAY_OP, $itemKey)) {
                    continue;
                }

                $hook->beforeReplayOperation($run, $operation);

                $this->replayService->replayOperation(
                    run: $run,
                    leaseToken: $leaseToken,
                    operation: $operation,
                    idMap: $idMap,
                    recoveryActor: $actor,
                );

                $run = $run->fresh();
                $hook->afterReplayOperation($run, $operation);
            }

            // =================================================================
            // STAGE 3: RECONCILING_RECEIPTS (Strictly OUTSIDE DB TX — matches Sale #1 lost-ACK without resending!)
            // =================================================================
            $run = $this->transitionStage($shopId, (int) $run->id, $leaseToken, RecoveryRunStatus::RECONCILING_RECEIPTS);

            try {
                $this->receiptReconciliationService->reconcileExternalReceipts(
                    run: $run,
                    leaseToken: $leaseToken,
                    validDurableOpsByReceiptKey: $validOpsByReceiptKey,
                    actor: $actor,
                );
            } catch (ReceiptDeliveryException $e) {
                $this->recordStepAndDiscrepancyAndFailUnverifiable(
                    shopId: $shopId,
                    run: $run,
                    leaseToken: $leaseToken,
                    stepName: RecoveryStepName::RECONCILE_RECEIPT,
                    discrepancyType: RecoveryDiscrepancyType::EXTERNAL_RECEIPT_SERVICE_UNVERIFIABLE,
                    failureCode: 'EXTERNAL_RECEIPT_SERVICE_UNVERIFIABLE',
                    failureReason: $e->getMessage(),
                    details: ['error' => $e->getMessage(), 'http_status' => $e->statusCode],
                    actor: $actor,
                );

                return $run->fresh(['steps', 'discrepancies.reviews', 'triggeredBy']);
            }

            $run = $run->fresh();
            $hook->afterReceiptReconciliationBeforePendingDelivery($run);

            // =================================================================
            // STAGE 4: DELIVERING_PENDING_RECEIPTS (Strictly OUTSIDE DB TX — delivers Sale #2 once!)
            // =================================================================
            $run = $this->transitionStage($shopId, (int) $run->id, $leaseToken, RecoveryRunStatus::DELIVERING_PENDING_RECEIPTS);

            $deliveryStats = $this->receiptReconciliationService->deliverPendingReceipts(
                run: $run,
                leaseToken: $leaseToken,
                actor: $actor,
            );

            // If external delivery encountered transient failure, verify external reachability fail-closed!
            if ($deliveryStats['retried'] > 0) {
                try {
                    $this->externalReceiptClient->listForShop($shopId);
                } catch (Throwable $e) {
                    $this->recordStepAndDiscrepancyAndFailUnverifiable(
                        shopId: $shopId,
                        run: $run,
                        leaseToken: $leaseToken,
                        stepName: RecoveryStepName::DELIVER_PENDING_RECEIPT,
                        discrepancyType: RecoveryDiscrepancyType::EXTERNAL_RECEIPT_SERVICE_UNVERIFIABLE,
                        failureCode: 'EXTERNAL_RECEIPT_SERVICE_UNVERIFIABLE',
                        failureReason: $e->getMessage(),
                        details: ['delivery_stats' => $deliveryStats, 'error' => $e->getMessage()],
                        actor: $actor,
                    );

                    return $run->fresh(['steps', 'discrepancies.reviews', 'triggeredBy']);
                }
            }

            // =================================================================
            // STAGE 5: CLOSING_PERIOD (Re-apply durable daily closings ONLY on semantic parity)
            // =================================================================
            $run = $this->transitionStage($shopId, (int) $run->id, $leaseToken, RecoveryRunStatus::CLOSING_PERIOD);

            usort($validClosings, static fn (DurableClosingRecord $a, DurableClosingRecord $b): int => $a->periodNumber <=> $b->periodNumber);

            $hasBlockingDiscrepancies = RecoveryDiscrepancy::query()
                ->where('shop_id', $shopId)
                ->where('recovery_run_id', $run->id)
                ->whereIn('category', [
                    RecoveryDiscrepancyCategory::MISSING->value,
                    RecoveryDiscrepancyCategory::CONFLICTING->value,
                    RecoveryDiscrepancyCategory::UNVERIFIABLE->value,
                ])
                ->exists();

            foreach ($validClosings as $closingRecord) {
                $stepKey = 'period:'.$closingRecord->periodNumber;
                if ($this->isStepCompletedOrSkipped($shopId, (int) $run->id, RecoveryStepName::CLOSE_PERIOD, $stepKey)) {
                    continue;
                }

                $hook->beforeClosePeriod($run, $closingRecord->periodNumber);

                $this->replayService->replayDailyClosing(
                    run: $run,
                    leaseToken: $leaseToken,
                    closingRecord: $closingRecord,
                    idMap: $idMap,
                    hasBlockingDiscrepancies: $hasBlockingDiscrepancies,
                    recoveryActor: $actor,
                );
            }

            // =================================================================
            // STAGE 6: VERIFYING_RECONCILIATION (3-Way Categorized Diff + Holistic Invariants)
            // =================================================================
            $run = $this->transitionStage($shopId, (int) $run->id, $leaseToken, RecoveryRunStatus::VERIFYING_RECONCILIATION);

            $report = $this->reconciler->reconcile(
                shopId: $shopId,
                run: $run,
                idMap: $idMap,
                actor: $actor,
                persistDiscrepancies: true,
                recordAudit: true,
            );

            // Finalize run status & verdict strictly honoring Mandatory Invariant #6!
            DB::transaction(function () use ($shopId, $run, $leaseToken, $idMap, $report, $actor): void {
                Shop::query()->lockForUpdate()->findOrFail($shopId);

                /** @var RecoveryRun $lockedRun */
                $lockedRun = $this->lockAndVerifyRunLease($shopId, (int) $run->id, $leaseToken);

                $allRunDiscrepancies = RecoveryDiscrepancy::query()
                    ->where('shop_id', $shopId)
                    ->where('recovery_run_id', $lockedRun->id)
                    ->get();

                $finalCounts = [
                    RecoveryDiscrepancyCategory::MISSING->value => 0,
                    RecoveryDiscrepancyCategory::DUPLICATED->value => 0,
                    RecoveryDiscrepancyCategory::CONFLICTING->value => 0,
                    RecoveryDiscrepancyCategory::UNVERIFIABLE->value => 0,
                ];
                foreach ($allRunDiscrepancies as $d) {
                    $finalCounts[$d->category->value]++;
                }

                if (
                    $finalCounts[RecoveryDiscrepancyCategory::UNVERIFIABLE->value] > 0
                    || $report->verdict === RecoveryVerdict::UNVERIFIABLE
                ) {
                    $finalVerdict = RecoveryVerdict::UNVERIFIABLE;
                    $finalStatus = RecoveryRunStatus::COMPLETED_WITH_DISCREPANCIES;
                } elseif ($allRunDiscrepancies->isNotEmpty() || ! $report->matched) {
                    $finalVerdict = RecoveryVerdict::DISCREPANCIES_DETECTED;
                    $finalStatus = RecoveryRunStatus::COMPLETED_WITH_DISCREPANCIES;
                } else {
                    $finalVerdict = RecoveryVerdict::MATCHED;
                    $finalStatus = RecoveryRunStatus::COMPLETED;
                }

                $checkpoint = $lockedRun->decodedCheckpoint();
                $checkpoint['stage'] = $finalStatus->value;
                $checkpoint['id_map'] = $idMap->toArray();

                $summary = array_merge($report->summary, [
                    'verdict' => $finalVerdict->value,
                    'matched' => $finalVerdict === RecoveryVerdict::MATCHED,
                    'counts_by_category' => $finalCounts,
                    'semantic_checks' => $report->semanticChecks,
                    'id_remaps' => $idMap->remappedOnly(),
                ]);

                $this->upsertStepInTx($shopId, (int) $lockedRun->id, RecoveryStepName::VERIFY_RECONCILIATION, '__step__', RecoveryStepStatus::COMPLETED, [
                    'verdict' => $finalVerdict->value,
                    'counts_by_category' => $finalCounts,
                ]);

                $lockedRun->update([
                    'status' => $finalStatus,
                    'verdict' => $finalVerdict,
                    'lease_token' => null,
                    'leased_until' => null,
                    'checkpoint_json' => json_encode($checkpoint, JSON_THROW_ON_ERROR),
                    'summary_json' => json_encode($summary, JSON_THROW_ON_ERROR),
                    'failure_code' => null,
                    'failure_reason' => null,
                    'completed_at' => now(),
                ]);

                $this->auditLogger->log(
                    action: $finalStatus === RecoveryRunStatus::COMPLETED
                        ? 'recovery.run.completed'
                        : 'recovery.run.completed_with_discrepancies',
                    auditable: $lockedRun,
                    shopId: $shopId,
                    actor: $actor,
                    newValues: [
                        'run_key' => $lockedRun->run_key,
                        'status' => $finalStatus->value,
                        'verdict' => $finalVerdict->value,
                        'counts_by_category' => $finalCounts,
                    ],
                );
            }, 5);

            return $run->fresh(['steps', 'discrepancies.reviews', 'triggeredBy']);
        } catch (Throwable $e) {
            // F-P5-04: Never mutate recovery_runs if THIS worker lost its lease or its lease already expired!
            if (! ($e instanceof RecoveryException && $e->errorCode === 'RECOVERY_LEASE_LOST')) {
                DB::transaction(function () use ($shopId, $run, $leaseToken, $idMap, $e, $actor): void {
                    Shop::query()->lockForUpdate()->findOrFail($shopId);

                    /** @var RecoveryRun|null $lockedRun */
                    $lockedRun = RecoveryRun::query()
                        ->where('shop_id', $shopId)
                        ->where('id', $run->id)
                        ->lockForUpdate()
                        ->first();

                    if (
                        $lockedRun === null
                        || ! $lockedRun->status->isActive()
                        || $lockedRun->lease_token === null
                        || ! hash_equals($lockedRun->lease_token, $leaseToken)
                        || $lockedRun->leased_until === null
                        || ! $lockedRun->leased_until->gt(now())
                    ) {
                        return;
                    }

                    $checkpoint = $lockedRun->decodedCheckpoint();
                    $checkpoint['id_map'] = $idMap->toArray();

                    $failureCode = $e instanceof RecoveryException ? $e->errorCode : 'RECOVERY_INTERRUPTED';

                    $lockedRun->update([
                        'status' => RecoveryRunStatus::FAILED,
                        'verdict' => RecoveryVerdict::UNVERIFIABLE,
                        'lease_token' => null,
                        'leased_until' => null,
                        'checkpoint_json' => json_encode($checkpoint, JSON_THROW_ON_ERROR),
                        'failure_code' => mb_substr($failureCode, 0, 64),
                        'failure_reason' => mb_substr($e->getMessage(), 0, 2000),
                        'completed_at' => now(),
                    ]);

                    $this->auditLogger->log(
                        action: 'recovery.run.failed',
                        auditable: $lockedRun,
                        shopId: $shopId,
                        actor: $actor,
                        newValues: [
                            'run_key' => $lockedRun->run_key,
                            'failure_code' => $failureCode,
                            'failure_reason' => mb_substr($e->getMessage(), 0, 500),
                        ],
                    );
                }, 5);
            }

            throw $e;
        }
    }

    private function resolveLeaseSeconds(): int
    {
        return max(1, (int) config('recovery.lease_seconds', 120));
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

    private function transitionStage(int $shopId, int $runId, string $leaseToken, RecoveryRunStatus $nextStatus): RecoveryRun
    {
        $leaseSeconds = $this->resolveLeaseSeconds();

        return DB::transaction(function () use ($shopId, $runId, $leaseToken, $nextStatus, $leaseSeconds): RecoveryRun {
            Shop::query()->lockForUpdate()->findOrFail($shopId);

            /** @var RecoveryRun $lockedRun */
            $lockedRun = $this->lockAndVerifyRunLease($shopId, $runId, $leaseToken);

            $checkpoint = $lockedRun->decodedCheckpoint();
            $checkpoint['stage'] = $nextStatus->value;

            $lockedRun->update([
                'status' => $nextStatus,
                'leased_until' => now()->addSeconds($leaseSeconds),
                'checkpoint_json' => json_encode($checkpoint, JSON_THROW_ON_ERROR),
            ]);

            return $lockedRun->fresh();
        }, 5);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function recordStepAndDiscrepancyAndFailUnverifiable(
        int $shopId,
        RecoveryRun $run,
        string $leaseToken,
        RecoveryStepName $stepName,
        RecoveryDiscrepancyType $discrepancyType,
        string $failureCode,
        string $failureReason,
        array $details,
        ?User $actor,
    ): void {
        DB::transaction(function () use ($shopId, $run, $leaseToken, $stepName, $discrepancyType, $failureCode, $failureReason, $details, $actor): void {
            Shop::query()->lockForUpdate()->findOrFail($shopId);

            /** @var RecoveryRun $lockedRun */
            $lockedRun = $this->lockAndVerifyRunLease($shopId, (int) $run->id, $leaseToken);

            $fingerprint = RecoveryDiscrepancy::buildFingerprint(
                shopId: $shopId,
                type: $discrepancyType,
                operationNumber: null,
                invoiceNumber: null,
                receiptIdempotencyKey: null,
                externalReceiptRef: null,
            );

            RecoveryDiscrepancy::query()->firstOrCreate(
                [
                    'shop_id' => $shopId,
                    'recovery_run_id' => (int) $lockedRun->id,
                    'discrepancy_fingerprint' => $fingerprint,
                ],
                [
                    'branch_id' => null,
                    'category' => $discrepancyType->category(),
                    'discrepancy_type' => $discrepancyType,
                    'status' => RecoveryDiscrepancyStatus::MANUAL_REVIEW_REQUIRED,
                    'details_json' => json_encode($details, JSON_THROW_ON_ERROR),
                ],
            );

            $this->upsertStepInTx($shopId, (int) $lockedRun->id, $stepName, '__step__', RecoveryStepStatus::FAILED, [
                'failure_code' => $failureCode,
            ], $failureReason);

            $summary = [
                'verdict' => RecoveryVerdict::UNVERIFIABLE->value,
                'matched' => false,
                'counts_by_category' => [
                    RecoveryDiscrepancyCategory::MISSING->value => 0,
                    RecoveryDiscrepancyCategory::DUPLICATED->value => 0,
                    RecoveryDiscrepancyCategory::CONFLICTING->value => 0,
                    RecoveryDiscrepancyCategory::UNVERIFIABLE->value => 1,
                ],
                'failure_code' => $failureCode,
            ];

            $lockedRun->update([
                'status' => RecoveryRunStatus::FAILED,
                'verdict' => RecoveryVerdict::UNVERIFIABLE,
                'lease_token' => null,
                'leased_until' => null,
                'summary_json' => json_encode($summary, JSON_THROW_ON_ERROR),
                'failure_code' => mb_substr($failureCode, 0, 64),
                'failure_reason' => mb_substr($failureReason, 0, 2000),
                'completed_at' => now(),
            ]);

            $this->auditLogger->log(
                action: 'recovery.run.failed',
                auditable: $lockedRun,
                shopId: $shopId,
                actor: $actor,
                newValues: [
                    'run_key' => $lockedRun->run_key,
                    'verdict' => RecoveryVerdict::UNVERIFIABLE->value,
                    'failure_code' => $failureCode,
                    'failure_reason' => mb_substr($failureReason, 0, 500),
                ],
            );
        }, 5);
    }

    private function isStepCompletedOrSkipped(int $shopId, int $runId, RecoveryStepName $stepName, string $itemKey): bool
    {
        return RecoveryRunStep::query()
            ->where('shop_id', $shopId)
            ->where('recovery_run_id', $runId)
            ->where('step_name', $stepName->value)
            ->where('item_key', $itemKey)
            ->whereIn('status', [RecoveryStepStatus::COMPLETED->value, RecoveryStepStatus::SKIPPED->value])
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function markStep(
        int $shopId,
        int $runId,
        string $leaseToken,
        RecoveryStepName $stepName,
        string $itemKey,
        RecoveryStepStatus $status,
        array $result = [],
        ?string $errorMessage = null,
    ): void {
        DB::transaction(function () use ($shopId, $runId, $leaseToken, $stepName, $itemKey, $status, $result, $errorMessage): void {
            Shop::query()->lockForUpdate()->findOrFail($shopId);

            /** @var RecoveryRun $lockedRun */
            $lockedRun = $this->lockAndVerifyRunLease($shopId, $runId, $leaseToken);

            $this->upsertStepInTx($shopId, (int) $lockedRun->id, $stepName, $itemKey, $status, $result, $errorMessage);
            $lockedRun->update([
                'leased_until' => now()->addSeconds($this->resolveLeaseSeconds()),
            ]);
        }, 5);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function upsertStepInTx(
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
                'completed_at' => $now,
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
            'completed_at' => $now,
        ]);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function persistDiscrepancy(
        int $shopId,
        int $runId,
        string $leaseToken,
        RecoveryDiscrepancyType $type,
        ?int $branchId,
        ?string $operationNumber,
        ?string $invoiceNumber,
        ?string $receiptIdempotencyKey,
        ?string $externalReceiptRef,
        array $details,
    ): void {
        DB::transaction(function () use ($shopId, $runId, $leaseToken, $type, $branchId, $operationNumber, $invoiceNumber, $receiptIdempotencyKey, $externalReceiptRef, $details): void {
            Shop::query()->lockForUpdate()->findOrFail($shopId);
            $lockedRun = $this->lockAndVerifyRunLease($shopId, $runId, $leaseToken);

            $fingerprint = RecoveryDiscrepancy::buildFingerprint(
                shopId: $shopId,
                type: $type,
                operationNumber: $operationNumber,
                invoiceNumber: $invoiceNumber,
                receiptIdempotencyKey: $receiptIdempotencyKey,
                externalReceiptRef: $externalReceiptRef,
            );

            RecoveryDiscrepancy::query()->firstOrCreate(
                [
                    'shop_id' => $shopId,
                    'recovery_run_id' => (int) $lockedRun->id,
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

            $lockedRun->update([
                'leased_until' => now()->addSeconds($this->resolveLeaseSeconds()),
            ]);
        }, 5);
    }

    private function clearTransientOutageDiscrepancies(int $shopId, int $runId): void
    {
        RecoveryDiscrepancy::query()
            ->where('shop_id', $shopId)
            ->where('recovery_run_id', $runId)
            ->whereIn('discrepancy_type', [
                RecoveryDiscrepancyType::EXTERNAL_RECEIPT_SERVICE_UNVERIFIABLE->value,
                RecoveryDiscrepancyType::DURABLE_STORE_CORRUPTED->value,
            ])
            ->where('status', RecoveryDiscrepancyStatus::MANUAL_REVIEW_REQUIRED->value)
            ->whereDoesntHave('reviews')
            ->delete();
    }

    private function safeBranchId(int $shopId, ?int $branchId, IdRemapRegistry $idMap): ?int
    {
        if ($branchId === null) {
            return null;
        }

        $mapped = $idMap->resolve('branches', $branchId);

        return Branch::query()->where('shop_id', $shopId)->where('id', $mapped)->exists() ? $mapped : null;
    }
}
