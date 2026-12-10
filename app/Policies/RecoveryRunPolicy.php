<?php

namespace App\Policies;

use App\Enums\PermissionName;
use App\Models\RecoveryRun;
use App\Models\User;

class RecoveryRunPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isTenantUser()
            && (
                $user->can(PermissionName::RECOVERY_RECONCILE->value)
                || $user->can(PermissionName::RECOVERY_EXECUTE->value)
            );
    }

    public function view(User $user, RecoveryRun $recoveryRun): bool
    {
        if (! $user->isTenantUser() || (int) $user->shop_id !== (int) $recoveryRun->shop_id) {
            return false;
        }

        return $user->can(PermissionName::RECOVERY_RECONCILE->value)
            || $user->can(PermissionName::RECOVERY_EXECUTE->value);
    }

    public function execute(User $user): bool
    {
        if (! $user->isTenantUser() || ! $user->can(PermissionName::RECOVERY_EXECUTE->value)) {
            return false;
        }

        return $this->hasShopWideAccessIfBranched($user);
    }

    public function resume(User $user, RecoveryRun $recoveryRun): bool
    {
        if (! $user->isTenantUser() || (int) $user->shop_id !== (int) $recoveryRun->shop_id) {
            return false;
        }

        if (! $user->can(PermissionName::RECOVERY_EXECUTE->value)) {
            return false;
        }

        return $this->hasShopWideAccessIfBranched($user);
    }

    public function reconcile(User $user): bool
    {
        return $user->isTenantUser()
            && $user->can(PermissionName::RECOVERY_RECONCILE->value);
    }

    private function hasShopWideAccessIfBranched(User $user): bool
    {
        $shop = $user->shop;
        if ($shop === null || ! $shop->has_branches) {
            return true;
        }

        return $user->hasAllBranchesAccess();
    }
}
