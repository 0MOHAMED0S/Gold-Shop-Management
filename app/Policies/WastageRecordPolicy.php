<?php

namespace App\Policies;

use App\Enums\PermissionName;
use App\Models\User;
use App\Models\WastageRecord;

class WastageRecordPolicy
{
    public function approve(User $user, WastageRecord $wastage): bool
    {
        if (! $user->isTenantUser() || (int) $user->shop_id !== (int) $wastage->shop_id) {
            return false;
        }

        if (! $user->can(PermissionName::WORKSHOP_APPROVE_WASTAGE->value)) {
            return false;
        }

        return $wastage->branch_id === null
            || $user->hasAllBranchesAccess()
            || $user->hasBranchAccess((int) $wastage->branch_id);
    }
}
