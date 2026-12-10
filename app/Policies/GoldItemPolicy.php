<?php

namespace App\Policies;

use App\Enums\InventoryLocationType;
use App\Enums\PermissionName;
use App\Models\GoldItem;
use App\Models\User;

class GoldItemPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isTenantUser() && $user->can(PermissionName::INVENTORY_VIEW->value);
    }

    public function view(User $user, GoldItem $item): bool
    {
        if (! $user->isTenantUser() || (int) $user->shop_id !== (int) $item->shop_id) {
            return false;
        }

        if (! $user->can(PermissionName::INVENTORY_VIEW->value)) {
            return false;
        }

        if ($user->hasAllBranchesAccess()) {
            return true;
        }

        if ($item->branch_id !== null) {
            return $user->hasBranchAccess((int) $item->branch_id);
        }

        if ($item->location_type === InventoryLocationType::IN_TRANSIT && $item->inTransitTransfer !== null) {
            return $user->hasBranchAccess((int) $item->inTransitTransfer->from_branch_id)
                || $user->hasBranchAccess((int) $item->inTransitTransfer->to_branch_id);
        }

        return ! $item->shop->has_branches;
    }

    public function viewReconciliation(User $user): bool
    {
        return $user->isTenantUser() && (
            $user->can(PermissionName::INVENTORY_VIEW->value)
            || $user->can(PermissionName::RECOVERY_RECONCILE->value)
        );
    }
}
