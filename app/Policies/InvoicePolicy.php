<?php

namespace App\Policies;

use App\Enums\PermissionName;
use App\Models\Invoice;
use App\Models\User;

class InvoicePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isTenantUser() && $user->can(PermissionName::SALES_VIEW->value);
    }

    public function create(User $user): bool
    {
        return $user->isTenantUser() && $user->can(PermissionName::SALES_CREATE->value);
    }

    public function view(User $user, Invoice $invoice): bool
    {
        if (! $user->isTenantUser() || (int) $user->shop_id !== (int) $invoice->shop_id) {
            return false;
        }

        if (! $user->can(PermissionName::SALES_VIEW->value)) {
            return false;
        }

        return $invoice->branch_id === null
            || $user->hasAllBranchesAccess()
            || $user->hasBranchAccess((int) $invoice->branch_id);
    }
}
