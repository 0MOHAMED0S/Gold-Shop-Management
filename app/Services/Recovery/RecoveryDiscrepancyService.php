<?php

namespace App\Services\Recovery;

use App\Enums\RecoveryDiscrepancyStatus;
use App\Exceptions\InactiveAccountException;
use App\Exceptions\RecoveryException;
use App\Exceptions\TenantContextException;
use App\Models\BranchUser;
use App\Models\RecoveryDiscrepancy;
use App\Models\RecoveryDiscrepancyReview;
use App\Models\Shop;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Support\Facades\DB;

/**
 * DR-Q5 & RECOVERY-003: Auditable manual discrepancy review state machine.
 *
 * Permits authorized Shop Owners (recovery.review-discrepancies) to transition discrepancies:
 *   manual_review_required -> reviewed_acknowledged -> resolved
 *   manual_review_required -> resolved
 *
 * Strictly prohibits fabricating or modifying ANY invoices, journal entries, treasury movements,
 * gold items, inventory movements, receipt deliveries, or daily closings.
 */
class RecoveryDiscrepancyService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    public function review(
        OperatingContext $context,
        RecoveryDiscrepancy $discrepancy,
        RecoveryDiscrepancyStatus $newStatus,
        string $reason,
        ?string $notes,
        User $actor,
    ): RecoveryDiscrepancy {
        $trimmedReason = trim($reason);
        $trimmedNotes = $notes !== null && trim($notes) !== '' ? trim($notes) : null;

        return DB::transaction(function () use ($context, $discrepancy, $newStatus, $trimmedReason, $trimmedNotes, $actor): RecoveryDiscrepancy {
            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->lockForUpdate()->findOrFail($context->shopId);

            if (! $lockedShop->isOperational()) {
                throw TenantContextException::inactiveShop();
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

            /** @var RecoveryDiscrepancy|null $lockedDiscrepancy */
            $lockedDiscrepancy = RecoveryDiscrepancy::query()
                ->where('shop_id', $lockedShop->id)
                ->where('id', $discrepancy->id)
                ->lockForUpdate()
                ->first();

            if ($lockedDiscrepancy === null) {
                throw TenantContextException::crossTenantDenied();
            }

            // Re-verify strict branch authorization inside the transaction (DR-Q5).
            if ($lockedShop->has_branches && ! $lockedActor->hasAllBranchesAccess()) {
                if ($lockedDiscrepancy->branch_id === null) {
                    throw TenantContextException::unauthorizedBranch();
                }

                $hasBranchMembership = BranchUser::query()
                    ->where('shop_id', $lockedShop->id)
                    ->where('branch_id', $lockedDiscrepancy->branch_id)
                    ->where('user_id', $lockedActor->id)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->exists();

                if (! $hasBranchMembership) {
                    throw TenantContextException::unauthorizedBranch();
                }
            }

            $previousStatus = $lockedDiscrepancy->status;
            if (! $previousStatus->canTransitionTo($newStatus)) {
                throw RecoveryException::invalidDiscrepancyTransition($previousStatus->value, $newStatus->value);
            }

            $reviewedAt = now();

            $lockedDiscrepancy->update([
                'status' => $newStatus,
                'reviewed_by' => $lockedActor->id,
                'reviewed_at' => $reviewedAt,
                'review_reason' => mb_substr($trimmedReason, 0, 500),
                'review_notes' => $trimmedNotes,
            ]);

            $review = RecoveryDiscrepancyReview::query()->create([
                'shop_id' => $lockedShop->id,
                'recovery_discrepancy_id' => $lockedDiscrepancy->id,
                'previous_status' => $previousStatus,
                'new_status' => $newStatus,
                'reason' => mb_substr($trimmedReason, 0, 500),
                'notes' => $trimmedNotes,
                'actor_user_id' => $lockedActor->id,
                'created_at' => $reviewedAt,
            ]);

            $this->auditLogger->log(
                action: 'recovery.discrepancy.reviewed',
                auditable: $lockedDiscrepancy,
                shopId: $lockedShop->id,
                branchId: $lockedDiscrepancy->branch_id,
                actor: $lockedActor,
                oldValues: [
                    'status' => $previousStatus->value,
                ],
                newValues: [
                    'status' => $newStatus->value,
                    'review_id' => (int) $review->id,
                    'reason' => $review->reason,
                    'notes' => $review->notes,
                    'category' => $lockedDiscrepancy->category->value,
                    'discrepancy_type' => $lockedDiscrepancy->discrepancy_type->value,
                    'operation_number' => $lockedDiscrepancy->operation_number,
                    'invoice_number' => $lockedDiscrepancy->invoice_number,
                ],
            );

            return $lockedDiscrepancy->fresh(['branch', 'reviewedBy', 'reviews.actor']);
        }, 5);
    }
}
