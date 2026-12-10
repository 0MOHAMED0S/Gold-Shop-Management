<?php

namespace App\Policies;

use App\Enums\PermissionName;
use App\Models\Branch;
use App\Models\User;

class BranchPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isTenantUser()
            && $user->can(PermissionName::BRANCHES_VIEW->value);
    }

    public function view(User $user, Branch $branch): bool
    {
        if (! $user->isTenantUser() || (int) $user->shop_id !== (int) $branch->shop_id) {
            return false;
        }

        if (! $user->can(PermissionName::BRANCHES_VIEW->value)) {
            return false;
        }

        return $user->hasAllBranchesAccess() || $user->hasBranchAccess((int) $branch->id);
    }

    public function create(User $user): bool
    {
        return $user->isTenantUser()
            && $user->can(PermissionName::BRANCHES_CREATE->value);
    }

    public function update(User $user, Branch $branch): bool
    {
        if (! $user->isTenantUser() || (int) $user->shop_id !== (int) $branch->shop_id) {
            return false;
        }

        if (! $user->can(PermissionName::BRANCHES_UPDATE->value)) {
            return false;
        }

        return $user->hasAllBranchesAccess() || $user->hasBranchAccess((int) $branch->id);
    }
}
