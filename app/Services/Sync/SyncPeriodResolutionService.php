<?php

namespace App\Services\Sync;

use App\Enums\BusinessPeriodStatus;
use App\Enums\SyncOperationStatus;
use App\Enums\SyncPeriodResolutionAction;
use App\Enums\SyncResolutionType;
use App\Exceptions\InactiveAccountException;
use App\Exceptions\InventoryException;
use App\Exceptions\LedgerException;
use App\Exceptions\SaleException;
use App\Exceptions\SyncException;
use App\Exceptions\SyncTreasuryRetiredException;
use App\Exceptions\TenantContextException;
use App\Models\Branch;
use App\Models\BranchUser;
use App\Models\BusinessPeriod;
use App\Models\PosDevice;
use App\Models\Shop;
use App\Models\SyncOperation;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Sales\SaleService;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Support\Facades\DB;

class SyncPeriodResolutionService
{
    public function __construct(
        private readonly SaleService $saleService,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Explicitly resolve a closed-period sync operation (`resolution_type = 'closed_period'`, Q5).
     *
     * MUST be executed inside an active IdempotencyService transaction (or opens its own canonical transaction).
     * Never silently substitutes a retired treasury; never mutates closed periods.
     *
     * Canonical lock order:
     * shops -> idempotency_keys -> users -> branches -> branch_user -> pos_devices -> sync_operations
     * -> business_periods -> merchants -> treasuries -> gold_items -> invoices/receipt_deliveries.
     *
     * @return array{operation: SyncOperation, device: PosDevice}
     */
    public function resolve(
        OperatingContext $context,
        SyncOperation $operation,
        SyncPeriodResolutionAction $action,
        string $reason,
        User $resolver,
    ): array {
        $execute = function () use ($context, $operation, $action, $reason, $resolver): array {
            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->with('settings')->lockForUpdate()->findOrFail($context->shopId);

            if (! $lockedShop->isOperational()) {
                throw TenantContextException::inactiveShop();
            }

            /** @var User|null $lockedResolver */
            $lockedResolver = User::query()
                ->where('shop_id', $lockedShop->id)
                ->where('id', $resolver->id)
                ->lockForUpdate()
                ->first();

            if ($lockedResolver === null || ! $lockedResolver->isTenantUser()) {
                throw TenantContextException::missingTenantEmployee();
            }

            if (! $lockedResolver->is_active) {
                throw new InactiveAccountException('Your user account is inactive.');
            }

            // Pre-read immutable branch_id & device_id to keep strict canonical lock order.
            $opMeta = SyncOperation::query()
                ->where('shop_id', $lockedShop->id)
                ->where('id', $operation->id)
                ->first(['branch_id', 'device_id']);

            if ($opMeta === null) {
                throw TenantContextException::unauthorizedBranch();
            }

            $lockedBranch = null;
            if ($lockedShop->has_branches && $opMeta->branch_id !== null) {
                /** @var Branch|null $lockedBranch */
                $lockedBranch = Branch::query()
                    ->where('shop_id', $lockedShop->id)
                    ->where('id', (int) $opMeta->branch_id)
                    ->lockForUpdate()
                    ->first();

                if ($lockedBranch === null || (! $lockedBranch->is_active && $action !== SyncPeriodResolutionAction::REJECT)) {
                    throw InventoryException::invalidBranchForOperation(
                        'Operating branch is inactive or does not belong to this shop.'
                    );
                }

                if (! $lockedResolver->hasAllBranchesAccess()) {
                    $hasAccess = BranchUser::query()
                        ->where('shop_id', $lockedShop->id)
                        ->where('branch_id', $lockedBranch->id)
                        ->where('user_id', $lockedResolver->id)
                        ->where('is_active', true)
                        ->lockForUpdate()
                        ->exists();

                    if (! $hasAccess) {
                        throw TenantContextException::unauthorizedBranch();
                    }
                }
            }

            /** @var PosDevice|null $lockedDevice */
            $lockedDevice = PosDevice::query()
                ->where('shop_id', $lockedShop->id)
                ->where('id', (int) $opMeta->device_id)
                ->lockForUpdate()
                ->first();

            /** @var SyncOperation|null $lockedOp */
            $lockedOp = SyncOperation::query()
                ->where('shop_id', $lockedShop->id)
                ->where('id', $operation->id)
                ->lockForUpdate()
                ->first();

            if ($lockedDevice === null || $lockedOp === null) {
                throw SyncException::deviceNotFound();
            }

            if ($lockedOp->status !== SyncOperationStatus::AWAITING_RESOLUTION) {
                throw SyncException::notAwaitingResolution($lockedOp->status->value);
            }

            if ($lockedOp->resolution_type !== SyncResolutionType::CLOSED_PERIOD) {
                throw SyncException::resolutionTypeMismatch(
                    SyncResolutionType::CLOSED_PERIOD->value,
                    $lockedOp->resolution_type?->value
                );
            }

            $expectedSeq = (int) $lockedDevice->last_processed_sequence + 1;
            if ((int) $lockedOp->sequence_number !== $expectedSeq) {
                throw SyncException::notNextInSequence((int) $lockedOp->sequence_number, $expectedSeq);
            }

            $trimmedReason = mb_substr(trim($reason), 0, 500);
            $now = now();

            if ($action === SyncPeriodResolutionAction::REJECT) {
                $lockedOp->update([
                    'status' => SyncOperationStatus::REJECTED,
                    'processing_lease_token' => null,
                    'error_code' => 'REJECTED_CLOSED_PERIOD',
                    'error_message' => $trimmedReason,
                    'result_payload' => json_encode(
                        SyncOperationExecutor::buildRejectedResultPayload('REJECTED_CLOSED_PERIOD', $trimmedReason),
                        JSON_THROW_ON_ERROR
                    ),
                    'resolution_action' => $action->value,
                    'resolved_by_user_id' => $lockedResolver->id,
                    'resolution_reason' => $trimmedReason,
                    'resolved_at' => $now,
                    'processed_at' => $now,
                ]);

                $lockedDevice->update([
                    'last_processed_sequence' => (int) $lockedOp->sequence_number,
                    'last_synced_at' => $now,
                ]);

                $this->auditLogger->log(
                    action: 'sync.operation.resolved_rejected',
                    auditable: $lockedOp,
                    shopId: $lockedShop->id,
                    branchId: $lockedDevice->branch_id,
                    actor: $lockedResolver,
                    newValues: [
                        'resolution_type' => SyncResolutionType::CLOSED_PERIOD->value,
                        'resolution_action' => $action->value,
                        'resolution_reason' => $trimmedReason,
                        'intended_business_date' => $lockedOp->intended_business_date->toDateString(),
                        'blocked_business_period_id' => $lockedOp->blocked_business_period_id,
                    ],
                );

                return [
                    'operation' => $lockedOp->fresh(['device', 'branch', 'resolvedBy', 'blockedBusinessPeriod']),
                    'device' => $lockedDevice->fresh(),
                ];
            }

            // Explicit late-posting into current open business period (never mutates closed period!).
            $periods = BusinessPeriod::query()
                ->where('shop_id', $lockedShop->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            /** @var BusinessPeriod|null $openPeriod */
            $openPeriod = $periods->first(
                static fn (BusinessPeriod $p): bool => $p->status === BusinessPeriodStatus::OPEN
            );
            /** @var BusinessPeriod|null $latestPeriod */
            $latestPeriod = $periods->sortByDesc('period_number')->first();

            if ($openPeriod === null) {
                throw LedgerException::noOpenBusinessPeriod(
                    'Open a business period before resolving a closed-period offline sale via late posting.'
                );
            }

            try {
                $invoice = $this->saleService->createSaleWithinLockedTenantTransaction(
                    lockedShop: $lockedShop,
                    lockedActor: $lockedResolver,
                    lockedBranch: $lockedBranch,
                    data: $lockedOp->decodedPayload(),
                    soldAtOverride: $lockedOp->client_created_at,
                    periodResolvedExplicitly: true,
                    explicitActivePeriod: $openPeriod,
                    explicitLatestPeriod: $latestPeriod,
                    resolveAndLockTreasury: null,
                    auditMetadata: [
                        'source' => 'offline_sync_period_resolution',
                        'late_offline_sale' => true,
                        'sync_operation_id' => (int) $lockedOp->id,
                        'device_code' => $lockedDevice->device_code,
                        'sequence_number' => (int) $lockedOp->sequence_number,
                        'original_submitted_by_user_id' => (int) $lockedOp->submitted_by_user_id,
                        'original_business_date' => $lockedOp->intended_business_date->toDateString(),
                        'blocked_business_period_id' => $lockedOp->blocked_business_period_id,
                        'posted_business_period_id' => (int) $openPeriod->id,
                        'resolved_by_user_id' => (int) $lockedResolver->id,
                        'resolution_reason' => $trimmedReason,
                    ],
                    durableCaptureContext: [
                        'source_channel' => 'offline_sync_period_resolution',
                    ],
                );
            } catch (SaleException $e) {
                if ($e->isRetiredTreasury()) {
                    // Never assume post_to_current_open_period resolves a retired treasury (R-Q2)!
                    throw SyncTreasuryRetiredException::forTreasury(
                        (string) ($e->blockedTreasuryCode() ?? ''),
                        (int) ($e->blockedTreasuryId() ?? 0)
                    );
                }

                throw $e;
            }

            $resultPayload = SyncOperationExecutor::buildSucceededResultPayload($invoice);
            $resultPayload['late_offline_sale'] = true;
            $resultPayload['original_business_date'] = $lockedOp->intended_business_date->toDateString();

            $lockedOp->update([
                'status' => SyncOperationStatus::SUCCEEDED,
                'processing_lease_token' => null,
                'result_invoice_id' => (int) $invoice->id,
                'posted_business_period_id' => (int) $openPeriod->id,
                'result_payload' => json_encode($resultPayload, JSON_THROW_ON_ERROR),
                'error_code' => null,
                'error_message' => null,
                'resolution_action' => $action->value,
                'resolved_by_user_id' => $lockedResolver->id,
                'resolution_reason' => $trimmedReason,
                'resolved_at' => $now,
                'processed_at' => $now,
            ]);

            $lockedDevice->update([
                'last_processed_sequence' => (int) $lockedOp->sequence_number,
                'last_synced_at' => $now,
            ]);

            $this->auditLogger->log(
                action: 'sync.operation.resolved_late_post',
                auditable: $lockedOp,
                shopId: $lockedShop->id,
                branchId: $lockedDevice->branch_id,
                actor: $lockedResolver,
                newValues: [
                    'resolution_type' => SyncResolutionType::CLOSED_PERIOD->value,
                    'resolution_action' => $action->value,
                    'resolution_reason' => $trimmedReason,
                    'invoice_id' => (int) $invoice->id,
                    'original_business_date' => $lockedOp->intended_business_date->toDateString(),
                    'blocked_business_period_id' => $lockedOp->blocked_business_period_id,
                    'posted_business_period_id' => (int) $openPeriod->id,
                    'client_created_at' => $lockedOp->client_created_at->toIso8601String(),
                ],
            );

            return [
                'operation' => $lockedOp->fresh(['device', 'branch', 'resultInvoice.receiptDelivery', 'resolvedBy', 'postedBusinessPeriod']),
                'device' => $lockedDevice->fresh(),
            ];
        };

        return DB::transactionLevel() > 0 ? $execute() : DB::transaction($execute, 5);
    }
}
