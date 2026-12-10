<?php

namespace App\Policies;

use App\Enums\PermissionName;
use App\Models\MerchantSettlement;
use App\Models\User;
use App\Support\Ledger\LedgerBranchProvenance;

class MerchantSettlementPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isTenantUser() && $user->can(PermissionName::LEDGER_VIEW->value);
    }

    public function view(User $user, MerchantSettlement $settlement): bool
    {
        if (! $user->isTenantUser()
            || (int) $user->shop_id !== (int) $settlement->shop_id
            || ! $user->can(PermissionName::LEDGER_VIEW->value)) {
            return false;
        }

        return $this->hasBranchAccessToSettlementItems($user, $settlement);
    }

    public function reverse(User $user, MerchantSettlement $settlement): bool
    {
        if (! $user->isTenantUser()
            || (int) $user->shop_id !== (int) $settlement->shop_id
            || ! $user->can(PermissionName::LEDGER_REVERSE->value)) {
            return false;
        }

        return $this->hasBranchAccessToSettlementItems($user, $settlement);
    }

    /**
     * Branch-restricted users cannot view or reverse settlements tied to consignment items from unauthorized branches (F-P3-04, F-P3-10).
     */
    private function hasBranchAccessToSettlementItems(User $user, MerchantSettlement $settlement): bool
    {
        $settlement->loadMissing('shop');

        return LedgerBranchProvenance::userCanAccessBranches(
            user: $user,
            shopHasBranches: (bool) ($settlement->shop?->has_branches ?? false),
            requiredBranchIds: LedgerBranchProvenance::resolveSettlementBranchIds(
                (int) $settlement->shop_id,
                (int) $settlement->id
            ),
        );
    }
}
