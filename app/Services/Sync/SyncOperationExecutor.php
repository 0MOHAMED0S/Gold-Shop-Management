<?php

namespace App\Services\Sync;

use App\Contracts\Sync\SyncExecutionHook;
use App\Enums\PermissionName;
use App\Enums\SyncOperationStatus;
use App\Enums\SyncOperationType;
use App\Exceptions\InactiveAccountException;
use App\Exceptions\InventoryException;
use App\Exceptions\SyncException;
use App\Exceptions\TenantContextException;
use App\Models\Branch;
use App\Models\BranchUser;
use App\Models\Invoice;
use App\Models\PosDevice;
use App\Models\Shop;
use App\Models\SyncOperation;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Sales\SaleService;
use App\Support\Sync\SyncErrorClassification;
use Illuminate\Support\Facades\DB;
use Throwable;

class SyncOperationExecutor
{
    public function __construct(
        private readonly SaleService $saleService,
        private readonly SyncPeriodGuard $periodGuard,
        private readonly SyncErrorClassifier $errorClassifier,
        private readonly SyncExecutionHook $executionHook,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Execute a claimed 'processing' sync operation inside ONE atomic InnoDB transaction (TX #2).
     *
     * Global canonical lock order:
     * shops -> users -> branches -> branch_user -> pos_devices -> sync_operations
     * -> business_periods -> merchants -> treasuries -> gold_items -> invoices/receipt_deliveries.
     *
     * Dual-level fencing guarantees a stalled/zombie worker can NEVER commit or regress an operation
     * reclaimed or already committed by another worker.
     *
     * @return array{
     *     outcome: string,
     *     sequence_number: int,
     *     status: string,
     *     result_invoice_id: ?int,
     *     error_code: ?string,
     *     advances_cursor: bool
     * }
     */
    public function executeClaimedOperation(
        int $shopId,
        int $deviceId,
        int $operationId,
        string $leaseToken,
    ): array {
        try {
            return DB::transaction(function () use ($shopId, $deviceId, $operationId, $leaseToken): array {
                /** @var Shop $lockedShop */
                $lockedShop = Shop::query()->with('settings')->lockForUpdate()->findOrFail($shopId);

                if (! $lockedShop->isOperational()) {
                    throw TenantContextException::inactiveShop();
                }

                // Pre-read immutable routing columns to keep strict top-down lock order (users -> branches -> branch_user -> pos_devices -> sync_operations).
                $opMeta = SyncOperation::query()
                    ->where('shop_id', $lockedShop->id)
                    ->where('id', $operationId)
                    ->first(['submitted_by_user_id', 'branch_id', 'sequence_number']);

                if ($opMeta === null) {
                    return $this->fencedResult(0);
                }

                /** @var User|null $lockedActor */
                $lockedActor = User::withTrashed()
                    ->where('shop_id', $lockedShop->id)
                    ->where('id', (int) $opMeta->submitted_by_user_id)
                    ->lockForUpdate()
                    ->first();

                $lockedBranch = null;
                if ($lockedShop->has_branches) {
                    if ($opMeta->branch_id === null) {
                        throw InventoryException::invalidBranchForOperation(
                            'Branched shop sync operation is missing its operating branch.'
                        );
                    }

                    /** @var Branch|null $lockedBranch */
                    $lockedBranch = Branch::query()
                        ->where('shop_id', $lockedShop->id)
                        ->where('id', (int) $opMeta->branch_id)
                        ->lockForUpdate()
                        ->first();
                }

                $actorBranchActive = false;
                if ($lockedShop->has_branches && $lockedBranch !== null && $lockedActor !== null && ! $lockedActor->hasAllBranchesAccess()) {
                    $actorBranchActive = BranchUser::query()
                        ->where('shop_id', $lockedShop->id)
                        ->where('branch_id', $lockedBranch->id)
                        ->where('user_id', $lockedActor->id)
                        ->where('is_active', true)
                        ->lockForUpdate()
                        ->exists();
                }

                /** @var PosDevice|null $lockedDevice */
                $lockedDevice = PosDevice::query()
                    ->where('shop_id', $lockedShop->id)
                    ->where('id', $deviceId)
                    ->lockForUpdate()
                    ->first();

                /** @var SyncOperation|null $lockedOp */
                $lockedOp = SyncOperation::query()
                    ->where('shop_id', $lockedShop->id)
                    ->where('id', $operationId)
                    ->lockForUpdate()
                    ->first();

                if ($lockedDevice === null || $lockedOp === null) {
                    return $this->fencedResult((int) $opMeta->sequence_number);
                }

                // Dual-level pre-execution fencing check (including Q6 active device check, F-P4-08).
                if (! $this->passesFencing($lockedDevice, $lockedOp, $leaseToken)) {
                    return $this->fencedResult((int) $lockedOp->sequence_number);
                }

                // Q4: Post-lock actor active, branch membership, and permission revalidation!
                if ($lockedActor === null || $lockedActor->trashed() || ! $lockedActor->isTenantUser() || ! $lockedActor->is_active) {
                    throw new InactiveAccountException('Submitting employee account is inactive or deleted.');
                }

                if ($lockedShop->has_branches) {
                    if ($lockedBranch === null || ! $lockedBranch->is_active) {
                        throw InventoryException::invalidBranchForOperation(
                            'Operating branch is inactive or does not belong to this shop.'
                        );
                    }

                    if (! $lockedActor->hasAllBranchesAccess() && ! $actorBranchActive) {
                        throw TenantContextException::unauthorizedBranch();
                    }
                }

                // F-P4-10: Check live DB Spatie permission tables directly inside TX #2 (ZERO global cache DELETE/contention!).
                if (! $this->userHasPermissionInDatabase($lockedActor, PermissionName::SYNC_SUBMIT->value)) {
                    throw new SyncException(
                        'Submitting employee no longer holds sync.submit authorization.',
                        'ACTOR_PERMISSION_REVOKED',
                        403
                    );
                }

                // Injectable hook BEFORE sale execution (allows deterministic transient/zombie tests).
                $this->executionHook->beforeSaleExecution($lockedOp, $lockedDevice, $leaseToken);

                // Re-verify fencing if a test hook paused long enough for another worker to reclaim the lease!
                $freshDevice = PosDevice::query()->where('shop_id', $lockedShop->id)->where('id', $deviceId)->first();
                if ($freshDevice === null || $freshDevice->processing_lock_owner !== $leaseToken) {
                    return $this->fencedResult((int) $lockedOp->sequence_number);
                }

                if ($lockedOp->operation_type !== SyncOperationType::SALE) {
                    throw SyncException::invalidPayload("Unsupported sync operation type '{$lockedOp->operation_type->value}'.");
                }

                // Q5 & R-Q1: Validate intended_business_date against locked business_periods (never silent post into later period!).
                $intendedDate = $lockedOp->intended_business_date->toDateString();
                $periodResolution = $this->periodGuard->resolveAndLockForIntendedDate($lockedShop, $intendedDate);

                $payload = $lockedOp->decodedPayload();

                // Reuse SaleService directly inside this exact same InnoDB transaction!
                $invoice = $this->saleService->createSaleWithinLockedTenantTransaction(
                    lockedShop: $lockedShop,
                    lockedActor: $lockedActor,
                    lockedBranch: $lockedBranch,
                    data: $payload,
                    soldAtOverride: $lockedOp->client_created_at,
                    periodResolvedExplicitly: true,
                    explicitActivePeriod: $periodResolution['active_period'],
                    explicitLatestPeriod: $periodResolution['latest_period'],
                    resolveAndLockTreasury: null,
                    auditMetadata: [
                        'source' => 'offline_sync',
                        'sync_operation_id' => (int) $lockedOp->id,
                        'device_id' => (int) $lockedDevice->id,
                        'device_code' => $lockedDevice->device_code,
                        'sequence_number' => (int) $lockedOp->sequence_number,
                        'intended_business_date' => $intendedDate,
                        'client_created_at' => $lockedOp->client_created_at->toIso8601String(),
                    ],
                    durableCaptureContext: [
                        'source_channel' => 'offline_sync',
                    ],
                );

                // Injectable hook AFTER sale + receipt outbox insert and BEFORE TX #2 commits (rollback verification).
                $this->executionHook->afterSaleBeforeSyncCommit($lockedOp, $invoice);

                $now = now();
                $resultPayload = self::buildSucceededResultPayload($invoice);

                // Commit sync completion + result_invoice_id + cursor advance atomically inside TX #2!
                $lockedOp->update([
                    'status' => SyncOperationStatus::SUCCEEDED,
                    'resolution_type' => null,
                    'processing_lease_token' => null,
                    'result_invoice_id' => (int) $invoice->id,
                    'posted_business_period_id' => $invoice->business_period_id,
                    'result_payload' => json_encode($resultPayload, JSON_THROW_ON_ERROR),
                    'error_code' => null,
                    'error_message' => null,
                    'next_retry_at' => null,
                    'processed_at' => $now,
                ]);

                $lockedDevice->update([
                    'last_processed_sequence' => (int) $lockedOp->sequence_number,
                    'last_synced_at' => $now,
                ]);

                $this->auditLogger->log(
                    action: 'sync.operation.succeeded',
                    auditable: $lockedOp,
                    shopId: $lockedShop->id,
                    branchId: $lockedDevice->branch_id,
                    actor: $lockedActor,
                    newValues: [
                        'device_code' => $lockedDevice->device_code,
                        'sequence_number' => (int) $lockedOp->sequence_number,
                        'invoice_id' => (int) $invoice->id,
                        'invoice_number' => $invoice->invoice_number,
                        'receipt_delivery_id' => $invoice->receiptDelivery?->id,
                        'intended_business_date' => $intendedDate,
                        'posted_business_period_id' => $invoice->business_period_id,
                    ],
                );

                return [
                    'outcome' => 'succeeded',
                    'sequence_number' => (int) $lockedOp->sequence_number,
                    'status' => SyncOperationStatus::SUCCEEDED->value,
                    'result_invoice_id' => (int) $invoice->id,
                    'error_code' => null,
                    'advances_cursor' => true,
                ];
            }, 5);
        } catch (Throwable $e) {
            // TX #2 has been completely rolled back by InnoDB (zero invoice/treasury/ledger/receipt rows).
            $classification = $this->errorClassifier->classify($e);

            return $this->finalizeNonSuccess(
                shopId: $shopId,
                deviceId: $deviceId,
                operationId: $operationId,
                leaseToken: $leaseToken,
                classification: $classification,
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function buildSucceededResultPayload(Invoice $invoice): array
    {
        return [
            'invoice_id' => (int) $invoice->id,
            'invoice_uuid' => (string) $invoice->uuid,
            'invoice_number' => (string) $invoice->invoice_number,
            'operation_number' => (string) ($invoice->operation_number ?? $invoice->invoice_number),
            'business_period_id' => $invoice->business_period_id !== null ? (int) $invoice->business_period_id : null,
            'treasury_id' => (int) $invoice->treasury_id,
            'total_piasters' => (int) $invoice->total_piasters,
            'total_weight_mg' => (int) $invoice->total_weight_mg,
            'currency_code' => (string) $invoice->currency_code,
            'sold_at' => $invoice->sold_at?->toIso8601String(),
            'receipt_delivery_id' => $invoice->receiptDelivery?->id !== null ? (int) $invoice->receiptDelivery->id : null,
            'receipt_delivery_status' => $invoice->receiptDelivery?->status?->value,
            'receipt_idempotency_key' => $invoice->receiptDelivery?->idempotency_key,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function buildRejectedResultPayload(string $errorCode, string $errorMessage): array
    {
        return [
            'rejected' => true,
            'error_code' => $errorCode,
            'error_message' => $errorMessage,
        ];
    }

    /**
     * Fenced finalization transaction after TX #2 rollback for rejected, awaiting_resolution, or retry_wait.
     *
     * @return array{
     *     outcome: string,
     *     sequence_number: int,
     *     status: string,
     *     result_invoice_id: ?int,
     *     error_code: ?string,
     *     advances_cursor: bool
     * }
     */
    private function finalizeNonSuccess(
        int $shopId,
        int $deviceId,
        int $operationId,
        string $leaseToken,
        SyncErrorClassification $classification,
    ): array {
        return DB::transaction(function () use ($shopId, $deviceId, $operationId, $leaseToken, $classification): array {
            // Canonical lock order: shops -> pos_devices -> sync_operations.
            Shop::query()->lockForUpdate()->findOrFail($shopId);

            /** @var PosDevice|null $lockedDevice */
            $lockedDevice = PosDevice::query()
                ->where('shop_id', $shopId)
                ->where('id', $deviceId)
                ->lockForUpdate()
                ->first();

            /** @var SyncOperation|null $lockedOp */
            $lockedOp = SyncOperation::query()
                ->where('shop_id', $shopId)
                ->where('id', $operationId)
                ->lockForUpdate()
                ->first();

            if ($lockedDevice === null || $lockedOp === null) {
                return $this->fencedResult(0);
            }

            // Strict fencing: never overwrite if another worker reclaimed or committed this operation!
            if (
                $lockedDevice->processing_lock_owner !== $leaseToken
                || $lockedOp->status !== SyncOperationStatus::PROCESSING
                || $lockedOp->processing_lease_token !== $leaseToken
                || $lockedOp->result_invoice_id !== null
                || (int) $lockedOp->sequence_number !== (int) $lockedDevice->last_processed_sequence + 1
            ) {
                return $this->fencedResult((int) $lockedOp->sequence_number);
            }

            $now = now();

            if ($classification->targetStatus === SyncOperationStatus::REJECTED) {
                $lockedOp->update([
                    'status' => SyncOperationStatus::REJECTED,
                    'resolution_type' => null,
                    'processing_lease_token' => null,
                    'error_code' => $classification->errorCode,
                    'error_message' => $classification->errorMessage,
                    'result_payload' => json_encode(
                        self::buildRejectedResultPayload($classification->errorCode, $classification->errorMessage),
                        JSON_THROW_ON_ERROR
                    ),
                    'next_retry_at' => null,
                    'processed_at' => $now,
                ]);

                // Terminal business/actor rejection advances per-device cursor (SYNC-003, Q4)!
                $lockedDevice->update([
                    'last_processed_sequence' => (int) $lockedOp->sequence_number,
                    'last_synced_at' => $now,
                ]);

                $this->auditLogger->log(
                    action: 'sync.operation.rejected',
                    auditable: $lockedOp,
                    shopId: $shopId,
                    branchId: $lockedDevice->branch_id,
                    newValues: [
                        'device_code' => $lockedDevice->device_code,
                        'sequence_number' => (int) $lockedOp->sequence_number,
                        'submitted_by_user_id' => (int) $lockedOp->submitted_by_user_id,
                        'error_code' => $classification->errorCode,
                        'error_message' => $classification->errorMessage,
                    ],
                );

                return [
                    'outcome' => 'rejected',
                    'sequence_number' => (int) $lockedOp->sequence_number,
                    'status' => SyncOperationStatus::REJECTED->value,
                    'result_invoice_id' => null,
                    'error_code' => $classification->errorCode,
                    'advances_cursor' => true,
                ];
            }

            if ($classification->targetStatus === SyncOperationStatus::AWAITING_RESOLUTION) {
                $lockedOp->update([
                    'status' => SyncOperationStatus::AWAITING_RESOLUTION,
                    'resolution_type' => $classification->resolutionType,
                    'processing_lease_token' => null,
                    'blocked_business_period_id' => $classification->blockedBusinessPeriodId,
                    'blocked_treasury_id' => $classification->blockedTreasuryId,
                    'error_code' => $classification->errorCode,
                    'error_message' => $classification->errorMessage,
                    'next_retry_at' => null,
                ]);

                $auditAction = $classification->resolutionType?->value === 'treasury_retired'
                    ? 'sync.operation.blocked_treasury_retired'
                    : 'sync.operation.blocked_closed_period';

                $this->auditLogger->log(
                    action: $auditAction,
                    auditable: $lockedOp,
                    shopId: $shopId,
                    branchId: $lockedDevice->branch_id,
                    newValues: [
                        'device_code' => $lockedDevice->device_code,
                        'sequence_number' => (int) $lockedOp->sequence_number,
                        'resolution_type' => $classification->resolutionType?->value,
                        'intended_business_date' => $lockedOp->intended_business_date->toDateString(),
                        'blocked_business_period_id' => $classification->blockedBusinessPeriodId,
                        'blocked_treasury_id' => $classification->blockedTreasuryId,
                        'error_code' => $classification->errorCode,
                        'error_message' => $classification->errorMessage,
                    ],
                );

                return [
                    'outcome' => 'awaiting_resolution',
                    'sequence_number' => (int) $lockedOp->sequence_number,
                    'status' => SyncOperationStatus::AWAITING_RESOLUTION->value,
                    'result_invoice_id' => null,
                    'error_code' => $classification->errorCode,
                    'advances_cursor' => false,
                ];
            }

            // RETRY_WAIT: cursor does NOT advance; release device pause cleanly after backoff so Device B stays unblocked.
            $baseBackoff = max(0, (int) config('sync.retry_base_backoff_seconds', 5));
            $maxBackoff = max($baseBackoff, (int) config('sync.retry_max_backoff_seconds', 300));
            $delaySeconds = $baseBackoff === 0
                ? 0
                : min($maxBackoff, $baseBackoff * (2 ** min(max(0, (int) $lockedOp->attempt_count - 1), 8)));

            $nextRetryAt = $now->copy()->addSeconds($delaySeconds);

            $lockedOp->update([
                'status' => SyncOperationStatus::RETRY_WAIT,
                'resolution_type' => null,
                'processing_lease_token' => null,
                'error_code' => $classification->errorCode,
                'error_message' => $classification->errorMessage,
                'next_retry_at' => $nextRetryAt,
            ]);

            $this->auditLogger->log(
                action: 'sync.operation.retry_scheduled',
                auditable: $lockedOp,
                shopId: $shopId,
                branchId: $lockedDevice->branch_id,
                newValues: [
                    'device_code' => $lockedDevice->device_code,
                    'sequence_number' => (int) $lockedOp->sequence_number,
                    'attempt_count' => (int) $lockedOp->attempt_count,
                    'next_retry_at' => $nextRetryAt->toIso8601String(),
                    'error_code' => $classification->errorCode,
                    'error_message' => $classification->errorMessage,
                ],
            );

            return [
                'outcome' => 'retry_wait',
                'sequence_number' => (int) $lockedOp->sequence_number,
                'status' => SyncOperationStatus::RETRY_WAIT->value,
                'result_invoice_id' => null,
                'error_code' => $classification->errorCode,
                'advances_cursor' => false,
            ];
        }, 5);
    }

    private function passesFencing(PosDevice $lockedDevice, SyncOperation $lockedOp, string $leaseToken): bool
    {
        if ($lockedDevice->isRevoked()) {
            return false;
        }

        if ($lockedDevice->processing_lock_owner !== $leaseToken) {
            return false;
        }

        if ($lockedDevice->processing_lock_until === null || $lockedDevice->processing_lock_until->isPast()) {
            return false;
        }

        if ($lockedOp->status !== SyncOperationStatus::PROCESSING || $lockedOp->processing_lease_token !== $leaseToken) {
            return false;
        }

        if ($lockedOp->result_invoice_id !== null) {
            return false;
        }

        if ((int) $lockedOp->sequence_number !== (int) $lockedDevice->last_processed_sequence + 1) {
            return false;
        }

        return true;
    }

    /**
     * Authoritative read-only post-lock permission check against Spatie RBAC tables without flushing global cache (F-P4-10).
     */
    private function userHasPermissionInDatabase(User $lockedActor, string $permissionName): bool
    {
        $guardName = 'sanctum';
        $modelType = $lockedActor->getMorphClass();
        $modelId = (int) $lockedActor->getKey();

        $hasDirectPermission = DB::table('model_has_permissions as mhp')
            ->join('permissions as p', 'p.id', '=', 'mhp.permission_id')
            ->where('mhp.model_type', $modelType)
            ->where('mhp.model_id', $modelId)
            ->where('p.name', $permissionName)
            ->where('p.guard_name', $guardName)
            ->exists();

        if ($hasDirectPermission) {
            return true;
        }

        return DB::table('model_has_roles as mhr')
            ->join('role_has_permissions as rhp', 'rhp.role_id', '=', 'mhr.role_id')
            ->join('permissions as p', 'p.id', '=', 'rhp.permission_id')
            ->where('mhr.model_type', $modelType)
            ->where('mhr.model_id', $modelId)
            ->where('p.name', $permissionName)
            ->where('p.guard_name', $guardName)
            ->exists();
    }

    /**
     * @return array{
     *     outcome: string,
     *     sequence_number: int,
     *     status: string,
     *     result_invoice_id: ?int,
     *     error_code: ?string,
     *     advances_cursor: bool
     * }
     */
    private function fencedResult(int $sequenceNumber): array
    {
        return [
            'outcome' => 'fenced_out',
            'sequence_number' => $sequenceNumber,
            'status' => 'fenced_out',
            'result_invoice_id' => null,
            'error_code' => null,
            'advances_cursor' => false,
        ];
    }
}
