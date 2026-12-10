<?php

namespace App\Services\Recovery;

use App\Contracts\Receipts\ExternalReceiptClient;
use App\Enums\ReceiptDeliveryStatus;
use App\Enums\RecoveryDiscrepancyStatus;
use App\Enums\RecoveryDiscrepancyType;
use App\Enums\RecoveryStepName;
use App\Enums\RecoveryStepStatus;
use App\Exceptions\RecoveryException;
use App\Models\Branch;
use App\Models\Invoice;
use App\Models\ReceiptDelivery;
use App\Models\RecoveryDiscrepancy;
use App\Models\RecoveryRun;
use App\Models\RecoveryRunStep;
use App\Models\Shop;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Receipts\ReceiptDeliveryWorkerService;
use App\Support\Receipts\ExternalReceiptRecord;
use App\Support\Recovery\DurableOperationRecord;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Reconciles Shop A's transactional receipt outbox against the External Receipt Service
 * strictly OUTSIDE database transactions, then delivers remaining queued receipts once (Ticket 05 RECOVERY-003 & RECOVERY-006).
 *
 * Guarantees:
 * - Sale #1 (lost ACK): matched externally by idempotency_key without resending (received_count remains 1).
 * - Sale #2 (queued): delivered once via ReceiptDeliveryWorkerService (received_count = 1).
 * - Orphaned external receipt (no durable log & no DB invoice): flagged MANUAL_REVIEW_REQUIRED with ZERO financial fabrication!
 * - External receipt service outage: propagates exception fail-closed so recovery NEVER silently succeeds.
 */
