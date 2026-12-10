<?php

namespace App\Policies;

use App\Enums\PermissionName;
use App\Models\MerchantPurchase;
use App\Models\User;

class MerchantPurchasePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isTenantUser() && $user->can(PermissionName::LEDGER_VIEW->value);
    }

    public function view(User $user, MerchantPurchase $purchase): bool
    {
        return $user->isTenantUser()
            && (int) $user->shop_id === (int) $purchase->shop_id
            && $user->can(PermissionName::LEDGER_VIEW->value);
    }

    public function reverse(User $user, MerchantPurchase $purchase): bool
    {
        return $user->isTenantUser()
            && (int) $user->shop_id === (int) $purchase->shop_id
            && $user->can(PermissionName::LEDGER_REVERSE->value);
    }
}
