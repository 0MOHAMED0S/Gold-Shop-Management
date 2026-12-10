<?php

namespace App\Policies;

use App\Enums\PermissionName;
use App\Models\Treasury;
use App\Models\User;

class TreasuryPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isTenantUser() && $user->can(PermissionName::TREASURY_VIEW->value);
    }

    public function view(User $user, Treasury $treasury): bool
    {
        if (! $user->isTenantUser() || (int) $user->shop_id !== (int) $treasury->shop_id) {
            return false;
        }

        if (! $user->can(PermissionName::TREASURY_VIEW->value)) {
            return false;
        }

        return $treasury->branch_id === null
            || $user->hasAllBranchesAccess()
            || $user->hasBranchAccess((int) $treasury->branch_id);
    }
}
