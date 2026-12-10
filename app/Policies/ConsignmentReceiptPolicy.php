<?php

namespace App\Policies;

use App\Enums\PermissionName;
use App\Models\ConsignmentReceipt;
use App\Models\User;

class ConsignmentReceiptPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isTenantUser() && $user->can(PermissionName::INVENTORY_VIEW->value);
    }

    public function create(User $user): bool
    {
        return $user->isTenantUser() && $user->can(PermissionName::CONSIGNMENT_MANAGE->value);
    }

    public function view(User $user, ConsignmentReceipt $receipt): bool
    {
        if (! $user->isTenantUser() || (int) $user->shop_id !== (int) $receipt->shop_id) {
            return false;
        }

        if (! $user->can(PermissionName::INVENTORY_VIEW->value)) {
            return false;
        }

        return $receipt->branch_id === null
            || $user->hasAllBranchesAccess()
            || $user->hasBranchAccess((int) $receipt->branch_id);
    }
}
