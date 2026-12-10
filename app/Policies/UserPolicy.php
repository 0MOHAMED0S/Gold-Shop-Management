<?php

namespace App\Policies;

use App\Enums\PermissionName;
use App\Models\User;

class UserPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->isTenantUser()
            && $actor->can(PermissionName::USERS_VIEW->value);
    }

    public function view(User $actor, User $target): bool
    {
        return $actor->isTenantUser()
            && $target->isTenantUser()
            && (int) $actor->shop_id === (int) $target->shop_id
            && $actor->can(PermissionName::USERS_VIEW->value);
    }

    public function create(User $actor): bool
    {
        return $actor->isTenantUser()
            && $actor->can(PermissionName::USERS_CREATE->value);
    }

    public function update(User $actor, User $target): bool
    {
        return $actor->isTenantUser()
            && $target->isTenantUser()
            && (int) $actor->shop_id === (int) $target->shop_id
            && $actor->can(PermissionName::USERS_UPDATE->value);
    }

    public function assignBranches(User $actor, User $target): bool
    {
        return $actor->isTenantUser()
            && $target->isTenantUser()
            && (int) $actor->shop_id === (int) $target->shop_id
            && $actor->can(PermissionName::USERS_ASSIGN_BRANCHES->value);
    }

    public function assignRoles(User $actor, User $target): bool
    {
        return $actor->isTenantUser()
            && $target->isTenantUser()
            && (int) $actor->shop_id === (int) $target->shop_id
            && $actor->can(PermissionName::USERS_ASSIGN_ROLES->value);
    }
}
