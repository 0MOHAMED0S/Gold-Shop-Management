<?php

namespace App\Support\Inventory;

use App\Enums\InventoryLocationType;
use App\Models\GoldItem;
use App\Models\User;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Http\Request;

final class GoldItemVisibility
{
    private const REQUEST_BRANCH_IDS_ATTR = '_inventory_authorized_branch_ids';

    /**
     * Determine whether the authenticated user is authorized to inspect the live mutable state
     * (current branch, custody location, live status, active transfer linkage, commercial fields)
     * of the given GoldItem.
     */
    public static function canViewCurrentState(?User $user, GoldItem $item, ?Request $request = null): bool
    {
        if ($user === null || ! $user->isTenantUser() || (int) $user->shop_id !== (int) $item->shop_id) {
            return false;
        }

        $hasBranches = self::resolveHasBranches($item);
        if (! $hasBranches) {
            return true;
        }

        if ($user->hasAllBranchesAccess()) {
            return true;
        }

        $authorizedBranchIds = self::resolveAuthorizedBranchIds($user, (int) $item->shop_id, $request);

        if ($item->branch_id !== null) {
            return in_array((int) $item->branch_id, $authorizedBranchIds, true);
        }

        if ($item->location_type === InventoryLocationType::IN_TRANSIT && $item->in_transit_transfer_id !== null) {
            $transfer = $item->relationLoaded('inTransitTransfer')
                ? $item->inTransitTransfer
                : $item->inTransitTransfer()->first(['id', 'shop_id', 'from_branch_id', 'to_branch_id']);

            if ($transfer === null || (int) $transfer->shop_id !== (int) $item->shop_id) {
                return false;
            }

            return in_array((int) $transfer->from_branch_id, $authorizedBranchIds, true)
                || in_array((int) $transfer->to_branch_id, $authorizedBranchIds, true);
        }

        return false;
    }

    /**
     * Immutable historical/originating fields safe to expose when a user is authorized to view
     * an originating historical document (workshop order, consignment receipt, or past transfer)
     * but is NOT authorized to inspect the item's current downstream branch/custody state.
     *
     * @return array<string, mixed>
     */
    public static function historicalAttributes(GoldItem $item): array
    {
        return [
            'id' => $item->id,
            'uuid' => $item->uuid,
            'shop_id' => $item->shop_id,
            'code' => $item->code,
            'name' => $item->name,
            'karat' => $item->karat,
            'weight_mg' => $item->weight_mg,
            'ownership_type' => $item->ownership_type->value,
            'source_scrap_lot_id' => $item->source_scrap_lot_id,
            'workshop_order_id' => $item->workshop_order_id,
            'workshop_receipt_id' => $item->workshop_receipt_id,
            'consignment_receipt_id' => $item->consignment_receipt_id,
            'merchant_id' => $item->merchant_id,
            'merchant_code' => $item->merchant_code,
            'merchant_name' => $item->merchant_name,
            'created_by' => $item->created_by,
            'created_at' => $item->created_at?->toIso8601String(),
            'current_state_redacted' => true,
        ];
    }

    private static function resolveHasBranches(GoldItem $item): bool
    {
        if (app()->bound(OperatingContext::class)) {
            /** @var OperatingContext $context */
            $context = app(OperatingContext::class);
            if ($context->shopId === (int) $item->shop_id) {
                return $context->hasBranches;
            }
        }

        return (bool) ($item->shop?->has_branches ?? false);
    }

    /**
     * @return list<int>
     */
    private static function resolveAuthorizedBranchIds(User $user, int $shopId, ?Request $request): array
    {
        $cacheKey = self::REQUEST_BRANCH_IDS_ATTR.':'.$user->id.':'.$shopId;
        if ($request !== null && $request->attributes->has($cacheKey)) {
            /** @var list<int> $cached */
            $cached = $request->attributes->get($cacheKey);

            return $cached;
        }

        $branchIds = array_values(array_map(
            'intval',
            $user->activeBranches()
                ->wherePivot('shop_id', $shopId)
                ->pluck('branches.id')
                ->all()
        ));

        if ($request !== null) {
            $request->attributes->set($cacheKey, $branchIds);
        }

        return $branchIds;
    }
}
