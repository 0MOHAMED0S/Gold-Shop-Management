<?php

namespace App\Services\Sync;

use App\Enums\SyncOperationStatus;
use App\Exceptions\InactiveAccountException;
use App\Exceptions\InventoryException;
use App\Exceptions\SyncException;
use App\Exceptions\TenantContextException;
use App\Models\Branch;
use App\Models\BranchUser;
use App\Models\PosDevice;
use App\Models\Shop;
use App\Models\SyncOperation;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Support\Facades\DB;

class PosDeviceService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Register a new offline POS device bound immutably to the shop and (if branched) active operating branch.
     *
     * Canonical lock order: shops -> users -> branches -> branch_user -> pos_devices.
     *
     * @param  array<string, mixed>  $data
     */
    public function register(OperatingContext $context, array $data, User $actor): PosDevice
    {
        return DB::transaction(function () use ($context, $data, $actor): PosDevice {
            [$lockedShop, $lockedActor, $lockedBranch] = $this->lockAndValidateLocationContext(
                $context->shopId,
                $context->hasBranches,
                $context->branchId,
                $actor->id
            );

            $deviceCode = strtoupper(trim((string) $data['device_code']));

            $codeExists = PosDevice::withTrashed()
                ->where('shop_id', $lockedShop->id)
                ->where('device_code', $deviceCode)
                ->lockForUpdate()
                ->exists();

            if ($codeExists) {
                throw SyncException::deviceCodeAlreadyExists($deviceCode);
            }

            $device = PosDevice::query()->create([
                'shop_id' => $lockedShop->id,
                'branch_id' => $lockedBranch?->id,
                'device_code' => $deviceCode,
                'name' => trim((string) $data['name']),
                'is_active' => true,
                'registered_by' => $lockedActor->id,
                'last_processed_sequence' => 0,
            ]);

            $this->auditLogger->log(
                action: 'sync.device.registered',
                auditable: $device,
                shopId: $lockedShop->id,
                branchId: $lockedBranch?->id,
                actor: $lockedActor,
                newValues: [
                    'device_code' => $device->device_code,
                    'name' => $device->name,
                    'branch_id' => $device->branch_id,
                    'is_active' => true,
                ],
            );

            return $device->fresh(['branch', 'registeredBy']);
        }, 5);
    }

    /**
     * Update POS device display name (shop_id and branch_id are strictly immutable).
     *
     * @param  array<string, mixed>  $data
     */
    public function update(OperatingContext $context, PosDevice $device, array $data, User $actor): PosDevice
    {
        return DB::transaction(function () use ($context, $device, $data, $actor): PosDevice {
            [$lockedShop, $lockedActor, $lockedDevice] = $this->lockDeviceForManagement(
                $context->shopId,
                $device->id,
                $actor->id
            );

            $oldName = $lockedDevice->name;
            $newName = trim((string) $data['name']);

            $lockedDevice->update([
                'name' => $newName,
            ]);

            $this->auditLogger->log(
                action: 'sync.device.updated',
                auditable: $lockedDevice,
                shopId: $lockedShop->id,
                branchId: $lockedDevice->branch_id,
                actor: $lockedActor,
                oldValues: ['name' => $oldName],
                newValues: ['name' => $newName],
            );

            return $lockedDevice->fresh(['branch', 'registeredBy', 'revokedBy']);
        }, 5);
    }

    /**
     * Revoke/suspend an active POS device with mandatory auditable reason (Q6).
     */
    public function revoke(OperatingContext $context, PosDevice $device, string $reason, User $actor): PosDevice
    {
        return DB::transaction(function () use ($context, $device, $reason, $actor): PosDevice {
            [$lockedShop, $lockedActor, $lockedDevice] = $this->lockDeviceForManagement(
                $context->shopId,
                $device->id,
                $actor->id
            );

            if ($lockedDevice->isRevoked()) {
                throw SyncException::deviceAlreadyRevoked($lockedDevice->device_code);
            }

            $trimmedReason = mb_substr(trim($reason), 0, 500);
            $revokedAt = now();

            $lockedDevice->update([
                'is_active' => false,
                'revoked_at' => $revokedAt,
                'revoked_by' => $lockedActor->id,
                'revocation_reason' => $trimmedReason,
                'processing_lock_owner' => null,
                'processing_lock_until' => null,
            ]);

            // F-P4-08: Reset any uncommitted in-flight 'processing' head operation back to 'waiting'
            // inside the canonical shops -> ... -> pos_devices -> sync_operations lock boundary
            // so mid-drain revocation fences any worker out cleanly without leaving status stuck in 'processing'.
            $resetOperationId = null;
            /** @var SyncOperation|null $inFlightHead */
            $inFlightHead = SyncOperation::query()
                ->where('shop_id', $lockedShop->id)
                ->where('device_id', $lockedDevice->id)
                ->where('sequence_number', (int) $lockedDevice->last_processed_sequence + 1)
                ->where('status', SyncOperationStatus::PROCESSING->value)
                ->whereNull('result_invoice_id')
                ->lockForUpdate()
                ->first();

            if ($inFlightHead !== null) {
                $inFlightHead->update([
                    'status' => SyncOperationStatus::WAITING,
                    'processing_lease_token' => null,
                    'processing_started_at' => null,
                ]);
                $resetOperationId = (int) $inFlightHead->id;
            }

            $this->auditLogger->log(
                action: 'sync.device.revoked',
                auditable: $lockedDevice,
                shopId: $lockedShop->id,
                branchId: $lockedDevice->branch_id,
                actor: $lockedActor,
                oldValues: ['is_active' => true],
                newValues: [
                    'is_active' => false,
                    'revoked_at' => $revokedAt->toIso8601String(),
                    'revoked_by' => (int) $lockedActor->id,
                    'revocation_reason' => $trimmedReason,
                    'reset_processing_operation_id' => $resetOperationId,
                ],
            );

            return $lockedDevice->fresh(['branch', 'registeredBy', 'revokedBy']);
        }, 5);
    }

    /**
     * Reactivate a previously revoked POS device so queued operations resume draining (Q6).
     */
    public function activate(OperatingContext $context, PosDevice $device, User $actor): PosDevice
    {
        return DB::transaction(function () use ($context, $device, $actor): PosDevice {
            [$lockedShop, $lockedActor, $lockedDevice] = $this->lockDeviceForManagement(
                $context->shopId,
                $device->id,
                $actor->id
            );

            if (! $lockedDevice->isRevoked()) {
                throw SyncException::deviceAlreadyActive($lockedDevice->device_code);
            }

            $oldReason = $lockedDevice->revocation_reason;

            $lockedDevice->update([
                'is_active' => true,
                'revoked_at' => null,
                'revoked_by' => null,
                'revocation_reason' => null,
            ]);

            $this->auditLogger->log(
                action: 'sync.device.activated',
                auditable: $lockedDevice,
                shopId: $lockedShop->id,
                branchId: $lockedDevice->branch_id,
                actor: $lockedActor,
                oldValues: [
                    'is_active' => false,
                    'revocation_reason' => $oldReason,
                ],
                newValues: [
                    'is_active' => true,
                ],
            );

            return $lockedDevice->fresh(['branch', 'registeredBy', 'revokedBy']);
        }, 5);
    }

    /**
     * @return array{0: Shop, 1: User, 2: ?Branch}
     */
    private function lockAndValidateLocationContext(int $shopId, bool $expectedHasBranches, ?int $branchId, int $actorId): array
    {
        /** @var Shop $lockedShop */
        $lockedShop = Shop::query()->with('settings')->lockForUpdate()->findOrFail($shopId);

        if (! $lockedShop->isOperational()) {
            throw TenantContextException::inactiveShop();
        }

        if ((bool) $lockedShop->has_branches !== $expectedHasBranches) {
            throw InventoryException::invalidBranchForOperation(
                'Operating branch configuration changed. Please retry the request.'
            );
        }

        /** @var User|null $lockedActor */
        $lockedActor = User::query()
            ->where('shop_id', $lockedShop->id)
            ->where('id', $actorId)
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
            if ($branchId === null) {
                throw TenantContextException::branchSelectionRequired();
            }

            /** @var Branch|null $lockedBranch */
            $lockedBranch = Branch::query()
                ->where('shop_id', $lockedShop->id)
                ->where('id', $branchId)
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
        } elseif ($branchId !== null) {
            throw TenantContextException::branchNotAllowedForBranchlessShop();
        }

        return [$lockedShop, $lockedActor, $lockedBranch];
    }

    /**
     * @return array{0: Shop, 1: User, 2: PosDevice}
     */
    private function lockDeviceForManagement(int $shopId, int $deviceId, int $actorId): array
    {
        /** @var Shop $lockedShop */
        $lockedShop = Shop::query()->with('settings')->lockForUpdate()->findOrFail($shopId);

        if (! $lockedShop->isOperational()) {
            throw TenantContextException::inactiveShop();
        }

        /** @var User|null $lockedActor */
        $lockedActor = User::query()
            ->where('shop_id', $lockedShop->id)
            ->where('id', $actorId)
            ->lockForUpdate()
            ->first();

        if ($lockedActor === null || ! $lockedActor->isTenantUser()) {
            throw TenantContextException::missingTenantEmployee();
        }

        if (! $lockedActor->is_active) {
            throw new InactiveAccountException('Your user account is inactive.');
        }

        // Pre-resolve target branch_id so branches -> branch_user lock strictly BEFORE pos_devices (canonical order).
        $deviceBranchId = PosDevice::query()
            ->where('shop_id', $lockedShop->id)
            ->where('id', $deviceId)
            ->value('branch_id');

        if ($lockedShop->has_branches && $deviceBranchId !== null) {
            Branch::query()
                ->where('shop_id', $lockedShop->id)
                ->where('id', (int) $deviceBranchId)
                ->lockForUpdate()
                ->first();

            if (! $lockedActor->hasAllBranchesAccess()) {
                $hasAccess = BranchUser::query()
                    ->where('shop_id', $lockedShop->id)
                    ->where('branch_id', (int) $deviceBranchId)
                    ->where('user_id', $lockedActor->id)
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
            ->where('id', $deviceId)
            ->lockForUpdate()
            ->first();

        if ($lockedDevice === null) {
            throw SyncException::deviceNotFound();
        }

        return [$lockedShop, $lockedActor, $lockedDevice];
    }
}
