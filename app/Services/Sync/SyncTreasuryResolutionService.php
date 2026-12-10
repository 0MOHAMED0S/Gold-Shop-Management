<?php

namespace App\Services\Sync;

use App\Enums\SyncOperationStatus;
use App\Enums\SyncResolutionType;
use App\Enums\SyncTreasuryResolutionAction;
use App\Exceptions\InactiveAccountException;
use App\Exceptions\InventoryException;
use App\Exceptions\LedgerException;
use App\Exceptions\SyncException;
use App\Exceptions\SyncTransientException;
use App\Exceptions\TenantContextException;
use App\Models\Branch;
use App\Models\BranchUser;
use App\Models\PosDevice;
use App\Models\Shop;
use App\Models\SyncOperation;
use App\Models\Treasury;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Sales\SaleService;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Support\Facades\DB;

class SyncTreasuryResolutionService
{
    public function __construct(
        private readonly SaleService $saleService,
        private readonly SyncPeriodGuard $periodGuard,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Explicitly resolve a permanently retired (soft-deleted) treasury sync hold (`resolution_type = 'treasury_retired'`, R-Q2).
     *
     * Completely separate from closed-period resolution:
     * - Never silently substitutes a treasury (target_treasury_id must be explicit for post_with_treasury).
     * - Rejects cross-branch treasuries (422 CROSS_BRANCH_TREASURY_NOT_ALLOWED).
     * - Requires all_branches_access for shop-level central treasury routing (403 CENTRAL_TREASURY_ACCESS_REQUIRED).
     * - Still enforces Q5 period matching (refuses silent posting into a later period!).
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
        SyncTreasuryResolutionAction $action,
        string $reason,
        ?int $targetTreasuryId,
        User $resolver,
    ): array {
        $execute = function () use ($context, $operation, $action, $reason, $targetTreasuryId, $resolver): array {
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

            // Pre-read immutable branch_id & device_id so branches -> branch_user lock strictly BEFORE pos_devices.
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

                if ($lockedBranch === null || (! $lockedBranch->is_active && $action !== SyncTreasuryResolutionAction::REJECT)) {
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

            if ($lockedOp->resolution_type !== SyncResolutionType::TREASURY_RETIRED) {
                throw SyncException::resolutionTypeMismatch(
                    SyncResolutionType::TREASURY_RETIRED->value,
                    $lockedOp->resolution_type?->value
                );
            }

            $expectedSeq = (int) $lockedDevice->last_processed_sequence + 1;
            if ((int) $lockedOp->sequence_number !== $expectedSeq) {
                throw SyncException::notNextInSequence((int) $lockedOp->sequence_number, $expectedSeq);
            }

            $trimmedReason = mb_substr(trim($reason), 0, 500);
            $now = now();

            if ($action === SyncTreasuryResolutionAction::REJECT) {
                $lockedOp->update([
                    'status' => SyncOperationStatus::REJECTED,
                    'processing_lease_token' => null,
                    'error_code' => 'REJECTED_TREASURY_RETIRED',
                    'error_message' => $trimmedReason,
                    'result_payload' => json_encode(
                        SyncOperationExecutor::buildRejectedResultPayload('REJECTED_TREASURY_RETIRED', $trimmedReason),
                        JSON_THROW_ON_ERROR
                    ),
                    'selected_treasury_id' => null,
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
                    action: 'sync.operation.treasury_resolved_rejected',
                    auditable: $lockedOp,
                    shopId: $lockedShop->id,
                    branchId: $lockedDevice->branch_id,
                    actor: $lockedResolver,
                    newValues: [
                        'resolution_type' => SyncResolutionType::TREASURY_RETIRED->value,
                        'resolution_action' => $action->value,
                        'resolution_reason' => $trimmedReason,
                        'blocked_treasury_id' => $lockedOp->blocked_treasury_id,
                    ],
                );

                return [
                    'operation' => $lockedOp->fresh(['device', 'branch', 'resolvedBy', 'blockedTreasury']),
                    'device' => $lockedDevice->fresh(),
                ];
            }

            if ($targetTreasuryId === null || $targetTreasuryId < 1) {
                throw SyncException::targetTreasuryUnavailable('An explicit target_treasury_id is required for post_with_treasury.');
            }

            // Still enforce Q5 intended_business_date period guard! Never silently post into a later period!
            $intendedDate = $lockedOp->intended_business_date->toDateString();
            try {
                $periodResolution = $this->periodGuard->resolveAndLockForIntendedDate($lockedShop, $intendedDate);
            } catch (SyncTransientException $e) {
                throw LedgerException::noOpenBusinessPeriod($e->getMessage());
            }

            // Resolve and lock selected treasury strictly at Step 7 (AFTER merchants lock, BEFORE gold_items lock!).
            $selectedTreasuryRef = null;
            $treasuryResolverCallback = function (Shop $shop, ?Branch $branch) use ($targetTreasuryId, $lockedResolver, $lockedOp, &$selectedTreasuryRef): Treasury {
                /** @var Treasury|null $candidate */
                $candidate = Treasury::withTrashed()
                    ->where('shop_id', $shop->id)
                    ->where('id', $targetTreasuryId)
                    ->lockForUpdate()
                    ->first();

                if ($candidate === null || $candidate->trashed() || ! $candidate->is_active) {
                    throw SyncException::targetTreasuryUnavailable(
                        'Selected treasury does not exist in this shop, is inactive, or has been retired.'
                    );
                }

                if (strtoupper((string) $candidate->currency_code) !== strtoupper((string) $shop->currency_code)) {
                    throw SyncException::targetTreasuryUnavailable(
                        'Selected treasury currency does not match the shop currency.'
                    );
                }

                // Enforce strict existing branch accounting & visibility compatibility (R-Q2) without cross-branch oracle (F-P4-05).
                if ($shop->has_branches) {
                    if ($candidate->branch_id !== null && (int) $candidate->branch_id !== (int) $lockedOp->branch_id) {
                        if (! $lockedResolver->hasAllBranchesAccess() && ! $lockedResolver->hasBranchAccess((int) $candidate->branch_id)) {
                            throw SyncException::targetTreasuryUnavailable(
                                'Selected treasury does not exist in this shop, is inactive, or has been retired.'
                            );
                        }

                        throw SyncException::crossBranchTreasuryNotAllowed();
                    }

                    if ($candidate->branch_id === null && ! $lockedResolver->hasAllBranchesAccess()) {
                        throw SyncException::centralTreasuryAccessRequired();
                    }
                } elseif ($candidate->branch_id !== null) {
                    throw SyncException::targetTreasuryUnavailable('Branchless shops can only post to a shop-level treasury.');
                }

                $selectedTreasuryRef = $candidate;

                return $candidate;
            };

            $invoice = $this->saleService->createSaleWithinLockedTenantTransaction(
                lockedShop: $lockedShop,
                lockedActor: $lockedResolver,
                lockedBranch: $lockedBranch,
                data: $lockedOp->decodedPayload(),
                soldAtOverride: $lockedOp->client_created_at,
                periodResolvedExplicitly: true,
                explicitActivePeriod: $periodResolution['active_period'],
                explicitLatestPeriod: $periodResolution['latest_period'],
                resolveAndLockTreasury: $treasuryResolverCallback,
                auditMetadata: [
                    'source' => 'offline_sync_treasury_resolution',
                    'treasury_override' => true,
                    'sync_operation_id' => (int) $lockedOp->id,
                    'device_code' => $lockedDevice->device_code,
                    'sequence_number' => (int) $lockedOp->sequence_number,
                    'original_submitted_by_user_id' => (int) $lockedOp->submitted_by_user_id,
                    'blocked_treasury_id' => $lockedOp->blocked_treasury_id,
                    'selected_treasury_id' => $targetTreasuryId,
                    'resolved_by_user_id' => (int) $lockedResolver->id,
                    'resolution_reason' => $trimmedReason,
                ],
                durableCaptureContext: [
                    'source_channel' => 'offline_sync_treasury_resolution',
                ],
            );

            $resultPayload = SyncOperationExecutor::buildSucceededResultPayload($invoice);
            $resultPayload['treasury_override'] = true;
            $resultPayload['blocked_treasury_id'] = $lockedOp->blocked_treasury_id;
            $resultPayload['selected_treasury_id'] = (int) ($selectedTreasuryRef?->id ?? $invoice->treasury_id);

            $lockedOp->update([
                'status' => SyncOperationStatus::SUCCEEDED,
                'processing_lease_token' => null,
                'result_invoice_id' => (int) $invoice->id,
                'posted_business_period_id' => $invoice->business_period_id,
                'selected_treasury_id' => (int) ($selectedTreasuryRef?->id ?? $invoice->treasury_id),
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
                action: 'sync.operation.treasury_resolved_posted',
                auditable: $lockedOp,
                shopId: $lockedShop->id,
                branchId: $lockedDevice->branch_id,
                actor: $lockedResolver,
                newValues: [
                    'resolution_type' => SyncResolutionType::TREASURY_RETIRED->value,
                    'resolution_action' => $action->value,
                    'resolution_reason' => $trimmedReason,
                    'invoice_id' => (int) $invoice->id,
                    'blocked_treasury_id' => $lockedOp->blocked_treasury_id,
                    'selected_treasury_id' => (int) ($selectedTreasuryRef?->id ?? $invoice->treasury_id),
                    'client_created_at' => $lockedOp->client_created_at->toIso8601String(),
                ],
            );

            return [
                'operation' => $lockedOp->fresh(['device', 'branch', 'resultInvoice.receiptDelivery', 'resolvedBy', 'blockedTreasury', 'selectedTreasury']),
                'device' => $lockedDevice->fresh(),
            ];
        };

        return DB::transactionLevel() > 0 ? $execute() : DB::transaction($execute, 5);
    }
}
