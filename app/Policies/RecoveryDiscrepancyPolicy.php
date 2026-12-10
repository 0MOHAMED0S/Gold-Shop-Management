<?php

namespace App\Policies;

use App\Enums\PermissionName;
use App\Models\RecoveryDiscrepancy;
use App\Models\User;

class RecoveryDiscrepancyPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isTenantUser()
            && (
                $user->can(PermissionName::RECOVERY_RECONCILE->value)
                || $user->can(PermissionName::RECOVERY_REVIEW_DISCREPANCIES->value)
            );
    }

    public function view(User $user, RecoveryDiscrepancy $discrepancy): bool
    {
        if (! $user->isTenantUser() || (int) $user->shop_id !== (int) $discrepancy->shop_id) {
            return false;
        }

        if (
            ! $user->can(PermissionName::RECOVERY_RECONCILE->value)
            && ! $user->can(PermissionName::RECOVERY_REVIEW_DISCREPANCIES->value)
        ) {
            return false;
        }

        return $this->hasBranchScope($user, $discrepancy->branch_id);
    }

    public function review(User $user, RecoveryDiscrepancy $discrepancy): bool
    {
        if (! $user->isTenantUser() || (int) $user->shop_id !== (int) $discrepancy->shop_id) {
            return false;
        }

        if (! $user->can(PermissionName::RECOVERY_REVIEW_DISCREPANCIES->value)) {
            return false;
        }

        return $this->hasBranchScope($user, $discrepancy->branch_id);
    }

    /**
     * DR-Q5: On branched shops, branch-restricted users may inspect/review ONLY discrepancies belonging to
     * their explicitly authorized branches (shop-wide branch_id=null discrepancies require all_branches_access).
     */
    private function hasBranchScope(User $user, ?int $branchId): bool
    {
        $shop = $user->shop;
        if ($shop === null || ! $shop->has_branches) {
            return true;
        }

        if ($user->hasAllBranchesAccess()) {
            return true;
        }

        if ($branchId === null) {
            return false;
        }

        return $user->hasBranchAccess($branchId);
    }
}
