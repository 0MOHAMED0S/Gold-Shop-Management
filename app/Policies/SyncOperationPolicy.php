<?php

namespace App\Policies;

use App\Enums\PermissionName;
use App\Models\SyncOperation;
use App\Models\User;

class SyncOperationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isTenantUser() && $this->canInspectOperations($user);
    }

    public function view(User $user, SyncOperation $operation): bool
    {
        if (! $user->isTenantUser() || (int) $user->shop_id !== (int) $operation->shop_id) {
            return false;
        }

        if (! $this->canInspectOperations($user)) {
            return false;
        }

        return $this->hasBranchScope($user, $operation->branch_id);
    }

    public function submit(User $user): bool
    {
        return $user->isTenantUser() && $user->can(PermissionName::SYNC_SUBMIT->value);
    }

    public function resolvePeriod(User $user, SyncOperation $operation): bool
    {
        if (! $user->isTenantUser() || (int) $user->shop_id !== (int) $operation->shop_id) {
            return false;
        }

        if (! $user->can(PermissionName::PERIOD_CLOSE->value)) {
            return false;
        }

        return $this->hasBranchScope($user, $operation->branch_id);
    }

    public function resolveTreasury(User $user, SyncOperation $operation): bool
    {
        if (! $user->isTenantUser() || (int) $user->shop_id !== (int) $operation->shop_id) {
            return false;
        }

        if (! $user->can(PermissionName::TREASURY_MANAGE->value)) {
            return false;
        }

        return $this->hasBranchScope($user, $operation->branch_id);
    }

    /**
     * Least-privilege sync operation read visibility (F-P4-03):
     * Grants read-only operation inspection to sync.view holders AND users authorized to resolve
     * held operations (period.close or treasury.manage) without granting device/receipt/submit permissions.
     */
    private function canInspectOperations(User $user): bool
    {
        return $user->can(PermissionName::SYNC_VIEW->value)
            || $user->can(PermissionName::PERIOD_CLOSE->value)
            || $user->can(PermissionName::TREASURY_MANAGE->value);
    }

    private function hasBranchScope(User $user, ?int $branchId): bool
    {
        return $branchId === null
            || $user->hasAllBranchesAccess()
            || $user->hasBranchAccess($branchId);
    }
}
