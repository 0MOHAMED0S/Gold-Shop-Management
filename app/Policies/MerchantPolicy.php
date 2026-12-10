<?php

namespace App\Policies;

use App\Enums\PermissionName;
use App\Models\Merchant;
use App\Models\User;

class MerchantPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isTenantUser() && $user->can(PermissionName::MERCHANTS_VIEW->value);
    }

    public function view(User $user, Merchant $merchant): bool
    {
        return $user->isTenantUser()
            && (int) $user->shop_id === (int) $merchant->shop_id
            && $user->can(PermissionName::MERCHANTS_VIEW->value);
    }

    public function create(User $user): bool
    {
        return $user->isTenantUser() && $user->can(PermissionName::MERCHANTS_MANAGE->value);
    }

    public function update(User $user, Merchant $merchant): bool
    {
        return $user->isTenantUser()
            && (int) $user->shop_id === (int) $merchant->shop_id
            && $user->can(PermissionName::MERCHANTS_MANAGE->value);
    }

    public function viewStatement(User $user, Merchant $merchant): bool
    {
        return $user->isTenantUser()
            && (int) $user->shop_id === (int) $merchant->shop_id
            && $user->can(PermissionName::LEDGER_VIEW->value);
    }

    public function postLedger(User $user, Merchant $merchant): bool
    {
        return $user->isTenantUser()
            && (int) $user->shop_id === (int) $merchant->shop_id
            && $user->can(PermissionName::LEDGER_POST->value);
    }
}
