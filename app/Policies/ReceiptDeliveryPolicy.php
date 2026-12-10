<?php

namespace App\Policies;

use App\Enums\PermissionName;
use App\Models\ReceiptDelivery;
use App\Models\User;

class ReceiptDeliveryPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isTenantUser() && $user->can(PermissionName::SYNC_VIEW->value);
    }

    public function view(User $user, ReceiptDelivery $delivery): bool
    {
        if (! $user->isTenantUser() || (int) $user->shop_id !== (int) $delivery->shop_id) {
            return false;
        }

        if (! $user->can(PermissionName::SYNC_VIEW->value)) {
            return false;
        }

        return $this->hasBranchScope($user, $delivery->branch_id);
    }

    public function retry(User $user, ReceiptDelivery $delivery): bool
    {
        if (! $user->isTenantUser() || (int) $user->shop_id !== (int) $delivery->shop_id) {
            return false;
        }

        if (! $user->can(PermissionName::RECEIPTS_RETRY->value)) {
            return false;
        }

        return $this->hasBranchScope($user, $delivery->branch_id);
    }

    private function hasBranchScope(User $user, ?int $branchId): bool
    {
        return $branchId === null
            || $user->hasAllBranchesAccess()
            || $user->hasBranchAccess($branchId);
    }
}