class ReceiptReconciliationService
{
    public function __construct(
        private readonly ExternalReceiptClient $externalReceiptClient,
        private readonly ReceiptDeliveryWorkerService $deliveryWorkerService,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Step 1: Query External Receipt Service outside any DB TX, reconcile local outbox rows (matching lost-ACK receipts
     * without resending), and flag orphaned / duplicated / conflicting external receipts with ZERO fabrication.
     *
     * @param  array<string, DurableOperationRecord>  $validDurableOpsByReceiptKey
     * @return array{
     *     external_count: int,
     *     matched_lost_ack: int,
     *     already_delivered: int,
     *     queued_for_delivery: int,
     *     orphaned_external: int,
     *     conflicts: int,
     *     duplicates: int
     * }
     */
    public function reconcileExternalReceipts(
        RecoveryRun $run,
        string $leaseToken,
        array $validDurableOpsByReceiptKey,
        ?User $actor = null,
    ): array {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('ReceiptReconciliationService::reconcileExternalReceipts() must execute strictly outside any database transaction.');
        }

        $shopId = (int) $run->shop_id;
        $this->assertActiveRunLease($shopId, (int) $run->id, $leaseToken);

        // Fail-closed external call strictly outside DB transaction!
        $externalRecords = $this->externalReceiptClient->listForShop($shopId);

        /** @var array<string, ExternalReceiptRecord> $externalByKey */
        $externalByKey = [];
        foreach ($externalRecords as $record) {
            if ((int) $record->shopId !== $shopId) {
                continue;
            }
            $externalByKey[$record->idempotencyKey] = $record;
        }

        $localDeliveries = ReceiptDelivery::query()
            ->with('invoice')
            ->where('shop_id', $shopId)
            ->orderBy('id')
            ->get();

        $localByKey = $localDeliveries->keyBy('idempotency_key');

        $stats = [
            'external_count' => count($externalByKey),
            'matched_lost_ack' => 0,
            'already_delivered' => 0,
            'queued_for_delivery' => 0,
            'orphaned_external' => 0,
            'conflicts' => 0,
            'duplicates' => 0,
        ];

        // Pass A: Match local outbox rows against external service records.
        /** @var ReceiptDelivery $delivery */
        foreach ($localDeliveries as $delivery) {
            $key = (string) $delivery->idempotency_key;
            $ext = $externalByKey[$key] ?? null;

            if ($ext === null) {
                if ($delivery->status === ReceiptDeliveryStatus::DELIVERED) {
                    $this->persistDiscrepancy(
                        shopId: $shopId,
                        runId: (int) $run->id,
                        leaseToken: $leaseToken,
                        type: RecoveryDiscrepancyType::MISSING_EXTERNAL_RECEIPT,
                        branchId: $delivery->branch_id !== null ? (int) $delivery->branch_id : null,
                        operationNumber: $delivery->invoice?->operation_number ?? $delivery->invoice?->invoice_number,
                        invoiceNumber: $delivery->invoice?->invoice_number,
                        receiptIdempotencyKey: $key,
                        externalReceiptRef: $delivery->external_receipt_ref,
                        details: [
                            'reason' => 'Local receipt outbox is marked delivered, but external receipt service has no record.',
                            'receipt_delivery_id' => (int) $delivery->id,
                            'invoice_id' => (int) $delivery->invoice_id,
                        ],
                    );
                } else {
                    $stats['queued_for_delivery']++;
                }

                continue;
            }

            // Corroborate external payload semantic parity before marking local delivery reconciled.
            $payloadDiffs = $this->compareDeliveryWithExternalRecord($delivery, $ext);
            if ($payloadDiffs !== []) {
                $stats['conflicts']++;
                $this->persistDiscrepancy(
                    shopId: $shopId,
                    runId: (int) $run->id,
                    leaseToken: $leaseToken,
                    type: RecoveryDiscrepancyType::RECEIPT_PAYLOAD_CONFLICT,
                    branchId: $delivery->branch_id !== null ? (int) $delivery->branch_id : null,
                    operationNumber: $delivery->invoice?->operation_number ?? $delivery->invoice?->invoice_number,
                    invoiceNumber: $delivery->invoice?->invoice_number ?? $ext->invoiceNumber,
                    receiptIdempotencyKey: $key,
                    externalReceiptRef: $ext->externalReceiptRef,
                    details: [
                        'reason' => 'External receipt payload conflicts with local database invoice/receipt.',
                        'receipt_delivery_id' => (int) $delivery->id,
                        'invoice_id' => (int) $delivery->invoice_id,
                        'diffs' => $payloadDiffs,
                    ],
                );

                continue;
            }

            if ($ext->receivedCount > 1) {
                $stats['duplicates']++;
                $this->persistDiscrepancy(
                    shopId: $shopId,
                    runId: (int) $run->id,
                    leaseToken: $leaseToken,
                    type: RecoveryDiscrepancyType::DUPLICATE_EXTERNAL_RECEIPT_DELIVERY,
                    branchId: $delivery->branch_id !== null ? (int) $delivery->branch_id : null,
                    operationNumber: $delivery->invoice?->operation_number ?? $delivery->invoice?->invoice_number,
                    invoiceNumber: $delivery->invoice?->invoice_number ?? $ext->invoiceNumber,
                    receiptIdempotencyKey: $key,
                    externalReceiptRef: $ext->externalReceiptRef,
                    details: [
                        'reason' => 'External receipt service recorded multiple deliveries (received_count > 1) for this idempotency key.',
                        'received_count' => $ext->receivedCount,
                        'first_received_at' => $ext->firstReceivedAt,
                        'last_received_at' => $ext->lastReceivedAt,
                    ],
                );
            }

            if ($delivery->status === ReceiptDeliveryStatus::DELIVERED) {
                $stats['already_delivered']++;

                continue;
            }

            // Lost-ACK match (Sale #1): update local receipt_deliveries to DELIVERED without calling deliver()!
            DB::transaction(function () use ($shopId, $run, $leaseToken, $delivery, $ext, $key, $actor): void {
                Shop::query()->lockForUpdate()->findOrFail($shopId);

                /** @var RecoveryRun $lockedRun */
                $lockedRun = $this->lockAndVerifyRunLease($shopId, (int) $run->id, $leaseToken);

                /** @var ReceiptDelivery|null $lockedDelivery */
                $lockedDelivery = ReceiptDelivery::query()
                    ->where('shop_id', $shopId)
                    ->where('id', $delivery->id)
                    ->lockForUpdate()
                    ->first();

                if ($lockedDelivery === null || $lockedDelivery->status === ReceiptDeliveryStatus::DELIVERED) {
                    return;
                }

                $deliveredAt = $ext->firstReceivedAt !== ''
                    ? CarbonImmutable::parse($ext->firstReceivedAt)
                    : now();

                $lockedDelivery->update([
                    'status' => ReceiptDeliveryStatus::DELIVERED,
                    'external_receipt_ref' => mb_substr($ext->externalReceiptRef, 0, 128),
                    'last_http_status' => 200,
                    'last_error' => null,
                    'lease_token' => null,
                    'leased_until' => null,
                    'next_retry_at' => null,
                    'delivered_at' => $deliveredAt,
                ]);

                $this->upsertStep($shopId, (int) $lockedRun->id, RecoveryStepName::RECONCILE_RECEIPT, $key, RecoveryStepStatus::COMPLETED, [
                    'receipt_delivery_id' => (int) $lockedDelivery->id,
                    'invoice_id' => (int) $lockedDelivery->invoice_id,
                    'external_receipt_ref' => $ext->externalReceiptRef,
                    'received_count' => $ext->receivedCount,
                    'matched_without_resend' => true,
                ]);

                $lockedRun->update([
                    'leased_until' => now()->addSeconds($this->resolveLeaseSeconds()),
                ]);

                $this->auditLogger->log(
                    action: 'recovery.receipt.reconciled_external',
                    auditable: $lockedDelivery,
                    shopId: $shopId,
                    branchId: $lockedDelivery->branch_id !== null ? (int) $lockedDelivery->branch_id : null,
                    actor: $actor,
                    newValues: [
                        'recovery_run_id' => (int) $lockedRun->id,
                        'invoice_id' => (int) $lockedDelivery->invoice_id,
                        'idempotency_key' => $key,
                        'external_receipt_ref' => $ext->externalReceiptRef,
                        'received_count' => $ext->receivedCount,
                    ],
                );
            }, 5);

            $stats['matched_lost_ack']++;
        }

        // Pass B: Detect orphaned external receipts with NO matching DB receipt/invoice and NO valid durable op (RECOVERY-003).
        $invoiceNumbersInDb = Invoice::query()
            ->where('shop_id', $shopId)
            ->pluck('invoice_number')
            ->map(static fn (string $n): string => strtoupper(trim($n)))
            ->flip()
            ->all();

        foreach ($externalByKey as $key => $ext) {
            if ($localByKey->has($key)) {
                continue;
            }

            $extInvNum = strtoupper(trim($ext->invoiceNumber));
            if ($extInvNum !== '' && isset($invoiceNumbersInDb[$extInvNum])) {
                continue;
            }

            if (isset($validDurableOpsByReceiptKey[$key])) {
                // Durable operation existed (likely failed replay — CrossSourceReconciler handles missing DB invoice).
                continue;
            }

            // Orphaned external receipt: ZERO financial/inventory fabrication! Flag MANUAL_REVIEW_REQUIRED.
            $stats['orphaned_external']++;
            $extOpNum = isset($ext->payload['operation_number']) && is_string($ext->payload['operation_number'])
                ? strtoupper(trim($ext->payload['operation_number']))
                : ($extInvNum !== '' ? $extInvNum : null);

            $extBranchId = $this->resolveSafeBranchIdFromPayload($shopId, $ext->payload);

            $this->persistDiscrepancy(
                shopId: $shopId,
                runId: (int) $run->id,
                leaseToken: $leaseToken,
                type: RecoveryDiscrepancyType::ORPHANED_EXTERNAL_RECEIPT,
                branchId: $extBranchId,
                operationNumber: $extOpNum,
                invoiceNumber: $extInvNum !== '' ? $extInvNum : null,
                receiptIdempotencyKey: $key,
                externalReceiptRef: $ext->externalReceiptRef,
                details: [
                    'reason' => 'External receipt exists without an approved durable cashier operation or database invoice. No financial record was fabricated.',
                    'external_receipt_ref' => $ext->externalReceiptRef,
                    'received_count' => $ext->receivedCount,
                    'first_received_at' => $ext->firstReceivedAt,
                    'external_total_piasters' => isset($ext->payload['total_piasters']) ? (int) $ext->payload['total_piasters'] : null,
                    'external_total_weight_mg' => isset($ext->payload['total_weight_mg']) ? (int) $ext->payload['total_weight_mg'] : null,
                ],
            );
        }

        return $stats;
    }

