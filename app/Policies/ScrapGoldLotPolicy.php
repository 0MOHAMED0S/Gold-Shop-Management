<?php

namespace App\Policies;

use App\Enums\PermissionName;
use App\Models\ScrapGoldLot;
use App\Models\User;

class ScrapGoldLotPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isTenantUser() && $user->can(PermissionName::INVENTORY_VIEW->value);
    }

    public function view(User $user, ScrapGoldLot $lot): bool
    {
        if (! $user->isTenantUser() || (int) $user->shop_id !== (int) $lot->shop_id) {
            return false;
        }

        if (! $user->can(PermissionName::INVENTORY_VIEW->value)) {
            return false;
        }

        return $lot->branch_id === null
            || $user->hasAllBranchesAccess()
            || $user->hasBranchAccess((int) $lot->branch_id);
    }

    public function create(User $user): bool
    {
        return $user->isTenantUser() && $user->can(PermissionName::INVENTORY_MANAGE->value);
    }

    public function dispatchToWorkshop(User $user, ScrapGoldLot $lot): bool
    {
        if (! $user->isTenantUser() || (int) $user->shop_id !== (int) $lot->shop_id) {
            return false;
        }

        if (! $user->can(PermissionName::WORKSHOP_MANAGE->value)) {
            return false;
        }

        return $lot->branch_id === null
            || $user->hasAllBranchesAccess()
            || $user->hasBranchAccess((int) $lot->branch_id);
    }
}
