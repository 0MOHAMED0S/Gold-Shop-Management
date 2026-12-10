<?php

namespace App\Services\Sync;

use App\Contracts\Sync\SyncExecutionHook;
use App\Enums\SyncOperationStatus;
use App\Enums\SyncOperationType;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\InactiveAccountException;
use App\Exceptions\InventoryException;
use App\Exceptions\SyncException;
use App\Exceptions\TenantContextException;
use App\Models\Branch;
use App\Models\BranchUser;
use App\Models\IdempotencyKey;
use App\Models\PosDevice;
use App\Models\Shop;
use App\Models\SyncOperation;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Tenancy\OperatingContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class SyncIngestionService
{
    public function __construct(
        private readonly SyncPayloadCanonicalizer $canonicalizer,
        private readonly SyncDeviceDrainService $drainService,
        private readonly AuditLogger $auditLogger,
        private readonly SyncExecutionHook $executionHook,
    ) {}

    /**
     * Persist-first ingestion of a single sequenced offline POS operation, followed by bounded inline drain (Q2, SYNC-001..004).
     *
     * @param  array<string, mixed>  $data
     * @return array{
     *     operation: SyncOperation,
     *     device: PosDevice,
     *     replayed: bool,
     *     http_status: int,
     *     drained_sequences: list<array{sequence_number: int, status: string, result_invoice_id: ?int, error_code: ?string}>,
     *     inline_drain_truncated: bool,
     *     remaining_queued_count: int
     * }
     */
    public function ingestSingle(
        OperatingContext $context,
        array $data,
        User $actor,
        ?bool $allowInlineDrain = null,
    ): array {
        $ingested = $this->persistSingleOperation($context, $data, $actor);

        /** @var SyncOperation $operation */
        $operation = $ingested['operation'];
        /** @var PosDevice $device */
        $device = $ingested['device'];
        $replayed = $ingested['replayed'];

        $drainedSequences = [];
        $truncated = false;
        $remainingQueued = 0;

        $inlineEnabled = $allowInlineDrain ?? (bool) config('sync.inline_drain_enabled', true);

        if (
            $inlineEnabled
            && ! $operation->status->isTerminal()
            && $operation->status !== SyncOperationStatus::AWAITING_RESOLUTION
            && (int) $operation->sequence_number === (int) $device->last_processed_sequence + 1
        ) {
            $drain = $this->drainService->drainDevice(
                shopId: (int) $device->shop_id,
                deviceId: (int) $device->id,
                maxOperations: (int) config('sync.inline_drain_max_operations', 25),
                maxDurationMs: (int) config('sync.inline_drain_max_duration_ms', 2500),
            );
            $drainedSequences = $drain['drained_sequences'];
            $truncated = $drain['inline_drain_truncated'];
            $remainingQueued = $drain['remaining_queued_count'];
        } else {
            $remainingQueued = SyncOperation::query()
                ->where('shop_id', $device->shop_id)
                ->where('device_id', $device->id)
                ->whereIn('status', [
                    SyncOperationStatus::WAITING->value,
                    SyncOperationStatus::RETRY_WAIT->value,
                    SyncOperationStatus::PROCESSING->value,
                ])
                ->count();
        }

        $freshOp = $operation->fresh(['device', 'branch', 'resultInvoice.receiptDelivery']);
        $freshDevice = $device->fresh();

        $httpStatus = match ($freshOp->status) {
            SyncOperationStatus::SUCCEEDED, SyncOperationStatus::REJECTED => 200,
            default => $replayed ? 200 : 202,
        };

        return [
            'operation' => $freshOp,
            'device' => $freshDevice,
            'replayed' => $replayed,
            'http_status' => $httpStatus,
            'drained_sequences' => $drainedSequences,
            'inline_drain_truncated' => $truncated,
            'remaining_queued_count' => $remainingQueued,
        ];
    }

    /**
     * Ingest a batch of sequenced offline operations for a single authorized POS device (Q3).
     *
     * Supports BOTH:
     * - Optional batch-level Idempotency-Key conflict detection via existing idempotency_keys (live outcome re-read on replay)
     * - Operation-level (shop_id, device_id, sequence_number) idempotency with independent per-item results (partial failure never rolls back sibling commits)
     *
     * @param  array<string, mixed>  $data
     * @return array{
     *     device: PosDevice,
     *     batch_replayed: bool,
     *     inline_drain_truncated: bool,
     *     remaining_queued_count: int,
     *     summary: array<string, int>,
     *     results: list<array<string, mixed>>
     * }
     */
    public function ingestBatch(
        OperatingContext $context,
        array $data,
        User $actor,
        ?string $batchIdempotencyKey = null,
        ?bool $allowInlineDrain = null,
    ): array {
        /** @var list<array<string, mixed>> $rawOps */
        $rawOps = array_values($data['operations']);

        // Pre-parse mandatory timestamps & validate basic shapes before acquiring DB locks (R-Q1).
        $parsedRawOps = [];
        foreach ($rawOps as $opInput) {
            $sequenceNumber = (int) $opInput['sequence_number'];
            $operationType = SyncOperationType::from((string) ($opInput['operation_type'] ?? SyncOperationType::SALE->value));
            $clientCreatedAtUtc = $this->canonicalizer->parseClientTimestamp($opInput['client_created_at'] ?? null);

            $parsedRawOps[] = [
                'sequence_number' => $sequenceNumber,
                'operation_type' => $operationType,
                'client_operation_id' => isset($opInput['client_operation_id']) && trim((string) $opInput['client_operation_id']) !== ''
                    ? trim((string) $opInput['client_operation_id'])
                    : null,
                'client_created_at' => $clientCreatedAtUtc,
                'raw_payload' => (array) ($opInput['payload'] ?? []),
            ];
        }

        $batchKey = $batchIdempotencyKey !== null && trim($batchIdempotencyKey) !== ''
            ? trim($batchIdempotencyKey)
            : null;

        // Atomic Reservation & Context Lock TX (F-P4-02 & F-P4-11):
        // Locks shops -> idempotency_keys -> users -> branches -> branch_user -> pos_devices,
        // derives intended_business_date & payload_hash under locked shops.timezone, and atomically
        // reserves an idempotency_keys ('processing') row BEFORE any sync_operations row can be persisted!
        $reservation = $this->reserveBatchContextAndKey(
            context: $context,
            data: $data,
            parsedRawOps: $parsedRawOps,
            actor: $actor,
            batchKey: $batchKey,
        );

        /** @var PosDevice $device */
        $device = $reservation['device'];
        /** @var list<array<string, mixed>> $preparedOps */
        $preparedOps = $reservation['prepared_ops'];
        $batchReplayed = $reservation['batch_replayed'];
        $batchHash = $reservation['batch_hash'];
        $batchLeaseToken = $reservation['lease_token'];
        /** @var array<int, array<string, mixed>> $existingNonPersistedOutcomes */
        $existingNonPersistedOutcomes = $reservation['existing_non_persisted_outcomes'];

        if ($batchKey !== null && ! $batchReplayed && $batchLeaseToken !== null) {
            $this->executionHook->afterBatchReservationBeforePersist(
                shopId: $context->shopId,
                deviceId: (int) $device->id,
                batchKey: $batchKey,
                leaseToken: $batchLeaseToken,
            );
        }

        $perSeqIngestState = [];
        $nonPersistedOutcomes = [];
        $abortedBySecurityError = null;

        if ($batchReplayed) {
            // Completed batch replay: pure read-only live re-read — ZERO sync_operations writes!
            $existingBySeq = SyncOperation::query()
                ->where('shop_id', $context->shopId)
                ->where('device_id', $device->id)
                ->whereIn('sequence_number', array_column($preparedOps, 'sequence_number'))
                ->get()
                ->keyBy('sequence_number');

            foreach ($preparedOps as $prep) {
                $seq = (int) $prep['sequence_number'];
                /** @var SyncOperation|null $storedOp */
                $storedOp = $existingBySeq->get($seq);

                if ($storedOp !== null) {
                    if (! hash_equals((string) $storedOp->payload_hash, (string) $prep['payload_hash'])) {
                        $perSeqIngestState[$seq] = [
                            'outcome' => 'conflict',
                            'replayed' => false,
                            'http_status' => 409,
                            'error_code' => 'SYNC_SEQUENCE_CONFLICT',
                            'error_message' => "Sequence number {$seq} for device '{$device->device_code}' was already submitted with a different payload.",
                        ];
                    } else {
                        $perSeqIngestState[$seq] = [
                            'outcome' => 'live',
                            'replayed' => true,
                            'operation_id' => (int) $storedOp->id,
                        ];
                    }

                    continue;
                }

                if (isset($existingNonPersistedOutcomes[$seq]) && is_array($existingNonPersistedOutcomes[$seq])) {
                    $perSeqIngestState[$seq] = $existingNonPersistedOutcomes[$seq];

                    continue;
                }

                $perSeqIngestState[$seq] = [
                    'outcome' => 'invalid',
                    'replayed' => false,
                    'http_status' => 422,
                    'error_code' => 'SYNC_SEQUENCE_INVALID',
                    'error_message' => "Sequence number {$seq} was not persisted in the original batch.",
                ];
            }
        } else {
            // Ingest each operation independently in ascending sequence order so partial per-item conflicts/invalids never roll back valid siblings.
            $sortedPrepared = $preparedOps;
            usort($sortedPrepared, static fn (array $a, array $b): int => $a['sequence_number'] <=> $b['sequence_number']);

            $persistedCount = 0;

            try {
                foreach ($sortedPrepared as $prep) {
                    $seq = (int) $prep['sequence_number'];

                    if ($abortedBySecurityError !== null) {
                        $errEntry = [
                            'outcome' => 'error',
                            'replayed' => false,
                            'http_status' => $abortedBySecurityError->statusCode,
                            'error_code' => $abortedBySecurityError->errorCode,
                            'error_message' => $abortedBySecurityError->getMessage(),
                        ];
                        $perSeqIngestState[$seq] = $errEntry;
                        $nonPersistedOutcomes[$seq] = $errEntry;

                        continue;
                    }

                    try {
                        $persisted = $this->persistPreparedOperation(
                            context: $context,
                            deviceIdentifier: ['device_id' => (int) $device->id],
                            prepared: $prep,
                            actor: $actor,
                        );
                        $persistedCount++;
                        $perSeqIngestState[$seq] = [
                            'outcome' => 'live',
                            'replayed' => $persisted['replayed'],
                            'operation_id' => (int) $persisted['operation']->id,
                        ];
                    } catch (SyncException $e) {
                        if ($e->errorCode === 'SYNC_SEQUENCE_CONFLICT') {
                            $conflictEntry = [
                                'outcome' => 'conflict',
                                'replayed' => false,
                                'http_status' => 409,
                                'error_code' => $e->errorCode,
                                'error_message' => $e->getMessage(),
                            ];
                            $perSeqIngestState[$seq] = $conflictEntry;
                            $nonPersistedOutcomes[$seq] = $conflictEntry;
                        } elseif (in_array($e->errorCode, ['SYNC_SEQUENCE_INVALID', 'SYNC_PAYLOAD_INVALID', 'SYNC_CLIENT_TIMESTAMP_IN_FUTURE'], true)) {
                            $invalidEntry = [
                                'outcome' => 'invalid',
                                'replayed' => false,
                                'http_status' => $e->statusCode,
                                'error_code' => $e->errorCode,
                                'error_message' => $e->getMessage(),
                            ];
                            $perSeqIngestState[$seq] = $invalidEntry;
                            $nonPersistedOutcomes[$seq] = $invalidEntry;
                        } else {
                            // F-P4-04: Device-level security/revocation failure (403/404) must NEVER be labeled 'conflict'!
                            if ($persistedCount === 0) {
                                if ($batchKey !== null && $batchLeaseToken !== null) {
                                    $this->releaseUncommittedBatchReservation($context->shopId, $batchKey, $batchLeaseToken);
                                }

                                throw $e;
                            }

                            $abortedBySecurityError = $e;
                            $errEntry = [
                                'outcome' => 'error',
                                'replayed' => false,
                                'http_status' => $e->statusCode,
                                'error_code' => $e->errorCode,
                                'error_message' => $e->getMessage(),
                            ];
                            $perSeqIngestState[$seq] = $errEntry;
                            $nonPersistedOutcomes[$seq] = $errEntry;
                        }
                    } catch (InactiveAccountException|TenantContextException|InventoryException $e) {
                        if ($persistedCount === 0) {
                            if ($batchKey !== null && $batchLeaseToken !== null) {
                                $this->releaseUncommittedBatchReservation($context->shopId, $batchKey, $batchLeaseToken);
                            }

                            throw $e;
                        }

                        $abortedBySecurityError = $e;
                        $errEntry = [
                            'outcome' => 'error',
                            'replayed' => false,
                            'http_status' => $e->statusCode,
                            'error_code' => $e->errorCode,
                            'error_message' => $e->getMessage(),
                        ];
                        $perSeqIngestState[$seq] = $errEntry;
                        $nonPersistedOutcomes[$seq] = $errEntry;
                    }
                }
            } catch (Throwable $e) {
                if ($persistedCount === 0 && $batchKey !== null && $batchLeaseToken !== null) {
                    $this->releaseUncommittedBatchReservation($context->shopId, $batchKey, $batchLeaseToken);
                }

                throw $e;
            }

            // Transition atomic reservation from 'processing' -> 'completed' (fenced by lease_owner).
            if ($batchKey !== null && $batchHash !== null && $batchLeaseToken !== null) {
                $this->finalizeBatchKey(
                    shopId: $context->shopId,
                    batchKey: $batchKey,
                    batchHash: $batchHash,
                    deviceId: (int) $device->id,
                    leaseToken: $batchLeaseToken,
                    nonPersistedOutcomes: $nonPersistedOutcomes,
                );
            }
        }

        // Build fresh LIVE per-operation results preserving caller's requested order (never stale waiting snapshots!).
        $operationIds = array_values(array_filter(array_map(
            static fn (array $st): ?int => $st['operation_id'] ?? null,
            $perSeqIngestState
        )));

        // Trigger bounded opportunistic inline drain once for the device after all batch ops are durably persisted!
        $inlineEnabled = $allowInlineDrain ?? (bool) config('sync.inline_drain_enabled', true);
        $truncated = false;
        $remainingQueued = 0;

        if ($inlineEnabled && $abortedBySecurityError === null && $operationIds !== []) {
            $drain = $this->drainService->drainDevice(
                shopId: (int) $device->shop_id,
                deviceId: (int) $device->id,
                maxOperations: (int) config('sync.inline_drain_max_operations', 25),
                maxDurationMs: (int) config('sync.inline_drain_max_duration_ms', 2500),
            );
            $truncated = $drain['inline_drain_truncated'];
            $remainingQueued = $drain['remaining_queued_count'];
        } else {
            $remainingQueued = SyncOperation::query()
                ->where('shop_id', $device->shop_id)
                ->where('device_id', $device->id)
                ->whereIn('status', [
                    SyncOperationStatus::WAITING->value,
                    SyncOperationStatus::RETRY_WAIT->value,
                    SyncOperationStatus::PROCESSING->value,
                ])
                ->count();
        }

        $liveOps = $operationIds !== []
            ? SyncOperation::query()
                ->with(['resultInvoice.receiptDelivery'])
                ->where('shop_id', $context->shopId)
                ->whereIn('id', $operationIds)
                ->get()
                ->keyBy('id')
            : collect();

        $summary = [
            'total' => count($preparedOps),
            'succeeded' => 0,
            'waiting' => 0,
            'rejected' => 0,
            'retry_wait' => 0,
            'awaiting_resolution' => 0,
            'processing' => 0,
            'conflict' => 0,
            'invalid' => 0,
            'error' => 0,
            'replayed' => 0,
        ];

        $results = [];
        foreach ($preparedOps as $prep) {
            $seq = (int) $prep['sequence_number'];
            $state = $perSeqIngestState[$seq];

            if ($state['outcome'] !== 'live') {
                $outcomeStatus = (string) $state['outcome'];
                if (isset($summary[$outcomeStatus])) {
                    $summary[$outcomeStatus]++;
                }
                $results[] = [
                    'sequence_number' => $seq,
                    'http_status' => $state['http_status'],
                    'status' => $outcomeStatus,
                    'replayed' => false,
                    'operation_id' => null,
                    'result_invoice_id' => null,
                    'result_payload' => null,
                    'error_code' => $state['error_code'],
                    'error_message' => $state['error_message'],
                ];

                continue;
            }

            /** @var SyncOperation $liveOp */
            $liveOp = $liveOps->get($state['operation_id']);
            $statusVal = $liveOp->status->value;
            if (isset($summary[$statusVal])) {
                $summary[$statusVal]++;
            }
            if ($state['replayed']) {
                $summary['replayed']++;
            }

            $itemHttpStatus = match ($liveOp->status) {
                SyncOperationStatus::SUCCEEDED, SyncOperationStatus::REJECTED => 200,
                default => $state['replayed'] ? 200 : 202,
            };

            $results[] = [
                'sequence_number' => $seq,
                'http_status' => $itemHttpStatus,
                'status' => $statusVal,
                'resolution_type' => $liveOp->resolution_type?->value,
                'replayed' => $state['replayed'],
                'operation_id' => (int) $liveOp->id,
                'result_invoice_id' => $liveOp->result_invoice_id,
                'result_payload' => $liveOp->decodedResultPayload(),
                'error_code' => $liveOp->error_code,
                'error_message' => $liveOp->error_message,
            ];
        }

        return [
            'device' => $device->fresh(),
            'batch_replayed' => $batchReplayed,
            'inline_drain_truncated' => $truncated,
            'remaining_queued_count' => $remainingQueued,
            'summary' => $summary,
            'results' => $results,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{operation: SyncOperation, device: PosDevice, replayed: bool}
     */
    private function persistSingleOperation(OperatingContext $context, array $data, User $actor): array
    {
        $operationType = SyncOperationType::from((string) ($data['operation_type'] ?? SyncOperationType::SALE->value));
        $clientCreatedAtUtc = $this->canonicalizer->parseClientTimestamp($data['client_created_at'] ?? null);
        $shopTimezone = (string) ($context->shop->timezone ?: 'UTC');
        $intendedBusinessDate = $this->canonicalizer->deriveIntendedBusinessDate($clientCreatedAtUtc, $shopTimezone);

        // Device branch_id is resolved inside transaction from locked PosDevice so payload hash binds server branch_id.
        $preparedBase = [
            'sequence_number' => (int) $data['sequence_number'],
            'operation_type' => $operationType,
            'client_operation_id' => isset($data['client_operation_id']) && trim((string) $data['client_operation_id']) !== ''
                ? trim((string) $data['client_operation_id'])
                : null,
            'client_created_at' => $clientCreatedAtUtc,
            'intended_business_date' => $intendedBusinessDate,
            'raw_payload' => (array) ($data['payload'] ?? []),
        ];

        return $this->persistPreparedOperation(
            context: $context,
            deviceIdentifier: [
                'device_id' => isset($data['device_id']) ? (int) $data['device_id'] : null,
                'device_code' => isset($data['device_code']) ? strtoupper(trim((string) $data['device_code'])) : null,
            ],
            prepared: $preparedBase,
            actor: $actor,
        );
    }

    /**
     * Canonical short ingest TX: shops -> users -> branches -> branch_user -> pos_devices -> sync_operations.
     *
     * @param  array{device_id?: ?int, device_code?: ?string}  $deviceIdentifier
     * @param  array<string, mixed>  $prepared
     * @return array{operation: SyncOperation, device: PosDevice, replayed: bool}
     */
    private function persistPreparedOperation(
        OperatingContext $context,
        array $deviceIdentifier,
        array $prepared,
        User $actor,
    ): array {
        $sequenceNumber = (int) $prepared['sequence_number'];
        if ($sequenceNumber < 1) {
            throw SyncException::sequenceInvalid('Sequence number must be a positive integer >= 1.');
        }

        try {
            return DB::transaction(function () use ($context, $deviceIdentifier, $prepared, $actor, $sequenceNumber): array {
                /** @var Shop $lockedShop */
                $lockedShop = Shop::query()->with('settings')->lockForUpdate()->findOrFail($context->shopId);

                if (! $lockedShop->isOperational()) {
                    throw TenantContextException::inactiveShop();
                }

                if ((bool) $lockedShop->has_branches !== $context->hasBranches) {
                    throw InventoryException::invalidBranchForOperation(
                        'Operating branch configuration changed. Please retry the request.'
                    );
                }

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

                $lockedBranch = null;
                if ($lockedShop->has_branches) {
                    if ($context->branchId === null) {
                        throw TenantContextException::branchSelectionRequired();
                    }

                    /** @var Branch|null $lockedBranch */
                    $lockedBranch = Branch::query()
                        ->where('shop_id', $lockedShop->id)
                        ->where('id', $context->branchId)
                        ->lockForUpdate()
                        ->first();

                    if ($lockedBranch === null || ! $lockedBranch->is_active) {
                        throw InventoryException::invalidBranchForOperation(
                            'Operating branch is inactive or does not belong to this shop.'
                        );
                    }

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
                } elseif ($context->branchId !== null) {
                    throw TenantContextException::branchNotAllowedForBranchlessShop();
                }

                $deviceQuery = PosDevice::query()->where('shop_id', $lockedShop->id);
                if (! empty($deviceIdentifier['device_id'])) {
                    $deviceQuery->where('id', (int) $deviceIdentifier['device_id']);
                } else {
                    $deviceQuery->where('device_code', (string) ($deviceIdentifier['device_code'] ?? ''));
                }

                /** @var PosDevice|null $lockedDevice */
                $lockedDevice = $deviceQuery->lockForUpdate()->first();

                if ($lockedDevice === null) {
                    throw SyncException::deviceNotFound();
                }

                // Branch binding check without cross-branch existence oracle for branch-restricted actors (F-P4-05).
                $this->assertDeviceBranchMatchWithoutOracle($lockedShop, $lockedActor, $lockedBranch, $lockedDevice);

                // Q6: Revoked device cannot accept new sync operations!
                if ($lockedDevice->isRevoked()) {
                    throw SyncException::deviceRevoked($lockedDevice->device_code);
                }

                // Compute canonical payload + hash bound strictly to locked shop timezone & locked device branch_id (F-P4-11).
                $lockedTimezone = (string) ($lockedShop->timezone ?: 'UTC');
                $precomputedTimezone = isset($prepared['shop_timezone']) ? (string) $prepared['shop_timezone'] : null;

                if (
                    isset($prepared['canonical_payload'], $prepared['payload_hash'])
                    && ($precomputedTimezone === null || $precomputedTimezone === $lockedTimezone)
                ) {
                    $canonicalPayload = $prepared['canonical_payload'];
                    $payloadHash = (string) $prepared['payload_hash'];
                } else {
                    $intendedDate = $this->canonicalizer->deriveIntendedBusinessDate(
                        $prepared['client_created_at'],
                        $lockedTimezone
                    );
                    $prepared['intended_business_date'] = $intendedDate;

                    $canon = $this->canonicalizer->canonicalizeOperation(
                        operationType: $prepared['operation_type'],
                        serverBranchId: $lockedDevice->branch_id,
                        rawPayload: (array) ($prepared['raw_payload'] ?? []),
                        clientCreatedAtUtc: $prepared['client_created_at'],
                        intendedBusinessDate: $intendedDate,
                    );
                    $canonicalPayload = $canon['canonical_payload'];
                    $payloadHash = $canon['payload_hash'];
                }

                /** @var SyncOperation|null $existing */
                $existing = SyncOperation::query()
                    ->where('shop_id', $lockedShop->id)
                    ->where('device_id', $lockedDevice->id)
                    ->where('sequence_number', $sequenceNumber)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    if (! hash_equals((string) $existing->payload_hash, $payloadHash)) {
                        throw SyncException::sequenceConflict($lockedDevice->device_code, $sequenceNumber);
                    }

                    return [
                        'operation' => $existing,
                        'device' => $lockedDevice,
                        'replayed' => true,
                    ];
                }

                if ($sequenceNumber <= (int) $lockedDevice->last_processed_sequence) {
                    throw SyncException::sequenceInvalid(
                        "Sequence number {$sequenceNumber} has already been passed (device cursor is {$lockedDevice->last_processed_sequence})."
                    );
                }

                $operation = SyncOperation::query()->create([
                    'shop_id' => $lockedShop->id,
                    'branch_id' => $lockedDevice->branch_id,
                    'device_id' => $lockedDevice->id,
                    'sequence_number' => $sequenceNumber,
                    'operation_type' => $prepared['operation_type'],
                    'client_operation_id' => $prepared['client_operation_id'],
                    'payload_hash' => $payloadHash,
                    'payload_json' => json_encode($canonicalPayload, JSON_THROW_ON_ERROR),
                    'status' => SyncOperationStatus::WAITING,
                    'attempt_count' => 0,
                    'submitted_by_user_id' => $lockedActor->id,
                    'client_created_at' => $prepared['client_created_at'],
                    'intended_business_date' => $prepared['intended_business_date'],
                    'received_at' => now(),
                ]);

                $this->auditLogger->log(
                    action: 'sync.operation.ingested',
                    auditable: $operation,
                    shopId: $lockedShop->id,
                    branchId: $lockedDevice->branch_id,
                    actor: $lockedActor,
                    newValues: [
                        'device_code' => $lockedDevice->device_code,
                        'sequence_number' => $sequenceNumber,
                        'operation_type' => $prepared['operation_type']->value,
                        'client_created_at' => $prepared['client_created_at']->toIso8601String(),
                        'intended_business_date' => $prepared['intended_business_date'],
                        'payload_hash' => $payloadHash,
                    ],
                );

                return [
                    'operation' => $operation,
                    'device' => $lockedDevice,
                    'replayed' => false,
                ];
            }, 5);
        } catch (UniqueConstraintViolationException $e) {
            // Defense-in-depth fallback under simultaneous identical/conflicting sequence race.
            $deviceQuery = PosDevice::query()->where('shop_id', $context->shopId);
            if (! empty($deviceIdentifier['device_id'])) {
                $deviceQuery->where('id', (int) $deviceIdentifier['device_id']);
            } else {
                $deviceQuery->where('device_code', (string) ($deviceIdentifier['device_code'] ?? ''));
            }
            $device = $deviceQuery->first();

            if ($device !== null) {
                $committed = SyncOperation::query()
                    ->where('shop_id', $context->shopId)
                    ->where('device_id', $device->id)
                    ->where('sequence_number', $sequenceNumber)
                    ->first();

                if ($committed !== null) {
                    $hash = $prepared['payload_hash'] ?? $this->canonicalizer->canonicalizeOperation(
                        operationType: $prepared['operation_type'],
                        serverBranchId: $device->branch_id,
                        rawPayload: (array) ($prepared['raw_payload'] ?? []),
                        clientCreatedAtUtc: $prepared['client_created_at'],
                        intendedBusinessDate: (string) $prepared['intended_business_date'],
                    )['payload_hash'];

                    if (! hash_equals((string) $committed->payload_hash, $hash)) {
                        throw SyncException::sequenceConflict($device->device_code, $sequenceNumber);
                    }

                    return [
                        'operation' => $committed,
                        'device' => $device,
                        'replayed' => true,
                    ];
                }
            }

            throw $e;
        }
    }

    /**
     * Atomically lock tenant context, derive canonical batch hashes under locked shops.timezone (F-P4-11),
     * enforce anti-oracle device authorization (F-P4-05), and reserve batch Idempotency-Key ('processing')
     * BEFORE any sync_operations row can be persisted (F-P4-02).
     *
     * Canonical lock order: shops -> idempotency_keys -> users -> branches -> branch_user -> pos_devices.
     *
     * @param  array<string, mixed>  $data
     * @param  list<array<string, mixed>>  $parsedRawOps
     * @return array{
     *     device: PosDevice,
     *     prepared_ops: list<array<string, mixed>>,
     *     batch_replayed: bool,
     *     batch_hash: ?string,
     *     lease_token: ?string,
     *     existing_non_persisted_outcomes: array<int, array<string, mixed>>
     * }
     */
    private function reserveBatchContextAndKey(
        OperatingContext $context,
        array $data,
        array $parsedRawOps,
        User $actor,
        ?string $batchKey,
    ): array {
        $leaseSeconds = max(1, (int) config('sync.batch_idempotency_lease_seconds', 30));

        return DB::transaction(function () use ($context, $data, $parsedRawOps, $actor, $batchKey, $leaseSeconds): array {
            // Lock #1: shops (FOR UPDATE).
            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->with('settings')->lockForUpdate()->findOrFail($context->shopId);

            if (! $lockedShop->isOperational()) {
                throw TenantContextException::inactiveShop();
            }

            if ((bool) $lockedShop->has_branches !== $context->hasBranches) {
                throw InventoryException::invalidBranchForOperation(
                    'Operating branch configuration changed. Please retry the request.'
                );
            }

            // Pre-validate actor, branch, and device under shops FOR UPDATE (non-locking reads)
            // so unauthorized callers never trigger an idempotency_keys oracle before locks #2-#6.
            /** @var User|null $actorPreview */
            $actorPreview = User::query()
                ->where('shop_id', $lockedShop->id)
                ->where('id', $actor->id)
                ->first();

            if ($actorPreview === null || ! $actorPreview->isTenantUser()) {
                throw TenantContextException::missingTenantEmployee();
            }

            if (! $actorPreview->is_active) {
                throw new InactiveAccountException('Your user account is inactive.');
            }

            $branchPreview = null;
            if ($lockedShop->has_branches) {
                if ($context->branchId === null) {
                    throw TenantContextException::branchSelectionRequired();
                }

                /** @var Branch|null $branchPreview */
                $branchPreview = Branch::query()
                    ->where('shop_id', $lockedShop->id)
                    ->where('id', $context->branchId)
                    ->first();

                if ($branchPreview === null || ! $branchPreview->is_active) {
                    throw InventoryException::invalidBranchForOperation(
                        'Operating branch is inactive or does not belong to this shop.'
                    );
                }

                if (! $actorPreview->hasAllBranchesAccess()) {
                    $hasPreviewAccess = BranchUser::query()
                        ->where('shop_id', $lockedShop->id)
                        ->where('branch_id', $branchPreview->id)
                        ->where('user_id', $actorPreview->id)
                        ->where('is_active', true)
                        ->exists();

                    if (! $hasPreviewAccess) {
                        throw TenantContextException::unauthorizedBranch();
                    }
                }
            } elseif ($context->branchId !== null) {
                throw TenantContextException::branchNotAllowedForBranchlessShop();
            }

            $devicePreviewQuery = PosDevice::query()->where('shop_id', $lockedShop->id);
            if (! empty($data['device_id'])) {
                $devicePreviewQuery->where('id', (int) $data['device_id']);
            } else {
                $devicePreviewQuery->where('device_code', strtoupper(trim((string) ($data['device_code'] ?? ''))));
            }

            /** @var PosDevice|null $devicePreview */
            $devicePreview = $devicePreviewQuery->first();
            if ($devicePreview === null) {
                throw SyncException::deviceNotFound();
            }

            $this->assertDeviceBranchMatchWithoutOracle($lockedShop, $actorPreview, $branchPreview, $devicePreview);

            if ($devicePreview->isRevoked()) {
                throw SyncException::deviceRevoked($devicePreview->device_code);
            }

            // Canonicalize all operations using authoritative LOCKED shop timezone & locked device branch_id (F-P4-11).
            $lockedTimezone = (string) ($lockedShop->timezone ?: 'UTC');
            $preparedOps = [];
            $digests = [];

            foreach ($parsedRawOps as $parsed) {
                $intendedBusinessDate = $this->canonicalizer->deriveIntendedBusinessDate(
                    $parsed['client_created_at'],
                    $lockedTimezone
                );

                $canon = $this->canonicalizer->canonicalizeOperation(
                    operationType: $parsed['operation_type'],
                    serverBranchId: $devicePreview->branch_id,
                    rawPayload: $parsed['raw_payload'],
                    clientCreatedAtUtc: $parsed['client_created_at'],
                    intendedBusinessDate: $intendedBusinessDate,
                );

                $preparedOps[] = [
                    'sequence_number' => $parsed['sequence_number'],
                    'operation_type' => $parsed['operation_type'],
                    'client_operation_id' => $parsed['client_operation_id'],
                    'client_created_at' => $parsed['client_created_at'],
                    'intended_business_date' => $intendedBusinessDate,
                    'shop_timezone' => $lockedTimezone,
                    'raw_payload' => $parsed['raw_payload'],
                    'canonical_payload' => $canon['canonical_payload'],
                    'payload_hash' => $canon['payload_hash'],
                ];

                $digests[] = [
                    'sequence_number' => $parsed['sequence_number'],
                    'payload_hash' => $canon['payload_hash'],
                ];
            }

            $batchReplayed = false;
            $batchHash = null;
            $leaseToken = null;
            $existingNonPersistedOutcomes = [];

            // Lock #2: idempotency_keys (FOR UPDATE + atomic 'processing' reservation BEFORE any sync_operations write!).
            if ($batchKey !== null) {
                $batchHash = $this->canonicalizer->hashBatch((int) $devicePreview->id, $digests);

                /** @var IdempotencyKey|null $existing */
                $existing = IdempotencyKey::query()
                    ->where('shop_id', $lockedShop->id)
                    ->where('operation_type', 'sync.batch.submit')
                    ->where('idempotency_key', $batchKey)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    if (! hash_equals((string) $existing->request_hash, $batchHash)) {
                        throw new IdempotencyConflictException;
                    }

                    $meta = $existing->decodedResponseBody();

                    if ($existing->status === 'completed') {
                        $batchReplayed = true;
                        if (isset($meta['non_persisted_outcomes']) && is_array($meta['non_persisted_outcomes'])) {
                            foreach ($meta['non_persisted_outcomes'] as $seqKey => $val) {
                                if (is_array($val)) {
                                    $existingNonPersistedOutcomes[(int) $seqKey] = $val;
                                }
                            }
                        }
                    } else {
                        // Status is 'processing': check whether the reservation lease is active or expired (crash recovery).
                        $leaseUntilRaw = isset($meta['lease_until']) && is_string($meta['lease_until'])
                            ? $meta['lease_until']
                            : null;
                        $leaseUntil = null;
                        if ($leaseUntilRaw !== null) {
                            try {
                                $leaseUntil = CarbonImmutable::parse($leaseUntilRaw);
                            } catch (Throwable) {
                                $leaseUntil = null;
                            }
                        }

                        if ($leaseUntil !== null && $leaseUntil->isFuture()) {
                            throw SyncException::batchIdempotencyInProgress();
                        }

                        // Expired 'processing' reservation from a crashed process -> atomically reclaim with fresh lease token!
                        $leaseToken = (string) Str::uuid();
                        $existing->update([
                            'status' => 'processing',
                            'resource_type' => PosDevice::class,
                            'resource_id' => $devicePreview->id,
                            'response_status' => 0,
                            'response_body' => json_encode([
                                'lease_owner' => $leaseToken,
                                'lease_until' => now()->addSeconds($leaseSeconds)->toIso8601String(),
                                'device_id' => (int) $devicePreview->id,
                                'sequences' => array_column($preparedOps, 'sequence_number'),
                                'recovery_count' => (int) ($meta['recovery_count'] ?? 0) + 1,
                            ], JSON_THROW_ON_ERROR),
                        ]);
                    }
                } else {
                    $leaseToken = (string) Str::uuid();

                    IdempotencyKey::query()->create([
                        'shop_id' => $lockedShop->id,
                        'operation_type' => 'sync.batch.submit',
                        'idempotency_key' => $batchKey,
                        'request_hash' => $batchHash,
                        'status' => 'processing',
                        'resource_type' => PosDevice::class,
                        'resource_id' => $devicePreview->id,
                        'response_status' => 0,
                        'response_body' => json_encode([
                            'lease_owner' => $leaseToken,
                            'lease_until' => now()->addSeconds($leaseSeconds)->toIso8601String(),
                            'device_id' => (int) $devicePreview->id,
                            'sequences' => array_column($preparedOps, 'sequence_number'),
                            'recovery_count' => 0,
                        ], JSON_THROW_ON_ERROR),
                    ]);
                }
            }

            // Lock #3: users (FOR UPDATE).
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

            // Lock #4 & #5: branches -> branch_user (FOR UPDATE).
            $lockedBranch = null;
            if ($lockedShop->has_branches) {
                /** @var Branch|null $lockedBranch */
                $lockedBranch = Branch::query()
                    ->where('shop_id', $lockedShop->id)
                    ->where('id', $context->branchId)
                    ->lockForUpdate()
                    ->first();

                if ($lockedBranch === null || ! $lockedBranch->is_active) {
                    throw InventoryException::invalidBranchForOperation(
                        'Operating branch is inactive or does not belong to this shop.'
                    );
                }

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
            }

            // Lock #6: pos_devices (FOR UPDATE).
            /** @var PosDevice|null $lockedDevice */
            $lockedDevice = PosDevice::query()
                ->where('shop_id', $lockedShop->id)
                ->where('id', $devicePreview->id)
                ->lockForUpdate()
                ->first();

            if ($lockedDevice === null) {
                throw SyncException::deviceNotFound();
            }

            $this->assertDeviceBranchMatchWithoutOracle($lockedShop, $lockedActor, $lockedBranch, $lockedDevice);

            if ($lockedDevice->isRevoked()) {
                throw SyncException::deviceRevoked($lockedDevice->device_code);
            }

            return [
                'device' => $lockedDevice,
                'prepared_ops' => $preparedOps,
                'batch_replayed' => $batchReplayed,
                'batch_hash' => $batchHash,
                'lease_token' => $leaseToken,
                'existing_non_persisted_outcomes' => $existingNonPersistedOutcomes,
            ];
        }, 5);
    }

    /**
     * Finalize a reserved batch Idempotency-Key ('processing' -> 'completed') fenced strictly by lease_owner.
     *
     * @param  array<int, array<string, mixed>>  $nonPersistedOutcomes
     */
    private function finalizeBatchKey(
        int $shopId,
        string $batchKey,
        string $batchHash,
        int $deviceId,
        string $leaseToken,
        array $nonPersistedOutcomes,
    ): void {
        DB::transaction(function () use ($shopId, $batchKey, $batchHash, $deviceId, $leaseToken, $nonPersistedOutcomes): void {
            Shop::query()->lockForUpdate()->findOrFail($shopId);

            /** @var IdempotencyKey|null $existing */
            $existing = IdempotencyKey::query()
                ->where('shop_id', $shopId)
                ->where('operation_type', 'sync.batch.submit')
                ->where('idempotency_key', $batchKey)
                ->lockForUpdate()
                ->first();

            if ($existing === null) {
                return;
            }

            if (! hash_equals((string) $existing->request_hash, $batchHash)) {
                throw new IdempotencyConflictException;
            }

            if ($existing->status === 'completed') {
                return;
            }

            $meta = $existing->decodedResponseBody();
            if (($meta['lease_owner'] ?? null) !== $leaseToken) {
                // Fenced out: another recovery process reclaimed this reservation.
                return;
            }

            $existing->update([
                'status' => 'completed',
                'resource_type' => PosDevice::class,
                'resource_id' => $deviceId,
                'response_status' => 200,
                'response_body' => json_encode([
                    'device_id' => $deviceId,
                    'non_persisted_outcomes' => $nonPersistedOutcomes,
                    'completed_at' => now()->toIso8601String(),
                ], JSON_THROW_ON_ERROR),
            ]);
        }, 5);
    }

    /**
     * Clean up an uncommitted 'processing' reservation ONLY if ZERO operations were persisted and lease_owner matches.
     */
    private function releaseUncommittedBatchReservation(int $shopId, string $batchKey, string $leaseToken): void
    {
        DB::transaction(function () use ($shopId, $batchKey, $leaseToken): void {
            Shop::query()->lockForUpdate()->findOrFail($shopId);

            /** @var IdempotencyKey|null $existing */
            $existing = IdempotencyKey::query()
                ->where('shop_id', $shopId)
                ->where('operation_type', 'sync.batch.submit')
                ->where('idempotency_key', $batchKey)
                ->lockForUpdate()
                ->first();

            if ($existing === null || $existing->status !== 'processing') {
                return;
            }

            $meta = $existing->decodedResponseBody();
            if (($meta['lease_owner'] ?? null) === $leaseToken) {
                $existing->delete();
            }
        }, 5);
    }

    /**
     * Verify device branch alignment without exposing cross-branch device existence to branch-restricted actors (F-P4-05).
     */
    private function assertDeviceBranchMatchWithoutOracle(
        Shop $lockedShop,
        User $lockedActor,
        ?Branch $lockedBranch,
        PosDevice $device,
    ): void {
        if ($device->branch_id === $lockedBranch?->id) {
            return;
        }

        if ($lockedShop->has_branches && ! $lockedActor->hasAllBranchesAccess()) {
            $hasAccessToDeviceBranch = $device->branch_id !== null
                && BranchUser::query()
                    ->where('shop_id', $lockedShop->id)
                    ->where('branch_id', (int) $device->branch_id)
                    ->where('user_id', $lockedActor->id)
                    ->where('is_active', true)
                    ->exists();

            if (! $hasAccessToDeviceBranch) {
                throw SyncException::deviceNotFound();
            }
        }

        throw SyncException::deviceBranchMismatch();
    }
}
