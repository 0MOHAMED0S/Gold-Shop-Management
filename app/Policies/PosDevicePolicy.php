<?php

namespace App\Policies;

use App\Enums\PermissionName;
use App\Models\PosDevice;
use App\Models\User;

class PosDevicePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isTenantUser() && $user->can(PermissionName::SYNC_VIEW->value);
    }

    public function view(User $user, PosDevice $device): bool
    {
        if (! $user->isTenantUser() || (int) $user->shop_id !== (int) $device->shop_id) {
            return false;
        }

        if (! $user->can(PermissionName::SYNC_VIEW->value)) {
            return false;
        }

        return $this->hasBranchScope($user, $device->branch_id);
    }

    public function create(User $user): bool
    {
        return $user->isTenantUser() && $user->can(PermissionName::SYNC_DEVICES_MANAGE->value);
    }

    public function manage(User $user, PosDevice $device): bool
    {
        if (! $user->isTenantUser() || (int) $user->shop_id !== (int) $device->shop_id) {
            return false;
        }

        if (! $user->can(PermissionName::SYNC_DEVICES_MANAGE->value)) {
            return false;
        }

        return $this->hasBranchScope($user, $device->branch_id);
    }

    private function hasBranchScope(User $user, ?int $branchId): bool
    {
        return $branchId === null
            || $user->hasAllBranchesAccess()
            || $user->hasBranchAccess($branchId);
    }
}
