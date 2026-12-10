<?php

namespace App\Policies;

use App\Enums\PermissionName;
use App\Models\AuditLog;
use App\Models\User;

class AuditLogPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isTenantUser()
            && $user->can(PermissionName::AUDIT_LOGS_VIEW->value);
    }

    public function view(User $user, AuditLog $auditLog): bool
    {
        if (! $user->isTenantUser() || (int) $user->shop_id !== (int) $auditLog->shop_id) {
            return false;
        }

        if (! $user->can(PermissionName::AUDIT_LOGS_VIEW->value)) {
            return false;
        }

        if ($user->hasAllBranchesAccess()) {
            return true;
        }

        return $auditLog->branch_id !== null
            && $user->hasBranchAccess((int) $auditLog->branch_id);
    }
}
