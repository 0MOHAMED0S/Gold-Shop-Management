<?php

namespace App\Policies;

use App\Enums\PermissionName;
use App\Models\Shop;
use App\Models\User;

class ShopPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isPlatformAdmin()
            && $user->can(PermissionName::PLATFORM_SHOPS_VIEW_ANY->value);
    }

    public function view(User $user, Shop $shop): bool
    {
        if ($user->isPlatformAdmin()) {
            return $user->can(PermissionName::PLATFORM_SHOPS_VIEW->value);
        }

        return $user->isTenantUser()
            && (int) $user->shop_id === (int) $shop->id
            && $user->can(PermissionName::SHOPS_VIEW->value);
    }

    public function create(User $user): bool
    {
        return $user->isPlatformAdmin()
            && $user->can(PermissionName::PLATFORM_SHOPS_CREATE->value);
    }

    public function update(User $user, Shop $shop): bool
    {
        if ($user->isPlatformAdmin()) {
            return $user->can(PermissionName::PLATFORM_SHOPS_UPDATE->value);
        }

        return $user->isTenantUser()
            && (int) $user->shop_id === (int) $shop->id
            && $user->can(PermissionName::SHOPS_UPDATE->value);
    }

    public function updateSettings(User $user, Shop $shop): bool
    {
        return $user->isTenantUser()
            && (int) $user->shop_id === (int) $shop->id
            && $user->can(PermissionName::SHOPS_SETTINGS_UPDATE->value);
    }

    public function transferOwnership(User $user, Shop $shop): bool
    {
        if ($user->isPlatformAdmin()) {
            return $user->can(PermissionName::PLATFORM_SHOPS_TRANSFER_OWNERSHIP->value);
        }

        return $user->isTenantUser()
            && (int) $user->shop_id === (int) $shop->id
            && $user->can(PermissionName::SHOPS_TRANSFER_OWNERSHIP->value);
    }
}
