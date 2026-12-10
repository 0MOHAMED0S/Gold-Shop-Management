<?php

namespace App\Policies;

use App\Enums\PermissionName;
use App\Models\User;
use App\Models\WorkshopOrder;

class WorkshopOrderPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isTenantUser() && $user->can(PermissionName::INVENTORY_VIEW->value);
    }

    public function view(User $user, WorkshopOrder $order): bool
    {
        if (! $user->isTenantUser() || (int) $user->shop_id !== (int) $order->shop_id) {
            return false;
        }

        if (! $user->can(PermissionName::INVENTORY_VIEW->value)) {
            return false;
        }

        return $order->branch_id === null
            || $user->hasAllBranchesAccess()
            || $user->hasBranchAccess((int) $order->branch_id);
    }

    public function dispatch(User $user): bool
    {
        return $user->isTenantUser() && $user->can(PermissionName::WORKSHOP_MANAGE->value);
    }

    public function receive(User $user, WorkshopOrder $order): bool
    {
        if (! $user->isTenantUser() || (int) $user->shop_id !== (int) $order->shop_id) {
            return false;
        }

        if (! $user->can(PermissionName::WORKSHOP_MANAGE->value)) {
            return false;
        }

        return $order->branch_id === null
            || $user->hasAllBranchesAccess()
            || $user->hasBranchAccess((int) $order->branch_id);
    }
}
