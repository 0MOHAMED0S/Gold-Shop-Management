<?php

namespace App\Policies;

use App\Enums\PermissionName;
use App\Models\JournalEntry;
use App\Models\User;
use App\Support\Ledger\LedgerBranchProvenance;

class JournalEntryPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isTenantUser() && $user->can(PermissionName::LEDGER_VIEW->value);
    }

    public function view(User $user, JournalEntry $entry): bool
    {
        if (! $user->isTenantUser() || (int) $user->shop_id !== (int) $entry->shop_id) {
            return false;
        }

        if (! $user->can(PermissionName::LEDGER_VIEW->value)) {
            return false;
        }

        $entry->loadMissing('shop');

        return LedgerBranchProvenance::userCanAccessBranches(
            user: $user,
            shopHasBranches: (bool) ($entry->shop?->has_branches ?? false),
            requiredBranchIds: LedgerBranchProvenance::resolveJournalEntryBranchIds($entry),
        );
    }

    public function create(User $user): bool
    {
        return $user->isTenantUser() && $user->can(PermissionName::LEDGER_POST->value);
    }

    public function reverse(User $user, JournalEntry $entry): bool
    {
        if (! $user->isTenantUser() || (int) $user->shop_id !== (int) $entry->shop_id) {
            return false;
        }

        if (! $user->can(PermissionName::LEDGER_REVERSE->value)) {
            return false;
        }

        $entry->loadMissing('shop');

        return LedgerBranchProvenance::userCanAccessBranches(
            user: $user,
            shopHasBranches: (bool) ($entry->shop?->has_branches ?? false),
            requiredBranchIds: LedgerBranchProvenance::resolveJournalEntryBranchIds($entry),
        );
    }
}