    /**
     * Step 2: Deliver any remaining queued (pending) receipts for Shop A strictly outside DB transactions (Sale #2).
     *
     * @return array{claimed: int, delivered: int, retried: int, failed_permanent: int, fenced_out: int}
     */
    public function deliverPendingReceipts(
        RecoveryRun $run,
        string $leaseToken,
        ?User $actor = null,
    ): array {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('ReceiptReconciliationService::deliverPendingReceipts() must execute strictly outside any database transaction.');
        }

        $shopId = (int) $run->shop_id;
        $this->assertActiveRunLease($shopId, (int) $run->id, $leaseToken);

        // Clear any future backoff on pending rows for this shop? Only process due/pending deliveries cleanly.
        $stats = $this->deliveryWorkerService->processBatch(
            shopId: $shopId,
            maxJobs: 500,
        );

        DB::transaction(function () use ($shopId, $run, $leaseToken, $stats, $actor): void {
            Shop::query()->lockForUpdate()->findOrFail($shopId);

            /** @var RecoveryRun $lockedRun */
            $lockedRun = $this->lockAndVerifyRunLease($shopId, (int) $run->id, $leaseToken);

            $status = ($stats['retried'] > 0 || $stats['failed_permanent'] > 0)
                ? RecoveryStepStatus::FAILED
                : RecoveryStepStatus::COMPLETED;

            $this->upsertStep(
                $shopId,
                (int) $lockedRun->id,
                RecoveryStepName::DELIVER_PENDING_RECEIPT,
                '__batch__',
                $status,
                $stats,
                $status === RecoveryStepStatus::FAILED
                    ? 'One or more queued receipts failed external delivery during recovery.'
                    : null
            );

            $lockedRun->update([
                'leased_until' => now()->addSeconds(max(10, (int) config('recovery.lease_seconds', 120))),
            ]);

            if ($stats['delivered'] > 0) {
                $this->auditLogger->log(
                    action: 'recovery.receipts.pending_delivered',
                    auditable: $lockedRun,
                    shopId: $shopId,
                    actor: $actor,
                    newValues: array_merge($stats, [
                        'recovery_run_id' => (int) $lockedRun->id,
                    ]),
                );
            }
        }, 5);

