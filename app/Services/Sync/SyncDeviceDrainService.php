<?php

namespace App\Services\Sync;

use App\Contracts\Sync\SyncExecutionHook;
use App\Enums\SyncOperationStatus;
use App\Models\PosDevice;
use App\Models\Shop;
use App\Models\SyncOperation;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SyncDeviceDrainService
{
    public function __construct(
        private readonly SyncOperationExecutor $executor,
        private readonly SyncExecutionHook $executionHook,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Drain sequential runnable operations for a single POS device using portable InnoDB leases (no SKIP LOCKED).
     *
     * Shared by BOTH bounded synchronous inline drain (HTTP requests) AND background `sync:work` workers (Q2).
     *
     * @return array{
     *     claimed_lease: bool,
     *     skipped_reason: ?string,
     *     drained_sequences: list<array{sequence_number: int, status: string, result_invoice_id: ?int, error_code: ?string}>,
     *     inline_drain_truncated: bool,
     *     remaining_queued_count: int,
     *     last_processed_sequence: int
     * }
     */
    public function drainDevice(
        int $shopId,
        int $deviceId,
        ?int $maxOperations = null,
        ?int $maxDurationMs = null,
        ?int $leaseSeconds = null,
    ): array {
        $effectiveMaxOps = max(1, $maxOperations ?? (int) config('sync.inline_drain_max_operations', 25));
        $effectiveMaxMs = $maxDurationMs;
        $effectiveLeaseSeconds = max(1, $leaseSeconds ?? (int) config('sync.device_lease_seconds', 30));
        $leaseToken = (string) Str::uuid();

        $claimOutcome = $this->claimDeviceLease($shopId, $deviceId, $leaseToken, $effectiveLeaseSeconds);
        if (! $claimOutcome['claimed']) {
            $deviceState = PosDevice::query()->where('shop_id', $shopId)->where('id', $deviceId)->first();

            return [
                'claimed_lease' => false,
                'skipped_reason' => $claimOutcome['reason'],
                'drained_sequences' => [],
                'inline_drain_truncated' => false,
                'remaining_queued_count' => $this->countRemainingQueued($shopId, $deviceId),
                'last_processed_sequence' => (int) ($deviceState?->last_processed_sequence ?? 0),
            ];
        }

        $drained = [];
        $truncated = false;
        $startedAtMicro = microtime(true);

        try {
            $processed = 0;

            while (true) {
                if ($processed >= $effectiveMaxOps) {
                    $truncated = $this->hasRunnableNextSequence($shopId, $deviceId);
                    break;
                }

                if ($effectiveMaxMs !== null && $processed > 0) {
                    $elapsedMs = (microtime(true) - $startedAtMicro) * 1000.0;
                    if ($elapsedMs >= (float) $effectiveMaxMs) {
                        $truncated = $this->hasRunnableNextSequence($shopId, $deviceId);
                        break;
                    }
                }

                // Refresh device lease before claiming next sequence.
                if (! $this->renewDeviceLease($shopId, $deviceId, $leaseToken, $effectiveLeaseSeconds)) {
                    break;
                }

                // Claim TX #1: transition next sequence to 'processing' with operation-level lease token (Section 7.3 Phase A).
                $claimed = $this->claimNextOperationForProcessing($shopId, $deviceId, $leaseToken);
                if ($claimed === null) {
                    break;
                }

                /** @var SyncOperation $claimedOp */
                $claimedOp = $claimed['operation'];
                /** @var PosDevice $claimedDevice */
                $claimedDevice = $claimed['device'];

                // Hook AFTER Claim TX #1 commits status='processing' and BEFORE TX #2 runs (crash-recovery test seam).
                $this->executionHook->afterClaimBeforeExecution($claimedOp, $claimedDevice, $leaseToken);

                // Execution TX #2 (or fenced non-success TX #2b/c/d).
                $result = $this->executor->executeClaimedOperation(
                    shopId: $shopId,
                    deviceId: $deviceId,
                    operationId: (int) $claimedOp->id,
                    leaseToken: $leaseToken,
                );

                if ($result['outcome'] === 'fenced_out') {
                    break;
                }

                $processed++;
                $drained[] = [
                    'sequence_number' => $result['sequence_number'],
                    'status' => $result['status'],
                    'result_invoice_id' => $result['result_invoice_id'],
                    'error_code' => $result['error_code'],
                ];

                if (! $result['advances_cursor']) {
                    // Operation entered retry_wait or awaiting_resolution -> stop draining this device; Device B stays unblocked!
                    break;
                }
            }
        } finally {
            $this->releaseDeviceLease($shopId, $deviceId, $leaseToken);
        }

        $finalDevice = PosDevice::query()->where('shop_id', $shopId)->where('id', $deviceId)->first();

        return [
            'claimed_lease' => true,
            'skipped_reason' => null,
            'drained_sequences' => $drained,
            'inline_drain_truncated' => $truncated,
            'remaining_queued_count' => $this->countRemainingQueued($shopId, $deviceId),
            'last_processed_sequence' => (int) ($finalDevice?->last_processed_sequence ?? 0),
        ];
    }

    /**
     * Discover all active devices with runnable next sequences (including crashed 'processing' rows with expired leases)
     * and drain them across workers without SKIP LOCKED.
     *
     * @return array{devices_scanned: int, devices_claimed: int, operations_processed: int, succeeded: int, rejected: int, retry_wait: int, awaiting_resolution: int}
     */
    public function drainPendingDevices(
        ?int $shopId = null,
        ?int $deviceId = null,
        int $maxOperationsTotal = 100,
        ?int $leaseSeconds = null,
    ): array {
        $now = now();

        $query = DB::table('pos_devices as d')
            ->join('sync_operations as o', function ($join): void {
                $join->on('o.shop_id', '=', 'd.shop_id')
                    ->on('o.device_id', '=', 'd.id')
                    ->whereRaw('o.sequence_number = d.last_processed_sequence + 1');
            })
            ->where('d.is_active', true)
            ->whereNull('d.deleted_at')
            ->whereNull('d.revoked_at')
            ->where(function ($lock) use ($now): void {
                $lock->whereNull('d.processing_lock_until')
                    ->orWhere('d.processing_lock_until', '<=', $now);
            })
            ->whereNull('o.result_invoice_id')
            ->where(function ($opStatus) use ($now): void {
                $opStatus->where('o.status', SyncOperationStatus::WAITING->value)
                    ->orWhere('o.status', SyncOperationStatus::PROCESSING->value)
                    ->orWhere(function ($retry) use ($now): void {
                        $retry->where('o.status', SyncOperationStatus::RETRY_WAIT->value)
                            ->where(function ($due) use ($now): void {
                                $due->whereNull('o.next_retry_at')
                                    ->orWhere('o.next_retry_at', '<=', $now);
                            });
                    });
            })
            ->select(['d.shop_id', 'd.id as device_id'])
            ->distinct()
            ->orderBy('d.id');

        if ($shopId !== null) {
            $query->where('d.shop_id', $shopId);
        }

        if ($deviceId !== null) {
            $query->where('d.id', $deviceId);
        }

        $candidates = $query->get();

        $stats = [
            'devices_scanned' => $candidates->count(),
            'devices_claimed' => 0,
            'operations_processed' => 0,
            'succeeded' => 0,
            'rejected' => 0,
            'retry_wait' => 0,
            'awaiting_resolution' => 0,
        ];

        foreach ($candidates as $candidate) {
            $remainingBudget = $maxOperationsTotal - $stats['operations_processed'];
            if ($remainingBudget <= 0) {
                break;
            }

            $drain = $this->drainDevice(
                shopId: (int) $candidate->shop_id,
                deviceId: (int) $candidate->device_id,
                maxOperations: $remainingBudget,
                maxDurationMs: null,
                leaseSeconds: $leaseSeconds,
            );

            if ($drain['claimed_lease']) {
                $stats['devices_claimed']++;
            }

            foreach ($drain['drained_sequences'] as $seqResult) {
                $stats['operations_processed']++;
                $st = $seqResult['status'];
                if (isset($stats[$st])) {
                    $stats[$st]++;
                }
            }
        }

        return $stats;
    }

    /**
     * Single-table lease claim on pos_devices (zero FK column updates -> zero parent S-locks -> deadlock-free).
     *
     * @return array{claimed: bool, reason: ?string}
     */
    private function claimDeviceLease(int $shopId, int $deviceId, string $leaseToken, int $leaseSeconds): array
    {
        return DB::transaction(function () use ($shopId, $deviceId, $leaseToken, $leaseSeconds): array {
            /** @var PosDevice|null $device */
            $device = PosDevice::query()
                ->where('shop_id', $shopId)
                ->where('id', $deviceId)
                ->lockForUpdate()
                ->first();

            if ($device === null || $device->isRevoked()) {
                return ['claimed' => false, 'reason' => 'device_inactive'];
            }

            $now = now();
            if ($device->processing_lock_until !== null && $device->processing_lock_until->gt($now)) {
                return ['claimed' => false, 'reason' => 'device_lease_busy'];
            }

            $device->update([
                'processing_lock_owner' => $leaseToken,
                'processing_lock_until' => $now->copy()->addSeconds($leaseSeconds),
            ]);

            return ['claimed' => true, 'reason' => null];
        }, 5);
    }

    private function renewDeviceLease(int $shopId, int $deviceId, string $leaseToken, int $leaseSeconds): bool
    {
        return DB::transaction(function () use ($shopId, $deviceId, $leaseToken, $leaseSeconds): bool {
            /** @var PosDevice|null $device */
            $device = PosDevice::query()
                ->where('shop_id', $shopId)
                ->where('id', $deviceId)
                ->lockForUpdate()
                ->first();

            if ($device === null || $device->isRevoked() || $device->processing_lock_owner !== $leaseToken) {
                return false;
            }

            $device->update([
                'processing_lock_until' => now()->addSeconds($leaseSeconds),
            ]);

            return true;
        }, 5);
    }

    private function releaseDeviceLease(int $shopId, int $deviceId, string $leaseToken): void
    {
        DB::transaction(function () use ($shopId, $deviceId, $leaseToken): void {
            PosDevice::query()
                ->where('shop_id', $shopId)
                ->where('id', $deviceId)
                ->where('processing_lock_owner', $leaseToken)
                ->update([
                    'processing_lock_owner' => null,
                    'processing_lock_until' => null,
                ]);
        }, 5);
    }

    /**
     * Claim TX #1 (Section 7.3 Phase A): marks next eligible sequence 'processing' with operation-level fencing token.
     *
     * Guarantees an already-committed operation (status in succeeded/rejected or result_invoice_id IS NOT NULL)
     * can NEVER be reset or re-executed.
     *
     * @return array{operation: SyncOperation, device: PosDevice}|null
     */
    private function claimNextOperationForProcessing(int $shopId, int $deviceId, string $leaseToken): ?array
    {
        return DB::transaction(function () use ($shopId, $deviceId, $leaseToken): ?array {
            // Canonical lock order: shops -> pos_devices -> sync_operations.
            Shop::query()->lockForUpdate()->findOrFail($shopId);

            /** @var PosDevice|null $lockedDevice */
            $lockedDevice = PosDevice::query()
                ->where('shop_id', $shopId)
                ->where('id', $deviceId)
                ->lockForUpdate()
                ->first();

            if (
                $lockedDevice === null
                || $lockedDevice->isRevoked()
                || $lockedDevice->processing_lock_owner !== $leaseToken
            ) {
                return null;
            }

            $nextSeq = (int) $lockedDevice->last_processed_sequence + 1;

            /** @var SyncOperation|null $lockedOp */
            $lockedOp = SyncOperation::query()
                ->where('shop_id', $shopId)
                ->where('device_id', $deviceId)
                ->where('sequence_number', $nextSeq)
                ->lockForUpdate()
                ->first();

            if ($lockedOp === null) {
                return null;
            }

            // Hard commit-safety guard: NEVER reclaim or re-execute a committed or manually held operation!
            if (
                $lockedOp->result_invoice_id !== null
                || $lockedOp->status->isTerminal()
                || $lockedOp->status === SyncOperationStatus::AWAITING_RESOLUTION
            ) {
                return null;
            }

            $now = now();
            if (
                $lockedOp->status === SyncOperationStatus::RETRY_WAIT
                && $lockedOp->next_retry_at !== null
                && $lockedOp->next_retry_at->gt($now)
            ) {
                return null;
            }

            $wasStaleProcessing = $lockedOp->status === SyncOperationStatus::PROCESSING;
            $previousToken = $lockedOp->processing_lease_token;

            $lockedOp->update([
                'status' => SyncOperationStatus::PROCESSING,
                'processing_lease_token' => $leaseToken,
                'processing_started_at' => $now,
                'attempt_count' => (int) $lockedOp->attempt_count + 1,
            ]);

            if ($wasStaleProcessing) {
                $this->auditLogger->log(
                    action: 'sync.operation.lease_recovered',
                    auditable: $lockedOp,
                    shopId: $shopId,
                    branchId: $lockedDevice->branch_id,
                    newValues: [
                        'device_code' => $lockedDevice->device_code,
                        'sequence_number' => $nextSeq,
                        'previous_lease_token' => $previousToken,
                        'new_lease_token' => $leaseToken,
                        'attempt_count' => (int) $lockedOp->attempt_count,
                    ],
                );
            }

            return [
                'operation' => $lockedOp->fresh(),
                'device' => $lockedDevice->fresh(),
            ];
        }, 5);
    }

    private function hasRunnableNextSequence(int $shopId, int $deviceId): bool
    {
        $device = PosDevice::query()->where('shop_id', $shopId)->where('id', $deviceId)->first();
        if ($device === null || $device->isRevoked()) {
            return false;
        }

        $nextSeq = (int) $device->last_processed_sequence + 1;
        $now = now();

        return SyncOperation::query()
            ->where('shop_id', $shopId)
            ->where('device_id', $deviceId)
            ->where('sequence_number', $nextSeq)
            ->whereNull('result_invoice_id')
            ->where(function ($q) use ($now): void {
                $q->where('status', SyncOperationStatus::WAITING->value)
                    ->orWhere(function ($retry) use ($now): void {
                        $retry->where('status', SyncOperationStatus::RETRY_WAIT->value)
                            ->where(function ($due) use ($now): void {
                                $due->whereNull('next_retry_at')
                                    ->orWhere('next_retry_at', '<=', $now);
                            });
                    });
            })
            ->exists();
    }

    private function countRemainingQueued(int $shopId, int $deviceId): int
    {
        return SyncOperation::query()
            ->where('shop_id', $shopId)
            ->where('device_id', $deviceId)
            ->whereIn('status', [
                SyncOperationStatus::WAITING->value,
                SyncOperationStatus::RETRY_WAIT->value,
                SyncOperationStatus::PROCESSING->value,
            ])
            ->count();
    }
}
