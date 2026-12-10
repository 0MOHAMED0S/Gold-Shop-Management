<?php

namespace App\Policies;

use App\Enums\PermissionName;
use App\Models\BusinessPeriod;
use App\Models\User;

class BusinessPeriodPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isTenantUser() && $user->can(PermissionName::LEDGER_VIEW->value);
    }

    public function view(User $user, BusinessPeriod $period): bool
    {
        return $user->isTenantUser()
            && (int) $user->shop_id === (int) $period->shop_id
            && $user->can(PermissionName::LEDGER_VIEW->value);
    }

    public function create(User $user): bool
    {
        return $user->isTenantUser() && $user->can(PermissionName::PERIOD_CLOSE->value);
    }

    public function close(User $user, BusinessPeriod $period): bool
    {
        return $user->isTenantUser()
            && (int) $user->shop_id === (int) $period->shop_id
            && $user->can(PermissionName::PERIOD_CLOSE->value);
    }
}