        return $stats;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function compareDeliveryWithExternalRecord(ReceiptDelivery $delivery, ExternalReceiptRecord $ext): array
    {
        $diffs = [];
        $localPayload = $delivery->decodedPayload();
        $localInvNum = strtoupper(trim((string) ($delivery->invoice?->invoice_number ?? $localPayload['invoice_number'] ?? '')));
        $extInvNum = strtoupper(trim($ext->invoiceNumber));

        if ($localInvNum !== '' && $extInvNum !== '' && $localInvNum !== $extInvNum) {
            $diffs[] = [
                'field' => 'invoice_number',
                'expected' => $localInvNum,
                'actual' => $extInvNum,
            ];
        }

        $localOpNum = strtoupper(trim((string) ($delivery->invoice?->operation_number ?? $localPayload['operation_number'] ?? '')));
        $extOpNum = isset($ext->payload['operation_number']) && is_string($ext->payload['operation_number'])
            ? strtoupper(trim($ext->payload['operation_number']))
            : '';
        if ($localOpNum !== '' && $extOpNum !== '' && $localOpNum !== $extOpNum) {
            $diffs[] = [
                'field' => 'operation_number',
                'expected' => $localOpNum,
                'actual' => $extOpNum,
            ];
        }

        $localTotal = $delivery->invoice !== null
            ? (int) $delivery->invoice->total_piasters
            : (isset($localPayload['total_piasters']) ? (int) $localPayload['total_piasters'] : null);
        $extTotal = isset($ext->payload['total_piasters']) ? (int) $ext->payload['total_piasters'] : null;

        if ($localTotal !== null && $extTotal !== null && $localTotal !== $extTotal) {
            $diffs[] = [
                'field' => 'total_piasters',
                'expected' => $localTotal,
                'actual' => $extTotal,
            ];
        }

        return $diffs;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function resolveSafeBranchIdFromPayload(int $shopId, array $payload): ?int
    {
        if (! isset($payload['branch_id']) || $payload['branch_id'] === null) {
            return null;
        }

        $candidate = (int) $payload['branch_id'];
        if ($candidate <= 0) {
            return null;
        }

        return Branch::query()
            ->where('shop_id', $shopId)
            ->where('id', $candidate)
            ->exists()
            ? $candidate
            : null;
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
}
