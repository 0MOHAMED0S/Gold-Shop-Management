<?php

namespace App\Services\Receipts;

use App\Enums\ReceiptDeliveryStatus;
use App\Exceptions\InactiveAccountException;
use App\Exceptions\ReceiptDeliveryException;
use App\Exceptions\TenantContextException;
use App\Models\BranchUser;
use App\Models\ReceiptDelivery;
use App\Models\Shop;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Support\Facades\DB;

class ReceiptDeliveryRetryService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Re-queue a failed_permanent or delayed pending receipt delivery reusing the EXACT SAME idempotency_key.
     *
     * Canonical lock order: shops -> users -> branch_user -> receipt_deliveries.
     */
    public function retry(OperatingContext $context, ReceiptDelivery $delivery, User $actor): ReceiptDelivery
    {
        return DB::transaction(function () use ($context, $delivery, $actor): ReceiptDelivery {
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

            if ($lockedShop->has_branches && $delivery->branch_id !== null && ! $lockedActor->hasAllBranchesAccess()) {
                $hasAccess = BranchUser::query()
                    ->where('shop_id', $lockedShop->id)
                    ->where('branch_id', (int) $delivery->branch_id)
                    ->where('user_id', $lockedActor->id)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->exists();

                if (! $hasAccess) {
                    throw TenantContextException::unauthorizedBranch();
                }
            }

            /** @var ReceiptDelivery|null $lockedDelivery */
            $lockedDelivery = ReceiptDelivery::query()
                ->where('shop_id', $lockedShop->id)
                ->where('id', $delivery->id)
                ->lockForUpdate()
                ->first();

            if ($lockedDelivery === null) {
                throw TenantContextException::unauthorizedBranch();
            }

            if ($lockedDelivery->status === ReceiptDeliveryStatus::DELIVERED) {
                throw ReceiptDeliveryException::alreadyDelivered();
            }

            if (
                $lockedDelivery->status === ReceiptDeliveryStatus::SENDING
                && $lockedDelivery->leased_until !== null
                && $lockedDelivery->leased_until->isFuture()
            ) {
                throw ReceiptDeliveryException::deliveryInProgress();
            }

            $extraAttempts = max(1, (int) config('receipts.manual_retry_extra_attempts', 5));
            $newMaxAttempts = max((int) $lockedDelivery->max_attempts, (int) $lockedDelivery->attempt_count + $extraAttempts);

            $oldStatus = $lockedDelivery->status->value;

            // Strictly preserve original idempotency_key — never regenerate!
            $lockedDelivery->update([
                'status' => ReceiptDeliveryStatus::PENDING,
                'max_attempts' => $newMaxAttempts,
                'lease_token' => null,
                'leased_until' => null,
                'next_retry_at' => now(),
            ]);

            $this->auditLogger->log(
                action: 'receipt.delivery.manual_retry_queued',
                auditable: $lockedDelivery,
                shopId: $lockedShop->id,
                branchId: $lockedDelivery->branch_id,
                actor: $lockedActor,
                oldValues: ['status' => $oldStatus],
                newValues: [
                    'status' => ReceiptDeliveryStatus::PENDING->value,
                    'idempotency_key' => $lockedDelivery->idempotency_key,
                    'attempt_count' => (int) $lockedDelivery->attempt_count,
                    'max_attempts' => $newMaxAttempts,
                ],
            );

            return $lockedDelivery->fresh(['invoice', 'branch']);
        }, 5);
    }
}
