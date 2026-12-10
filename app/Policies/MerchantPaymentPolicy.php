<?php

namespace App\Policies;

use App\Enums\PermissionName;
use App\Models\MerchantPayment;
use App\Models\User;
use App\Support\Ledger\LedgerBranchProvenance;

class MerchantPaymentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isTenantUser() && $user->can(PermissionName::LEDGER_VIEW->value);
    }

    public function view(User $user, MerchantPayment $payment): bool
    {
        if (! $user->isTenantUser() || (int) $user->shop_id !== (int) $payment->shop_id) {
            return false;
        }

        if (! $user->can(PermissionName::LEDGER_VIEW->value)) {
            return false;
        }

        $payment->loadMissing('shop');

        return LedgerBranchProvenance::userCanAccessBranches(
            user: $user,
            shopHasBranches: (bool) ($payment->shop?->has_branches ?? false),
            requiredBranchIds: LedgerBranchProvenance::resolvePaymentBranchIds($payment),
        );
    }

    public function reverse(User $user, MerchantPayment $payment): bool
    {
        if (! $user->isTenantUser() || (int) $user->shop_id !== (int) $payment->shop_id) {
            return false;
        }

        if (! $user->can(PermissionName::LEDGER_REVERSE->value)) {
            return false;
        }

        $payment->loadMissing('shop');

        return LedgerBranchProvenance::userCanAccessBranches(
            user: $user,
            shopHasBranches: (bool) ($payment->shop?->has_branches ?? false),
            requiredBranchIds: LedgerBranchProvenance::resolvePaymentBranchIds($payment),
        );
    }
}
