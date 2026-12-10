<?php

namespace App\Policies;

use App\Enums\PermissionName;
use App\Models\BranchTransfer;
use App\Models\User;

class BranchTransferPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isTenantUser() && $user->can(PermissionName::INVENTORY_VIEW->value);
    }

    public function view(User $user, BranchTransfer $transfer): bool
    {
        if (! $user->isTenantUser() || (int) $user->shop_id !== (int) $transfer->shop_id) {
            return false;
        }

        if (! $user->can(PermissionName::INVENTORY_VIEW->value)) {
            return false;
        }

        return $user->hasAllBranchesAccess()
            || $user->hasBranchAccess((int) $transfer->from_branch_id)
            || $user->hasBranchAccess((int) $transfer->to_branch_id);
    }

    public function create(User $user): bool
    {
        return $user->isTenantUser() && $user->can(PermissionName::TRANSFERS_CREATE->value);
    }

    public function accept(User $user, BranchTransfer $transfer): bool
    {
        if (! $user->isTenantUser() || (int) $user->shop_id !== (int) $transfer->shop_id) {
            return false;
        }

        if (! $user->can(PermissionName::TRANSFERS_ACCEPT->value)) {
            return false;
        }

        return $user->hasAllBranchesAccess() || $user->hasBranchAccess((int) $transfer->to_branch_id);
    }

    public function cancel(User $user, BranchTransfer $transfer): bool
    {
        if (! $user->isTenantUser() || (int) $user->shop_id !== (int) $transfer->shop_id) {
            return false;
        }

        if (! $user->can(PermissionName::TRANSFERS_CANCEL->value)) {
            return false;
        }

        return $user->hasAllBranchesAccess() || $user->hasBranchAccess((int) $transfer->from_branch_id);
    }
}
