<?php

namespace App\Services\Inventory;

use App\Enums\BranchTransferItemStatus;
use App\Enums\BranchTransferStatus;
use App\Enums\GoldItemStatus;
use App\Enums\InventoryLocationType;
use App\Enums\InventoryMovementType;
use App\Enums\OwnershipType;
use App\Enums\ScrapLotStatus;
use App\Enums\WastageStatus;
use App\Enums\WorkshopOrderStatus;
use App\Enums\WorkshopReceiptStatus;
use App\Models\Branch;
use App\Models\BranchTransfer;
use App\Models\ConsignmentReceipt;
use App\Models\GoldItem;
use App\Models\InventoryMovement;
use App\Models\ScrapGoldLot;
use App\Models\User;
use App\Models\WastageRecord;
use App\Models\WorkshopOrder;
use App\Models\WorkshopReceipt;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Support\Collection;

class InventoryReconciliationService
{
    /**
     * Generate a comprehensive inventory reconciliation report with strict movement-anchored discrepancy detection.
     *
     * @return array<string, mixed>
     */
    public function generate(OperatingContext $context, User $actor): array
    {
        $shopId = $context->shopId;
        $hasAllBranchAccess = ! $context->hasBranches || $actor->hasAllBranchesAccess();
        $authorizedBranchIds = $hasAllBranchAccess
            ? null
            : array_values(array_map('intval', $actor->activeBranches()->wherePivot('shop_id', $shopId)->pluck('branches.id')->all()));

        $branches = Branch::query()
            ->where('shop_id', $shopId)
            ->when($authorizedBranchIds !== null, static fn ($q) => $q->whereIn('id', $authorizedBranchIds))
            ->orderBy('id')
            ->get(['id', 'code', 'name']);

        $scrapLots = ScrapGoldLot::query()->forShop($shopId)->get();
        $workshopOrders = WorkshopOrder::query()->forShop($shopId)->get();
        $workshopReceipts = WorkshopReceipt::query()->forShop($shopId)->get();
        $wastages = WastageRecord::query()->forShop($shopId)->get();
        $consignmentReceipts = ConsignmentReceipt::query()->forShop($shopId)->get();
        $items = GoldItem::query()->forShop($shopId)->get();
        $transfers = BranchTransfer::query()->forShop($shopId)->with(['items', 'receipts'])->get();
        $movements = InventoryMovement::query()->forShop($shopId)->orderBy('id')->get();

        // Filter scope for branch-restricted users (runs full branch-scoped validation without exposing other branches)
        if ($authorizedBranchIds !== null) {
            return $this->buildBranchScopedReport(
                context: $context,
                branches: $branches,
                scrapLots: $scrapLots,
                workshopOrders: $workshopOrders,
                workshopReceipts: $workshopReceipts,
                wastages: $wastages,
                consignmentReceipts: $consignmentReceipts,
                items: $items,
                transfers: $transfers,
                movements: $movements,
                authorizedBranchIds: $authorizedBranchIds,
            );
        }

        // Full shop reconciliation across ownership, locations, workshop, transit, pending approval, and wastage.
        $shopOwnedScrapLots = $scrapLots->where('ownership_type', OwnershipType::SHOP_OWNED);
        $scrapAvailableMg = (int) $shopOwnedScrapLots->sum('available_weight_mg');
        $inWorkshopMg = (int) $shopOwnedScrapLots->sum('in_workshop_weight_mg');

        $shopOwnedItems = $items->where('ownership_type', OwnershipType::SHOP_OWNED);
        $consignmentItems = $items->where('ownership_type', OwnershipType::CONSIGNMENT);

        $availableShopOwnedMg = (int) $shopOwnedItems->where('status', GoldItemStatus::AVAILABLE)->sum('weight_mg');
        $pendingApprovalItemsMg = (int) $shopOwnedItems->where('status', GoldItemStatus::PENDING_APPROVAL)->sum('weight_mg');
        $inTransitShopOwnedMg = (int) $shopOwnedItems->where('status', GoldItemStatus::IN_TRANSIT)->sum('weight_mg');

        $pendingWastageMg = (int) $wastages->where('status', WastageStatus::PENDING_APPROVAL)->sum('wastage_mg');
        $approvedWastageMg = (int) $wastages
            ->filter(static fn (WastageRecord $w): bool => $w->status->isApproved())
            ->sum('wastage_mg');

        $availableConsignmentMg = (int) $consignmentItems->where('status', GoldItemStatus::AVAILABLE)->sum('weight_mg');
        $inTransitConsignmentMg = (int) $consignmentItems->where('status', GoldItemStatus::IN_TRANSIT)->sum('weight_mg');

        // Movement-derived ledger conservation (never trust mutable gold_items.status alone for outflow deductions)
        $movementScrapReceivedMg = (int) $movements
            ->where('movement_type', InventoryMovementType::SCRAP_RECEIVED)
            ->sum('weight_mg');
        $movementApprovedWastageMg = (int) $movements
            ->where('movement_type', InventoryMovementType::WORKSHOP_WASTAGE)
            ->sum('weight_mg');
        $movementShopOwnedOutflowMg = (int) $movements
            ->where('ownership_type', OwnershipType::SHOP_OWNED)
            ->filter(static fn (InventoryMovement $m): bool => $m->movement_type->isItemOutflow())
            ->sum('weight_mg');
        $movementShopOwnedSoldMg = (int) $movements
            ->where('ownership_type', OwnershipType::SHOP_OWNED)
            ->where('movement_type', InventoryMovementType::SALE)
            ->sum('weight_mg');
        $movementShopOwnedMeltedMg = (int) $movements
            ->where('ownership_type', OwnershipType::SHOP_OWNED)
            ->where('movement_type', InventoryMovementType::ITEM_MELTED_SCRAP)
            ->sum('weight_mg');

        $movementConsignmentReceivedMg = (int) $movements
            ->where('movement_type', InventoryMovementType::CONSIGNMENT_RECEIVED)
            ->sum('weight_mg');
        $movementConsignmentOutflowMg = (int) $movements
            ->where('ownership_type', OwnershipType::CONSIGNMENT)
            ->filter(static fn (InventoryMovement $m): bool => $m->movement_type->isItemOutflow())
            ->sum('weight_mg');
        $movementConsignmentSoldMg = (int) $movements
            ->where('ownership_type', OwnershipType::CONSIGNMENT)
            ->where('movement_type', InventoryMovementType::SALE)
            ->sum('weight_mg');
        $movementConsignmentReturnedMg = (int) $movements
            ->where('ownership_type', OwnershipType::CONSIGNMENT)
            ->where('movement_type', InventoryMovementType::CONSIGNMENT_RETURNED)
            ->sum('weight_mg');

        $expectedShopOwnedLiveMg = $movementScrapReceivedMg - $movementApprovedWastageMg - $movementShopOwnedOutflowMg;
        $actualShopOwnedLiveMg = $scrapAvailableMg + $inWorkshopMg + $pendingApprovalItemsMg + $pendingWastageMg + $availableShopOwnedMg + $inTransitShopOwnedMg;
        $shopOwnedTotalWithoutPendingWastageMg = $scrapAvailableMg + $inWorkshopMg + $pendingApprovalItemsMg + $availableShopOwnedMg + $inTransitShopOwnedMg;

        $expectedConsignmentLiveMg = $movementConsignmentReceivedMg - $movementConsignmentOutflowMg;
        $actualConsignmentLiveMg = $availableConsignmentMg + $inTransitConsignmentMg;

        $discrepancies = $this->detectFullShopDiscrepancies(
            hasBranches: $context->hasBranches,
            expectedShopOwnedLiveMg: $expectedShopOwnedLiveMg,
            actualShopOwnedLiveMg: $actualShopOwnedLiveMg,
            expectedConsignmentLiveMg: $expectedConsignmentLiveMg,
            actualConsignmentLiveMg: $actualConsignmentLiveMg,
            approvedWastageRecordMg: $approvedWastageMg,
            movementApprovedWastageMg: $movementApprovedWastageMg,
            scrapLots: $scrapLots,
            workshopOrders: $workshopOrders,
            workshopReceipts: $workshopReceipts,
            wastages: $wastages,
            consignmentReceipts: $consignmentReceipts,
            items: $items,
            transfers: $transfers,
            movements: $movements,
        );

        $locationBreakdown = $this->buildLocationBreakdown($context, $branches, $shopOwnedScrapLots, $items);

        return [
            'scope' => 'shop',
            'shop_id' => $shopId,
            'has_branches' => $context->hasBranches,
            'is_balanced' => $discrepancies === [],
            'discrepancies' => $discrepancies,
            'shop_owned' => [
                'initial_scrap_received_mg' => $movementScrapReceivedMg,
                'scrap_available_mg' => $scrapAvailableMg,
                'in_workshop_mg' => $inWorkshopMg,
                'pending_approval_items_mg' => $pendingApprovalItemsMg,
                'pending_wastage_mg' => $pendingWastageMg,
                'available_in_locations_mg' => $availableShopOwnedMg,
                'in_transit_mg' => $inTransitShopOwnedMg,
                'approved_wastage_mg' => $approvedWastageMg,
                'sold_mg' => $movementShopOwnedSoldMg,
                'melted_scrap_mg' => $movementShopOwnedMeltedMg,
                'total_shop_owned_gold_mg' => $shopOwnedTotalWithoutPendingWastageMg,
                'expected_conserved_gold_mg' => $expectedShopOwnedLiveMg,
                'actual_conserved_gold_mg' => $actualShopOwnedLiveMg,
                'discrepancy_mg' => $actualShopOwnedLiveMg - $expectedShopOwnedLiveMg,
            ],
            'consignment' => [
                'total_received_mg' => $movementConsignmentReceivedMg,
                'available_in_locations_mg' => $availableConsignmentMg,
                'in_transit_mg' => $inTransitConsignmentMg,
                'sold_mg' => $movementConsignmentSoldMg,
                'returned_to_merchant_mg' => $movementConsignmentReturnedMg,
                'total_consigned_gold_mg' => $actualConsignmentLiveMg,
                'expected_conserved_consignment_mg' => $expectedConsignmentLiveMg,
                'discrepancy_mg' => $actualConsignmentLiveMg - $expectedConsignmentLiveMg,
            ],
            'physical_display' => [
                'total_available_display_mg' => $availableShopOwnedMg + $availableConsignmentMg,
                'by_location' => $locationBreakdown,
            ],
            'movement_audit_trail' => $movements->map(static fn (InventoryMovement $m): array => [
                'id' => $m->id,
                'movement_type' => $m->movement_type->value,
                'ownership_type' => $m->ownership_type->value,
                'karat' => $m->karat,
                'weight_mg' => $m->weight_mg,
                'gold_item_id' => $m->gold_item_id,
                'scrap_lot_id' => $m->scrap_lot_id,
                'from_location_type' => $m->from_location_type?->value,
                'from_branch_id' => $m->from_branch_id,
                'to_location_type' => $m->to_location_type?->value,
                'to_branch_id' => $m->to_branch_id,
                'source_type' => $m->source_type,
                'source_id' => $m->source_id,
                'created_at' => $m->created_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    /**
     * @param  Collection<int, Branch>  $branches
     * @param  Collection<int, ScrapGoldLot>  $scrapLots
     * @param  Collection<int, WorkshopOrder>  $workshopOrders
     * @param  Collection<int, WorkshopReceipt>  $workshopReceipts
     * @param  Collection<int, WastageRecord>  $wastages
     * @param  Collection<int, ConsignmentReceipt>  $consignmentReceipts
     * @param  Collection<int, GoldItem>  $items
     * @param  Collection<int, BranchTransfer>  $transfers
     * @param  Collection<int, InventoryMovement>  $movements
     * @param  list<int>  $authorizedBranchIds
     * @return array<string, mixed>
     */
    private function buildBranchScopedReport(
        OperatingContext $context,
        Collection $branches,
        Collection $scrapLots,
        Collection $workshopOrders,
        Collection $workshopReceipts,
        Collection $wastages,
        Collection $consignmentReceipts,
        Collection $items,
        Collection $transfers,
        Collection $movements,
        array $authorizedBranchIds,
    ): array {
        $scopedLots = $scrapLots->filter(
            static fn (ScrapGoldLot $lot): bool => $lot->branch_id !== null
                && in_array((int) $lot->branch_id, $authorizedBranchIds, true)
        );
        $scopedLotIds = $scopedLots->pluck('id')->all();

        $scopedOrders = $workshopOrders->filter(
            static fn (WorkshopOrder $order): bool => ($order->branch_id !== null && in_array((int) $order->branch_id, $authorizedBranchIds, true))
                || in_array((int) $order->scrap_lot_id, $scopedLotIds, true)
        );
        $scopedOrderIds = $scopedOrders->pluck('id')->all();

        $scopedReceipts = $workshopReceipts->filter(
            static fn (WorkshopReceipt $receipt): bool => ($receipt->branch_id !== null && in_array((int) $receipt->branch_id, $authorizedBranchIds, true))
                || in_array((int) $receipt->workshop_order_id, $scopedOrderIds, true)
        );
        $scopedReceiptIds = $scopedReceipts->pluck('id')->all();

        $scopedWastages = $wastages->filter(
            static fn (WastageRecord $wastage): bool => ($wastage->branch_id !== null && in_array((int) $wastage->branch_id, $authorizedBranchIds, true))
                || in_array((int) $wastage->workshop_order_id, $scopedOrderIds, true)
                || in_array((int) $wastage->workshop_receipt_id, $scopedReceiptIds, true)
        );
        $scopedWastageIds = $scopedWastages->pluck('id')->all();

        $scopedConsignmentReceipts = $consignmentReceipts->filter(
            static fn (ConsignmentReceipt $receipt): bool => $receipt->branch_id !== null
                && in_array((int) $receipt->branch_id, $authorizedBranchIds, true)
        );
        $scopedConsignmentReceiptIds = $scopedConsignmentReceipts->pluck('id')->all();

        $scopedTransfers = $transfers->filter(
            static fn (BranchTransfer $transfer): bool => ($transfer->from_branch_id !== null && in_array((int) $transfer->from_branch_id, $authorizedBranchIds, true))
                || ($transfer->to_branch_id !== null && in_array((int) $transfer->to_branch_id, $authorizedBranchIds, true))
        );
        $scopedTransferIds = $scopedTransfers->pluck('id')->all();
        $scopedTransferReceiptIds = $scopedTransfers
            ->flatMap(static fn (BranchTransfer $transfer) => $transfer->receipts->pluck('id'))
            ->all();

        // Scope active/in-branch items plus in-transit items belonging to authorized transfers without exposing unrelated branches.
        $scopedItems = $items->filter(
            static fn (GoldItem $item): bool => ($item->branch_id !== null && in_array((int) $item->branch_id, $authorizedBranchIds, true))
                || ($item->in_transit_transfer_id !== null && in_array((int) $item->in_transit_transfer_id, $scopedTransferIds, true))
        );
        $scopedItemIds = array_values(array_map('intval', $scopedItems->pluck('id')->all()));

        // For originating workshop & consignment receipt sum verification without exposing destination branch item details.
        $itemsForReceiptSum = $items->filter(
            static fn (GoldItem $item): bool => ($item->workshop_receipt_id !== null && in_array((int) $item->workshop_receipt_id, $scopedReceiptIds, true))
                || in_array((int) $item->id, $scopedItemIds, true)
        );
        $itemsForConsignmentValidation = $items->filter(
            static fn (GoldItem $item): bool => ($item->consignment_receipt_id !== null && in_array((int) $item->consignment_receipt_id, $scopedConsignmentReceiptIds, true))
                || in_array((int) $item->id, $scopedItemIds, true)
        );

        $scopedMovements = $movements->filter(function (InventoryMovement $movement) use (
            $authorizedBranchIds,
            $scopedItemIds,
            $scopedLotIds,
            $scopedOrderIds,
            $scopedReceiptIds,
            $scopedWastageIds,
            $scopedTransferIds,
            $scopedTransferReceiptIds,
            $scopedConsignmentReceiptIds,
        ): bool {
            if ($movement->gold_item_id !== null && in_array((int) $movement->gold_item_id, $scopedItemIds, true)) {
                return true;
            }
            if ($movement->scrap_lot_id !== null && in_array((int) $movement->scrap_lot_id, $scopedLotIds, true)) {
                return true;
            }
            if ($movement->from_branch_id !== null && in_array((int) $movement->from_branch_id, $authorizedBranchIds, true)) {
                return true;
            }
            if ($movement->to_branch_id !== null && in_array((int) $movement->to_branch_id, $authorizedBranchIds, true)) {
                return true;
            }
            if ($movement->source_type === WorkshopOrder::class && in_array((int) $movement->source_id, $scopedOrderIds, true)) {
                return true;
            }
            if ($movement->source_type === WorkshopReceipt::class && in_array((int) $movement->source_id, $scopedReceiptIds, true)) {
                return true;
            }
            if ($movement->source_type === WastageRecord::class && in_array((int) $movement->source_id, $scopedWastageIds, true)) {
                return true;
            }
            if ($movement->source_type === ConsignmentReceipt::class && in_array((int) $movement->source_id, $scopedConsignmentReceiptIds, true)) {
                return true;
            }
            if ($movement->source_type === BranchTransfer::class && in_array((int) $movement->source_id, $scopedTransferIds, true)) {
                return true;
            }

            return $movement->movement_type === InventoryMovementType::TRANSFER_ACCEPTED
                && in_array((int) $movement->source_id, $scopedTransferReceiptIds, true);
        });

        $discrepancies = array_merge(
            $this->detectScrapAndWorkshopDiscrepancies(
                hasBranches: $context->hasBranches,
                scrapLots: $scopedLots,
                workshopOrders: $scopedOrders,
                workshopReceipts: $scopedReceipts,
                wastages: $scopedWastages,
                itemsForReceiptValidation: $itemsForReceiptSum,
                movements: $scopedMovements,
                authorizedBranchIds: $authorizedBranchIds,
                authorizedItemIds: $scopedItemIds,
            ),
            $this->detectConsignmentDiscrepancies(
                consignmentReceipts: $scopedConsignmentReceipts,
                items: $itemsForConsignmentValidation,
                movements: $scopedMovements,
                authorizedBranchIds: $authorizedBranchIds,
            ),
            $this->detectItemDiscrepancies($context->hasBranches, $scopedItems, $scopedTransfers, $scopedMovements, $authorizedBranchIds),
            $this->detectTransferDiscrepancies($scopedTransfers, $scopedItems, $scopedMovements, $authorizedBranchIds),
        );

        $availableShopOwnedMg = (int) $scopedItems
            ->where('ownership_type', OwnershipType::SHOP_OWNED)
            ->where('status', GoldItemStatus::AVAILABLE)
            ->whereIn('branch_id', $authorizedBranchIds)
            ->sum('weight_mg');

        $availableConsignmentMg = (int) $scopedItems
            ->where('ownership_type', OwnershipType::CONSIGNMENT)
            ->where('status', GoldItemStatus::AVAILABLE)
            ->whereIn('branch_id', $authorizedBranchIds)
            ->sum('weight_mg');

        $pendingApprovalItemsMg = (int) $scopedItems
            ->where('status', GoldItemStatus::PENDING_APPROVAL)
            ->whereIn('branch_id', $authorizedBranchIds)
            ->sum('weight_mg');

        $pendingWastageMg = (int) $scopedWastages
            ->where('status', WastageStatus::PENDING_APPROVAL)
            ->sum('wastage_mg');

        $outgoingTransferIds = $scopedTransfers
            ->filter(static fn (BranchTransfer $t): bool => in_array((int) $t->from_branch_id, $authorizedBranchIds, true))
            ->pluck('id')
            ->all();
        $incomingTransferIds = $scopedTransfers
            ->filter(static fn (BranchTransfer $t): bool => in_array((int) $t->to_branch_id, $authorizedBranchIds, true))
            ->pluck('id')
            ->all();

        $inTransitItems = $scopedItems->where('status', GoldItemStatus::IN_TRANSIT);
        $inTransitOutgoingMg = (int) $inTransitItems
            ->filter(static fn (GoldItem $item): bool => in_array((int) $item->in_transit_transfer_id, $outgoingTransferIds, true))
            ->sum('weight_mg');
        $inTransitIncomingMg = (int) $inTransitItems
            ->filter(static fn (GoldItem $item): bool => in_array((int) $item->in_transit_transfer_id, $incomingTransferIds, true))
            ->sum('weight_mg');
        $inTransitTotalMg = (int) $inTransitItems->sum('weight_mg');

        $scopedShopOwnedLots = $scopedLots->where('ownership_type', OwnershipType::SHOP_OWNED);
        $scrapAvailableMg = (int) $scopedShopOwnedLots->sum('available_weight_mg');
        $inWorkshopMg = (int) $scopedShopOwnedLots->sum('in_workshop_weight_mg');

        $locationBreakdown = $this->buildLocationBreakdown($context, $branches, $scopedShopOwnedLots, $scopedItems);

        return [
            'scope' => 'branch_restricted',
            'shop_id' => $context->shopId,
            'has_branches' => $context->hasBranches,
            'authorized_branch_ids' => $authorizedBranchIds,
            'is_balanced' => $discrepancies === [],
            'discrepancies' => $discrepancies,
            'in_workshop_mg' => $inWorkshopMg,
            'pending_approval' => [
                'items_mg' => $pendingApprovalItemsMg,
                'wastage_mg' => $pendingWastageMg,
            ],
            'in_transit' => [
                'outgoing_mg' => $inTransitOutgoingMg,
                'incoming_mg' => $inTransitIncomingMg,
                'total_mg' => $inTransitTotalMg,
            ],
            'physical_display' => [
                'total_available_display_mg' => $availableShopOwnedMg + $availableConsignmentMg,
                'available_shop_owned_mg' => $availableShopOwnedMg,
                'available_consignment_mg' => $availableConsignmentMg,
                'scrap_available_mg' => $scrapAvailableMg,
                'in_workshop_mg' => $inWorkshopMg,
                'pending_approval_items_mg' => $pendingApprovalItemsMg,
                'in_transit_mg' => $inTransitTotalMg,
                'by_location' => $locationBreakdown,
            ],
            'movement_audit_trail_count' => $scopedMovements->count(),
        ];
    }

    /**
     * @param  Collection<int, Branch>  $branches
     * @param  Collection<int, ScrapGoldLot>  $scrapLots
     * @param  Collection<int, GoldItem>  $items
     * @return list<array<string, mixed>>
     */
    private function buildLocationBreakdown(
        OperatingContext $context,
        Collection $branches,
        Collection $scrapLots,
        Collection $items,
    ): array {
        if (! $context->hasBranches) {
            $shopOwnedItemsMg = (int) $items
                ->where('ownership_type', OwnershipType::SHOP_OWNED)
                ->where('status', GoldItemStatus::AVAILABLE)
                ->where('location_type', InventoryLocationType::SHOP)
                ->sum('weight_mg');

            $consignmentItemsMg = (int) $items
                ->where('ownership_type', OwnershipType::CONSIGNMENT)
                ->where('status', GoldItemStatus::AVAILABLE)
                ->where('location_type', InventoryLocationType::SHOP)
                ->sum('weight_mg');

            return [[
                'location_type' => InventoryLocationType::SHOP->value,
                'branch_id' => null,
                'branch_code' => null,
                'branch_name' => $context->shop->name,
                'scrap_available_mg' => (int) $scrapLots->whereNull('branch_id')->sum('available_weight_mg'),
                'in_workshop_mg' => (int) $scrapLots->whereNull('branch_id')->sum('in_workshop_weight_mg'),
                'pending_approval_items_mg' => (int) $items->whereNull('branch_id')->where('status', GoldItemStatus::PENDING_APPROVAL)->sum('weight_mg'),
                'available_shop_owned_items_mg' => $shopOwnedItemsMg,
                'available_consignment_items_mg' => $consignmentItemsMg,
                'available_display_items_mg' => $shopOwnedItemsMg + $consignmentItemsMg,
            ]];
        }

        return $branches->map(static function (Branch $branch) use ($scrapLots, $items): array {
            $branchItems = $items
                ->where('status', GoldItemStatus::AVAILABLE)
                ->where('location_type', InventoryLocationType::BRANCH)
                ->where('branch_id', $branch->id);

            $shopOwnedMg = (int) $branchItems->where('ownership_type', OwnershipType::SHOP_OWNED)->sum('weight_mg');
            $consignmentMg = (int) $branchItems->where('ownership_type', OwnershipType::CONSIGNMENT)->sum('weight_mg');

            return [
                'location_type' => InventoryLocationType::BRANCH->value,
                'branch_id' => $branch->id,
                'branch_code' => $branch->code,
                'branch_name' => $branch->name,
                'scrap_available_mg' => (int) $scrapLots->where('branch_id', $branch->id)->sum('available_weight_mg'),
                'in_workshop_mg' => (int) $scrapLots->where('branch_id', $branch->id)->sum('in_workshop_weight_mg'),
                'pending_approval_items_mg' => (int) $items->where('branch_id', $branch->id)->where('status', GoldItemStatus::PENDING_APPROVAL)->sum('weight_mg'),
                'available_shop_owned_items_mg' => $shopOwnedMg,
                'available_consignment_items_mg' => $consignmentMg,
                'available_display_items_mg' => $shopOwnedMg + $consignmentMg,
            ];
        })->values()->all();
    }

    /**
     * @param  Collection<int, ScrapGoldLot>  $scrapLots
     * @param  Collection<int, WorkshopOrder>  $workshopOrders
     * @param  Collection<int, WorkshopReceipt>  $workshopReceipts
     * @param  Collection<int, WastageRecord>  $wastages
     * @param  Collection<int, ConsignmentReceipt>  $consignmentReceipts
     * @param  Collection<int, GoldItem>  $items
     * @param  Collection<int, BranchTransfer>  $transfers
     * @param  Collection<int, InventoryMovement>  $movements
     * @return list<array<string, mixed>>
     */
    private function detectFullShopDiscrepancies(
        bool $hasBranches,
        int $expectedShopOwnedLiveMg,
        int $actualShopOwnedLiveMg,
        int $expectedConsignmentLiveMg,
        int $actualConsignmentLiveMg,
        int $approvedWastageRecordMg,
        int $movementApprovedWastageMg,
        Collection $scrapLots,
        Collection $workshopOrders,
        Collection $workshopReceipts,
        Collection $wastages,
        Collection $consignmentReceipts,
        Collection $items,
        Collection $transfers,
        Collection $movements,
    ): array {
        $discrepancies = [];

        if ($expectedShopOwnedLiveMg !== $actualShopOwnedLiveMg) {
            $discrepancies[] = [
                'type' => 'SHOP_OWNED_WEIGHT_MISMATCH',
                'expected_mg' => $expectedShopOwnedLiveMg,
                'actual_mg' => $actualShopOwnedLiveMg,
                'difference_mg' => $actualShopOwnedLiveMg - $expectedShopOwnedLiveMg,
            ];
        }

        if ($expectedConsignmentLiveMg !== $actualConsignmentLiveMg) {
            $discrepancies[] = [
                'type' => 'CONSIGNMENT_WEIGHT_MISMATCH',
                'expected_mg' => $expectedConsignmentLiveMg,
                'actual_mg' => $actualConsignmentLiveMg,
                'difference_mg' => $actualConsignmentLiveMg - $expectedConsignmentLiveMg,
            ];
        }

        if ($approvedWastageRecordMg !== $movementApprovedWastageMg) {
            $discrepancies[] = [
                'type' => 'WASTAGE_MOVEMENT_MISMATCH',
                'approved_records_mg' => $approvedWastageRecordMg,
                'movement_mg' => $movementApprovedWastageMg,
            ];
        }

        return array_merge(
            $discrepancies,
            $this->detectScrapAndWorkshopDiscrepancies(
                hasBranches: $hasBranches,
                scrapLots: $scrapLots,
                workshopOrders: $workshopOrders,
                workshopReceipts: $workshopReceipts,
                wastages: $wastages,
                itemsForReceiptValidation: $items,
                movements: $movements,
                authorizedBranchIds: null,
                authorizedItemIds: null,
            ),
            $this->detectConsignmentDiscrepancies($consignmentReceipts, $items, $movements, null),
            $this->detectItemDiscrepancies($hasBranches, $items, $transfers, $movements, null),
            $this->detectTransferDiscrepancies($transfers, $items, $movements, null),
        );
    }

    /**
     * @param  Collection<int, ScrapGoldLot>  $scrapLots
     * @param  Collection<int, WorkshopOrder>  $workshopOrders
     * @param  Collection<int, WorkshopReceipt>  $workshopReceipts
     * @param  Collection<int, WastageRecord>  $wastages
     * @param  Collection<int, GoldItem>  $itemsForReceiptValidation
     * @param  Collection<int, InventoryMovement>  $movements
     * @param  list<int>|null  $authorizedBranchIds
     * @param  list<int>|null  $authorizedItemIds
     * @return list<array<string, mixed>>
     */
    private function detectScrapAndWorkshopDiscrepancies(
        bool $hasBranches,
        Collection $scrapLots,
        Collection $workshopOrders,
        Collection $workshopReceipts,
        Collection $wastages,
        Collection $itemsForReceiptValidation,
        Collection $movements,
        ?array $authorizedBranchIds,
        ?array $authorizedItemIds,
    ): array {
        $discrepancies = [];

        $lotsById = $scrapLots->keyBy('id');
        $ordersById = $workshopOrders->keyBy('id');
        $ordersByLot = $workshopOrders->groupBy('scrap_lot_id');
        $receiptsById = $workshopReceipts->keyBy('id');
        $receiptsByOrder = $workshopReceipts->groupBy('workshop_order_id');
        $wastagesByReceipt = $wastages->keyBy('workshop_receipt_id');
        $itemsByReceipt = $itemsForReceiptValidation->whereNotNull('workshop_receipt_id')->groupBy('workshop_receipt_id');

        $movementsByScrapLot = $movements->whereNotNull('scrap_lot_id')->groupBy('scrap_lot_id');
        $movementsByOrder = $movements->where('source_type', WorkshopOrder::class)->groupBy('source_id');
        $movementsByReceipt = $movements->where('source_type', WorkshopReceipt::class)->groupBy('source_id');
        $movementsByWastage = $movements->where('source_type', WastageRecord::class)->groupBy('source_id');
        $expectedScrapLocation = $hasBranches
            ? InventoryLocationType::BRANCH
            : InventoryLocationType::SHOP;

        foreach ($scrapLots as $lot) {
            $lotMovements = $movementsByScrapLot->get($lot->id, collect());

            $nonShopOwnedLotMovement = $lotMovements->contains(
                static fn (InventoryMovement $m): bool => in_array(
                    $m->movement_type,
                    [InventoryMovementType::SCRAP_RECEIVED, InventoryMovementType::WORKSHOP_DISPATCH],
                    true
                ) && $m->ownership_type !== OwnershipType::SHOP_OWNED
            );

            if ($lot->ownership_type !== OwnershipType::SHOP_OWNED || $nonShopOwnedLotMovement) {
                $discrepancies[] = [
                    'type' => 'SCRAP_LOT_OWNERSHIP_MISMATCH',
                    'scrap_lot_id' => $lot->id,
                    'lot_code' => $lot->lot_code,
                    'expected_ownership_type' => OwnershipType::SHOP_OWNED->value,
                    'actual_ownership_type' => $lot->ownership_type->value,
                ];
            }

            $receivedMovements = $lotMovements->where('movement_type', InventoryMovementType::SCRAP_RECEIVED);
            $receivedMovementMg = (int) $receivedMovements->sum('weight_mg');
            /** @var InventoryMovement|null $receivedMovement */
            $receivedMovement = $receivedMovements->count() === 1 ? $receivedMovements->first() : null;

            $initialLineageInvalid = $receivedMovement === null
                || $receivedMovementMg !== (int) $lot->initial_weight_mg
                || $receivedMovement->source_type !== ScrapGoldLot::class
                || (int) $receivedMovement->source_id !== (int) $lot->id;

            if ($initialLineageInvalid) {
                $discrepancies[] = [
                    'type' => 'SCRAP_LOT_INITIAL_MOVEMENT_MISMATCH',
                    'scrap_lot_id' => $lot->id,
                    'lot_code' => $lot->lot_code,
                    'initial_weight_mg' => (int) $lot->initial_weight_mg,
                    'movement_received_mg' => $receivedMovementMg,
                    'movement_count' => $receivedMovements->count(),
                ];
            }

            if ($receivedMovement !== null && (int) $lot->karat !== (int) $receivedMovement->karat) {
                $discrepancies[] = [
                    'type' => 'SCRAP_LOT_KARAT_MISMATCH',
                    'scrap_lot_id' => $lot->id,
                    'lot_code' => $lot->lot_code,
                    'lot_karat' => (int) $lot->karat,
                    'movement_karat' => (int) $receivedMovement->karat,
                ];
            }

            $lotBranchInvalid = ($hasBranches && $lot->branch_id === null)
                || (! $hasBranches && $lot->branch_id !== null)
                || ($receivedMovement !== null && (
                    $lot->branch_id !== $receivedMovement->to_branch_id
                    || $receivedMovement->to_location_type !== $expectedScrapLocation
                ));

            if ($lotBranchInvalid) {
                $reportedLotBranch = ($authorizedBranchIds === null
                    || $lot->branch_id === null
                    || in_array((int) $lot->branch_id, $authorizedBranchIds, true))
                    ? $lot->branch_id
                    : null;

                $reportedMovementBranch = ($receivedMovement === null
                    || $authorizedBranchIds === null
                    || $receivedMovement->to_branch_id === null
                    || in_array((int) $receivedMovement->to_branch_id, $authorizedBranchIds, true))
                    ? $receivedMovement?->to_branch_id
                    : null;

                $discrepancies[] = [
                    'type' => 'SCRAP_LOT_BRANCH_MISMATCH',
                    'scrap_lot_id' => $lot->id,
                    'lot_code' => $lot->lot_code,
                    'lot_branch_id' => $reportedLotBranch,
                    'movement_to_branch_id' => $reportedMovementBranch,
                ];
            }

            $lotOrders = $ordersByLot->get($lot->id, collect());
            $dispatchedFromOrdersMg = (int) $lotOrders->sum('sent_weight_mg');
            $dispatchMovementsMg = (int) $lotMovements
                ->where('movement_type', InventoryMovementType::WORKSHOP_DISPATCH)
                ->sum('weight_mg');

            if ($dispatchedFromOrdersMg !== $dispatchMovementsMg) {
                $discrepancies[] = [
                    'type' => 'SCRAP_DISPATCH_MOVEMENT_MISMATCH',
                    'scrap_lot_id' => $lot->id,
                    'lot_code' => $lot->lot_code,
                    'orders_sent_mg' => $dispatchedFromOrdersMg,
                    'dispatch_movements_mg' => $dispatchMovementsMg,
                ];
            }

            $expectedAvailableMg = (int) $lot->initial_weight_mg - $dispatchMovementsMg;
            if ((int) $lot->available_weight_mg !== $expectedAvailableMg) {
                $discrepancies[] = [
                    'type' => 'SCRAP_AVAILABLE_WEIGHT_MISMATCH',
                    'scrap_lot_id' => $lot->id,
                    'lot_code' => $lot->lot_code,
                    'expected_available_mg' => $expectedAvailableMg,
                    'actual_available_mg' => (int) $lot->available_weight_mg,
                ];
            }

            $expectedInWorkshopMg = (int) $lotOrders
                ->where('status', WorkshopOrderStatus::DISPATCHED)
                ->sum('sent_weight_mg');
            if ((int) $lot->in_workshop_weight_mg !== $expectedInWorkshopMg) {
                $discrepancies[] = [
                    'type' => 'SCRAP_IN_WORKSHOP_WEIGHT_MISMATCH',
                    'scrap_lot_id' => $lot->id,
                    'lot_code' => $lot->lot_code,
                    'expected_in_workshop_mg' => $expectedInWorkshopMg,
                    'actual_in_workshop_mg' => (int) $lot->in_workshop_weight_mg,
                ];
            }

            $expectedLotStatus = match (true) {
                (int) $lot->in_workshop_weight_mg > 0 && (int) $lot->available_weight_mg > 0 => ScrapLotStatus::PARTIALLY_IN_WORKSHOP,
                (int) $lot->in_workshop_weight_mg > 0 => ScrapLotStatus::IN_WORKSHOP,
                (int) $lot->available_weight_mg > 0 => ScrapLotStatus::AVAILABLE,
                default => ScrapLotStatus::DEPLETED,
            };
            if ($lot->status !== $expectedLotStatus) {
                $discrepancies[] = [
                    'type' => 'SCRAP_LOT_STATUS_MISMATCH',
                    'scrap_lot_id' => $lot->id,
                    'lot_code' => $lot->lot_code,
                    'expected_status' => $expectedLotStatus->value,
                    'actual_status' => $lot->status->value,
                ];
            }
        }

        // Detect SCRAP_RECEIVED movements whose lot is missing or whose branch was tampered out of authorized scope.
        foreach ($movements->where('movement_type', InventoryMovementType::SCRAP_RECEIVED) as $scrapMove) {
            if ($authorizedBranchIds !== null
                && ($scrapMove->to_branch_id === null || ! in_array((int) $scrapMove->to_branch_id, $authorizedBranchIds, true))) {
                continue;
            }

            if ($scrapMove->scrap_lot_id === null || ! $lotsById->has((int) $scrapMove->scrap_lot_id)) {
                $discrepancies[] = [
                    'type' => 'SCRAP_LOT_BRANCH_MISMATCH',
                    'scrap_lot_id' => $scrapMove->scrap_lot_id,
                    'movement_id' => $scrapMove->id,
                    'lot_branch_id' => null,
                    'movement_to_branch_id' => $scrapMove->to_branch_id,
                ];
            }
        }

        foreach ($workshopOrders as $order) {
            /** @var ScrapGoldLot|null $lot */
            $lot = $lotsById->get($order->scrap_lot_id);
            $lotBranchMismatch = $lot === null || $lot->branch_id !== $order->branch_id;
            if ($lotBranchMismatch || ($authorizedBranchIds !== null && $lot->branch_id !== null && ! in_array((int) $lot->branch_id, $authorizedBranchIds, true))) {
                $discrepancies[] = [
                    'type' => 'WORKSHOP_ORDER_LOT_MISMATCH',
                    'workshop_order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'scrap_lot_id' => $order->scrap_lot_id,
                ];
            }

            $dispatchMovement = $movementsByOrder
                ->get($order->id, collect())
                ->where('movement_type', InventoryMovementType::WORKSHOP_DISPATCH)
                ->first();

            if ($dispatchMovement === null
                || (int) $dispatchMovement->weight_mg !== (int) $order->sent_weight_mg
                || (int) $dispatchMovement->karat !== (int) $order->karat
                || (int) $dispatchMovement->scrap_lot_id !== (int) $order->scrap_lot_id) {
                $discrepancies[] = [
                    'type' => 'WORKSHOP_DISPATCH_MOVEMENT_MISMATCH',
                    'workshop_order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'sent_weight_mg' => (int) $order->sent_weight_mg,
                    'movement_weight_mg' => $dispatchMovement !== null ? (int) $dispatchMovement->weight_mg : null,
                ];
            }

            $orderReceipts = $receiptsByOrder->get($order->id, collect());
            if ($order->status === WorkshopOrderStatus::DISPATCHED && $orderReceipts->isNotEmpty()) {
                $discrepancies[] = [
                    'type' => 'WORKSHOP_ORDER_RECEIPT_STATE_MISMATCH',
                    'workshop_order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'receipt_count' => $orderReceipts->count(),
                ];
            } elseif (in_array($order->status, [WorkshopOrderStatus::PENDING_OWNER_APPROVAL, WorkshopOrderStatus::COMPLETED], true)
                && $orderReceipts->count() !== 1) {
                $discrepancies[] = [
                    'type' => 'WORKSHOP_ORDER_MISSING_RECEIPT',
                    'workshop_order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'order_status' => $order->status->value,
                    'receipt_count' => $orderReceipts->count(),
                ];
            }
        }

        foreach ($workshopReceipts as $receipt) {
            /** @var WorkshopOrder|null $order */
            $order = $ordersById->get($receipt->workshop_order_id);
            if ($order === null
                || (int) $order->shop_id !== (int) $receipt->shop_id
                || $order->branch_id !== $receipt->branch_id) {
                $discrepancies[] = [
                    'type' => 'WORKSHOP_RECEIPT_ORDER_MISMATCH',
                    'workshop_receipt_id' => $receipt->id,
                    'receipt_number' => $receipt->receipt_number,
                    'workshop_order_id' => $receipt->workshop_order_id,
                ];
            } else {
                $accountedMg = (int) $receipt->returned_weight_mg + (int) $receipt->wastage_mg;
                if ($accountedMg !== (int) $order->sent_weight_mg) {
                    $discrepancies[] = [
                        'type' => 'WORKSHOP_RECEIPT_CONSERVATION_MISMATCH',
                        'workshop_receipt_id' => $receipt->id,
                        'receipt_number' => $receipt->receipt_number,
                        'workshop_order_id' => $order->id,
                        'sent_weight_mg' => (int) $order->sent_weight_mg,
                        'returned_plus_wastage_mg' => $accountedMg,
                    ];
                }
            }

            // Originating receipt conservation (L-AUD-3): verify receipt aggregate against returned items and movements
            // even after items transfer out, without exposing unauthorized destination item IDs, codes, or branches.
            $receiptItems = $itemsByReceipt->get($receipt->id, collect());
            $receiptItemsWeightMg = (int) $receiptItems->sum('weight_mg');
            if ($receiptItemsWeightMg !== (int) $receipt->returned_weight_mg) {
                $discrepancies[] = [
                    'type' => 'WORKSHOP_RECEIPT_ITEMS_WEIGHT_MISMATCH',
                    'workshop_receipt_id' => $receipt->id,
                    'receipt_number' => $receipt->receipt_number,
                    'expected_returned_weight_mg' => (int) $receipt->returned_weight_mg,
                    'actual_items_weight_mg' => $receiptItemsWeightMg,
                ];
            }

            $receiptReturnMovementsMg = (int) $movementsByReceipt
                ->get($receipt->id, collect())
                ->filter(static fn (InventoryMovement $m): bool => in_array(
                    $m->movement_type,
                    [InventoryMovementType::WORKSHOP_RETURN_PENDING, InventoryMovementType::WORKSHOP_RETURN_APPROVED],
                    true
                ))
                ->sum('weight_mg');

            if ($receiptReturnMovementsMg !== (int) $receipt->returned_weight_mg) {
                $discrepancies[] = [
                    'type' => 'WORKSHOP_RECEIPT_MOVEMENT_MISMATCH',
                    'workshop_receipt_id' => $receipt->id,
                    'receipt_number' => $receipt->receipt_number,
                    'expected_returned_weight_mg' => (int) $receipt->returned_weight_mg,
                    'movement_returned_weight_mg' => $receiptReturnMovementsMg,
                ];
            }

            $redactedReceiptItemMismatchRecorded = false;
            foreach ($receiptItems as $item) {
                $hasItemIntegrityMismatch = (int) $item->workshop_order_id !== (int) $receipt->workshop_order_id
                    || ($order !== null && (int) $item->karat !== (int) $order->karat);

                if (! $hasItemIntegrityMismatch) {
                    continue;
                }

                // Explicit branched vs branchless visibility: on branched shops, branch_id === null (e.g. in-transit
                // on an unauthorized transfer or outflow state) must NOT grant visibility to unrelated branches.
                $itemAuthorized = ! $hasBranches
                    || $authorizedBranchIds === null
                    || ($authorizedItemIds !== null && in_array((int) $item->id, $authorizedItemIds, true));

                if ($itemAuthorized) {
                    $discrepancies[] = [
                        'type' => 'WORKSHOP_RECEIPT_ITEM_MISMATCH',
                        'workshop_receipt_id' => $receipt->id,
                        'gold_item_id' => $item->id,
                        'item_code' => $item->code,
                    ];
                } elseif (! $redactedReceiptItemMismatchRecorded) {
                    $redactedReceiptItemMismatchRecorded = true;
                    $discrepancies[] = [
                        'type' => 'WORKSHOP_RECEIPT_ITEM_MISMATCH',
                        'workshop_receipt_id' => $receipt->id,
                        'receipt_number' => $receipt->receipt_number,
                        'redacted' => true,
                    ];
                }
            }

            /** @var WastageRecord|null $wastage */
            $wastage = $wastagesByReceipt->get($receipt->id);
            if ($wastage === null
                || (int) $wastage->workshop_order_id !== (int) $receipt->workshop_order_id
                || (int) $wastage->wastage_mg !== (int) $receipt->wastage_mg) {
                $discrepancies[] = [
                    'type' => 'WORKSHOP_WASTAGE_MISMATCH',
                    'workshop_receipt_id' => $receipt->id,
                    'receipt_number' => $receipt->receipt_number,
                ];
            } else {
                $receiptIsApproved = $receipt->status === WorkshopReceiptStatus::APPROVED;
                $wastageIsApproved = $wastage->status->isApproved();
                if ($receiptIsApproved !== $wastageIsApproved) {
                    $discrepancies[] = [
                        'type' => 'WORKSHOP_WASTAGE_STATUS_MISMATCH',
                        'workshop_receipt_id' => $receipt->id,
                        'wastage_record_id' => $wastage->id,
                        'receipt_status' => $receipt->status->value,
                        'wastage_status' => $wastage->status->value,
                    ];
                }
            }
        }

        foreach ($wastages as $wastage) {
            /** @var WorkshopReceipt|null $receipt */
            $receipt = $receiptsById->get($wastage->workshop_receipt_id);
            if ($receipt === null || (int) $receipt->workshop_order_id !== (int) $wastage->workshop_order_id) {
                $discrepancies[] = [
                    'type' => 'WASTAGE_LINKAGE_MISMATCH',
                    'wastage_record_id' => $wastage->id,
                    'workshop_receipt_id' => $wastage->workshop_receipt_id,
                    'workshop_order_id' => $wastage->workshop_order_id,
                ];
            }

            $wastageMovementMg = (int) $movementsByWastage
                ->get($wastage->id, collect())
                ->where('movement_type', InventoryMovementType::WORKSHOP_WASTAGE)
                ->sum('weight_mg');

            if ($wastage->status->isApproved() && (int) $wastage->wastage_mg > 0 && $wastageMovementMg !== (int) $wastage->wastage_mg) {
                $discrepancies[] = [
                    'type' => 'WASTAGE_MOVEMENT_MISMATCH',
                    'wastage_record_id' => $wastage->id,
                    'expected_wastage_mg' => (int) $wastage->wastage_mg,
                    'movement_wastage_mg' => $wastageMovementMg,
                ];
            } elseif ($wastage->status === WastageStatus::PENDING_APPROVAL && $wastageMovementMg > 0) {
                $discrepancies[] = [
                    'type' => 'WASTAGE_MOVEMENT_MISMATCH',
                    'wastage_record_id' => $wastage->id,
                    'expected_wastage_mg' => 0,
                    'movement_wastage_mg' => $wastageMovementMg,
                ];
            }
        }

        return $discrepancies;
    }

    /**
     * @param  Collection<int, ConsignmentReceipt>  $consignmentReceipts
     * @param  Collection<int, GoldItem>  $items
     * @param  Collection<int, InventoryMovement>  $movements
     * @param  list<int>|null  $authorizedBranchIds
     * @return list<array<string, mixed>>
     */
    private function detectConsignmentDiscrepancies(
        Collection $consignmentReceipts,
        Collection $items,
        Collection $movements,
        ?array $authorizedBranchIds,
    ): array {
        $discrepancies = [];
        $itemsByReceipt = $items->whereNotNull('consignment_receipt_id')->groupBy('consignment_receipt_id');
        $allConsignmentMovements = $movements->where('movement_type', InventoryMovementType::CONSIGNMENT_RECEIVED);
        $movementsByReceipt = $allConsignmentMovements
            ->where('source_type', ConsignmentReceipt::class)
            ->groupBy('source_id');
        $movementsByItem = $allConsignmentMovements->whereNotNull('gold_item_id')->groupBy('gold_item_id');

        $receiptIds = $consignmentReceipts->pluck('id')->all();

        foreach ($consignmentReceipts as $receipt) {
            $receiptItems = $itemsByReceipt->get($receipt->id, collect());
            $receiptMovements = $movementsByReceipt->get($receipt->id, collect());

            $itemsWeightMg = (int) $receiptItems->sum('weight_mg');
            $movementsWeightMg = (int) $receiptMovements->sum('weight_mg');

            if ($receiptItems->isEmpty() || (int) $receipt->total_weight_mg !== $itemsWeightMg) {
                $discrepancies[] = [
                    'type' => 'CONSIGNMENT_RECEIPT_WEIGHT_MISMATCH',
                    'consignment_receipt_id' => $receipt->id,
                    'receipt_number' => $receipt->receipt_number,
                    'receipt_total_weight_mg' => (int) $receipt->total_weight_mg,
                    'items_weight_mg' => $itemsWeightMg,
                ];
            }

            $itemOwnershipInvalid = $receiptItems->contains(
                static fn (GoldItem $item): bool => $item->ownership_type !== OwnershipType::CONSIGNMENT
            );
            if ($itemOwnershipInvalid) {
                $discrepancies[] = [
                    'type' => 'CONSIGNMENT_RECEIPT_OWNERSHIP_MISMATCH',
                    'consignment_receipt_id' => $receipt->id,
                    'receipt_number' => $receipt->receipt_number,
                ];
            }

            $perItemMovementMismatch = $receiptItems->contains(function (GoldItem $item) use ($movementsByItem, $receipt): bool {
                $itemMoves = $movementsByItem->get($item->id, collect());

                return $itemMoves->count() !== 1
                    || (int) $itemMoves->first()->source_id !== (int) $receipt->id
                    || $itemMoves->first()->ownership_type !== OwnershipType::CONSIGNMENT
                    || (int) $itemMoves->first()->weight_mg !== (int) $item->weight_mg;
            });

            if ($receiptItems->isEmpty()
                || $receiptMovements->count() !== $receiptItems->count()
                || $itemsWeightMg !== $movementsWeightMg
                || $movementsWeightMg !== (int) $receipt->total_weight_mg
                || $perItemMovementMismatch) {
                $discrepancies[] = [
                    'type' => 'CONSIGNMENT_MOVEMENT_MISMATCH',
                    'consignment_receipt_id' => $receipt->id,
                    'receipt_number' => $receipt->receipt_number,
                    'receipt_total_weight_mg' => (int) $receipt->total_weight_mg,
                    'items_weight_mg' => $itemsWeightMg,
                    'movement_weight_mg' => $movementsWeightMg,
                    'items_count' => $receiptItems->count(),
                    'movements_count' => $receiptMovements->count(),
                ];
            }
        }

        // Detect orphaned/duplicated CONSIGNMENT_RECEIVED movements not matching any authorized receipt
        foreach ($allConsignmentMovements as $movement) {
            if ($authorizedBranchIds !== null
                && ($movement->to_branch_id === null || ! in_array((int) $movement->to_branch_id, $authorizedBranchIds, true))) {
                continue;
            }

            if ($movement->source_type !== ConsignmentReceipt::class
                || ! in_array((int) $movement->source_id, $receiptIds, true)
                || $movement->ownership_type !== OwnershipType::CONSIGNMENT) {
                $discrepancies[] = [
                    'type' => 'CONSIGNMENT_ORPHAN_MOVEMENT',
                    'movement_id' => $movement->id,
                    'source_type' => $movement->source_type,
                    'source_id' => $movement->source_id,
                    'weight_mg' => (int) $movement->weight_mg,
                ];
            }
        }

        return $discrepancies;
    }

    /**
     * @param  Collection<int, GoldItem>  $items
     * @param  Collection<int, BranchTransfer>  $transfers
     * @param  Collection<int, InventoryMovement>  $movements
     * @param  list<int>|null  $authorizedBranchIds
     * @return list<array<string, mixed>>
     */
    private function detectItemDiscrepancies(
        bool $hasBranches,
        Collection $items,
        Collection $transfers,
        Collection $movements,
        ?array $authorizedBranchIds,
    ): array {
        $discrepancies = [];
        $movementsByItem = $movements->whereNotNull('gold_item_id')->groupBy('gold_item_id');
        $transfersById = $transfers->keyBy('id');

        foreach ($items as $item) {
            $itemMovements = $movementsByItem->get($item->id);
            if ($itemMovements === null || $itemMovements->isEmpty()) {
                $discrepancies[] = [
                    'type' => 'ITEM_MISSING_MOVEMENT_HISTORY',
                    'gold_item_id' => $item->id,
                    'item_code' => $item->code,
                ];

                continue;
            }

            /** @var InventoryMovement $first */
            $first = $itemMovements->first();
            /** @var InventoryMovement $latest */
            $latest = $itemMovements->last();

            // 1. Ownership consistency against immutable movement history
            $ownershipMismatch = $itemMovements->contains(
                static fn (InventoryMovement $m): bool => $m->ownership_type !== $item->ownership_type
            );
            $consignmentOriginMismatch = $item->ownership_type === OwnershipType::CONSIGNMENT
                && $first->movement_type !== InventoryMovementType::CONSIGNMENT_RECEIVED;
            $shopOriginMismatch = $item->ownership_type === OwnershipType::SHOP_OWNED
                && $first->movement_type === InventoryMovementType::CONSIGNMENT_RECEIVED;

            if ($ownershipMismatch || $consignmentOriginMismatch || $shopOriginMismatch) {
                $discrepancies[] = [
                    'type' => 'ITEM_OWNERSHIP_MISMATCH',
                    'gold_item_id' => $item->id,
                    'item_code' => $item->code,
                    'item_ownership_type' => $item->ownership_type->value,
                    'movement_ownership_type' => $latest->ownership_type->value,
                ];
            }

            // 2. Weight and karat integrity against latest movement
            if ((int) $item->weight_mg !== (int) $latest->weight_mg) {
                $discrepancies[] = [
                    'type' => 'ITEM_WEIGHT_MISMATCH',
                    'gold_item_id' => $item->id,
                    'item_code' => $item->code,
                    'item_weight_mg' => (int) $item->weight_mg,
                    'latest_movement_weight_mg' => (int) $latest->weight_mg,
                ];
            }

            if ((int) $item->karat !== (int) $latest->karat) {
                $discrepancies[] = [
                    'type' => 'ITEM_KARAT_MISMATCH',
                    'gold_item_id' => $item->id,
                    'item_code' => $item->code,
                    'item_karat' => (int) $item->karat,
                    'latest_movement_karat' => (int) $latest->karat,
                ];
            }

            // 3. Status consistency against latest movement (detects direct status tampering including sold/melted/returned)
            $expectedStatus = $latest->movement_type->expectedItemStatus();
            if ($expectedStatus === null || $item->status !== $expectedStatus) {
                $isOutflowStatus = in_array($item->status, [
                    GoldItemStatus::SOLD,
                    GoldItemStatus::MELTED_SCRAP,
                    GoldItemStatus::RETURNED_TO_MERCHANT,
                ], true);

                $discrepancies[] = [
                    'type' => $isOutflowStatus ? 'ITEM_MISSING_OUTFLOW_MOVEMENT' : 'ITEM_STATUS_MISMATCH',
                    'gold_item_id' => $item->id,
                    'item_code' => $item->code,
                    'item_status' => $item->status->value,
                    'expected_status' => $expectedStatus?->value,
                    'latest_movement_type' => $latest->movement_type->value,
                ];
            }

            // 4. Location and branch consistency against latest movement
            $expectedBranch = $latest->to_branch_id;
            if ($latest->to_location_type !== $item->location_type || $expectedBranch !== $item->branch_id) {
                $reportedItemBranch = ($authorizedBranchIds === null
                    || $item->branch_id === null
                    || in_array((int) $item->branch_id, $authorizedBranchIds, true))
                    ? $item->branch_id
                    : null;

                $reportedLatestBranch = ($authorizedBranchIds === null
                    || $expectedBranch === null
                    || in_array((int) $expectedBranch, $authorizedBranchIds, true))
                    ? $expectedBranch
                    : null;

                $discrepancies[] = [
                    'type' => 'ITEM_LOCATION_STATE_MISMATCH',
                    'gold_item_id' => $item->id,
                    'item_code' => $item->code,
                    'item_location_type' => $item->location_type->value,
                    'item_branch_id' => $reportedItemBranch,
                    'latest_movement_to_location' => $latest->to_location_type?->value,
                    'latest_movement_to_branch' => $reportedLatestBranch,
                ];
            }

            // 5. Internal item status <-> location & transfer linkage coherence
            $expectedItemLocation = match ($item->status) {
                GoldItemStatus::PENDING_APPROVAL => InventoryLocationType::PENDING_APPROVAL,
                GoldItemStatus::IN_TRANSIT => InventoryLocationType::IN_TRANSIT,
                GoldItemStatus::AVAILABLE => $hasBranches ? InventoryLocationType::BRANCH : InventoryLocationType::SHOP,
                GoldItemStatus::SOLD => InventoryLocationType::SOLD,
                GoldItemStatus::MELTED_SCRAP => InventoryLocationType::WORKSHOP,
                GoldItemStatus::RETURNED_TO_MERCHANT => InventoryLocationType::RETURNED_TO_MERCHANT,
            };

            if ($item->location_type !== $expectedItemLocation) {
                $discrepancies[] = [
                    'type' => 'ITEM_STATUS_LOCATION_INCONSISTENCY',
                    'gold_item_id' => $item->id,
                    'item_code' => $item->code,
                    'item_status' => $item->status->value,
                    'item_location_type' => $item->location_type->value,
                    'expected_location_type' => $expectedItemLocation->value,
                ];
            }

            if ($item->status === GoldItemStatus::IN_TRANSIT) {
                /** @var BranchTransfer|null $transfer */
                $transfer = $item->in_transit_transfer_id !== null ? $transfersById->get($item->in_transit_transfer_id) : null;
                $activeLine = $transfer?->items->firstWhere('gold_item_id', $item->id);
                if ($transfer === null || $activeLine === null || $activeLine->status !== BranchTransferItemStatus::IN_TRANSIT) {
                    $discrepancies[] = [
                        'type' => 'ITEM_IN_TRANSIT_LINK_MISMATCH',
                        'gold_item_id' => $item->id,
                        'item_code' => $item->code,
                        'in_transit_transfer_id' => $item->in_transit_transfer_id,
                    ];
                }
            } elseif ($item->in_transit_transfer_id !== null) {
                $discrepancies[] = [
                    'type' => 'ITEM_IN_TRANSIT_LINK_MISMATCH',
                    'gold_item_id' => $item->id,
                    'item_code' => $item->code,
                    'in_transit_transfer_id' => $item->in_transit_transfer_id,
                ];
            }
        }

        return $discrepancies;
    }

    /**
     * @param  Collection<int, BranchTransfer>  $transfers
     * @param  Collection<int, GoldItem>  $allItems
     * @param  Collection<int, InventoryMovement>  $movements
     * @param  list<int>|null  $authorizedBranchIds
     * @return list<array<string, mixed>>
     */
    private function detectTransferDiscrepancies(
        Collection $transfers,
        Collection $allItems,
        Collection $movements,
        ?array $authorizedBranchIds,
    ): array {
        $discrepancies = [];
        $itemsById = $allItems->keyBy('id');
        $movementsBySourceTransfer = $movements->where('source_type', BranchTransfer::class)->groupBy('source_id');
        $acceptanceMovementsByItem = $movements
            ->where('movement_type', InventoryMovementType::TRANSFER_ACCEPTED)
            ->groupBy('gold_item_id');

        foreach ($transfers as $transfer) {
            if ((int) $transfer->from_branch_id === (int) $transfer->to_branch_id) {
                $discrepancies[] = [
                    'type' => 'TRANSFER_BRANCH_MISMATCH',
                    'transfer_id' => $transfer->id,
                ];
            }

            $inTransitCount = $transfer->items->where('status', BranchTransferItemStatus::IN_TRANSIT)->count();
            $acceptedCount = $transfer->items->where('status', BranchTransferItemStatus::ACCEPTED)->count();
            $cancelledCount = $transfer->items->where('status', BranchTransferItemStatus::CANCELLED)->count();

            $transferMovements = $movementsBySourceTransfer->get($transfer->id, collect());
            $dispatchMovementCount = $transferMovements->where('movement_type', InventoryMovementType::TRANSFER_DISPATCH)->count();
            if ($dispatchMovementCount !== $transfer->items->count()) {
                $discrepancies[] = [
                    'type' => 'TRANSFER_DISPATCH_MOVEMENT_MISMATCH',
                    'transfer_id' => $transfer->id,
                    'transfer_items_count' => $transfer->items->count(),
                    'dispatch_movements_count' => $dispatchMovementCount,
                ];
            }

            if ($transfer->status === BranchTransferStatus::COMPLETED && ($inTransitCount > 0 || $cancelledCount > 0)) {
                $discrepancies[] = [
                    'type' => 'TRANSFER_STATUS_MISMATCH',
                    'transfer_id' => $transfer->id,
                    'transfer_status' => $transfer->status->value,
                    'remaining_in_transit_items' => $inTransitCount,
                ];
            }

            if ($transfer->status === BranchTransferStatus::IN_TRANSIT && ($acceptedCount > 0 || $cancelledCount > 0)) {
                $discrepancies[] = [
                    'type' => 'TRANSFER_PARTIAL_ACCEPTANCE_STATUS_MISMATCH',
                    'transfer_id' => $transfer->id,
                    'accepted_items' => $acceptedCount,
                ];
            }

            if ($transfer->status === BranchTransferStatus::PARTIALLY_ACCEPTED && ($acceptedCount === 0 || $inTransitCount === 0)) {
                $discrepancies[] = [
                    'type' => 'TRANSFER_STATUS_MISMATCH',
                    'transfer_id' => $transfer->id,
                    'transfer_status' => $transfer->status->value,
                    'accepted_items' => $acceptedCount,
                    'remaining_in_transit_items' => $inTransitCount,
                ];
            }

            if ($transfer->status === BranchTransferStatus::CANCELLED) {
                $cancelMovementCount = $transferMovements->where('movement_type', InventoryMovementType::TRANSFER_CANCELLED)->count();
                if ($acceptedCount > 0 || $inTransitCount > 0 || $cancelMovementCount !== $transfer->items->count()) {
                    $discrepancies[] = [
                        'type' => 'TRANSFER_CANCEL_STATE_MISMATCH',
                        'transfer_id' => $transfer->id,
                        'accepted_items' => $acceptedCount,
                        'remaining_in_transit_items' => $inTransitCount,
                        'cancel_movements_count' => $cancelMovementCount,
                    ];
                }
            }

            $transferReceiptIds = $transfer->receipts->pluck('id')->all();
            foreach ($transfer->items as $tItem) {
                /** @var GoldItem|null $goldItem */
                $goldItem = $itemsById->get($tItem->gold_item_id);

                if ($tItem->status === BranchTransferItemStatus::IN_TRANSIT) {
                    if ($goldItem === null
                        || $goldItem->status !== GoldItemStatus::IN_TRANSIT
                        || (int) $goldItem->in_transit_transfer_id !== (int) $transfer->id) {
                        $discrepancies[] = [
                            'type' => 'TRANSFER_ITEM_STATE_MISMATCH',
                            'transfer_id' => $transfer->id,
                            'gold_item_id' => $tItem->gold_item_id,
                            'expected_status' => GoldItemStatus::IN_TRANSIT->value,
                            'actual_item_status' => $authorizedBranchIds === null
                                || ($goldItem !== null && $goldItem->branch_id !== null && in_array((int) $goldItem->branch_id, $authorizedBranchIds, true))
                                ? $goldItem?->status->value
                                : null,
                        ];
                    }
                } elseif ($tItem->status === BranchTransferItemStatus::ACCEPTED) {
                    $hasAcceptMovement = $acceptanceMovementsByItem
                        ->get($tItem->gold_item_id, collect())
                        ->contains(static fn (InventoryMovement $m): bool => in_array((int) $m->source_id, $transferReceiptIds, true));

                    if (! $hasAcceptMovement) {
                        $discrepancies[] = [
                            'type' => 'TRANSFER_ACCEPTANCE_MOVEMENT_MISMATCH',
                            'transfer_id' => $transfer->id,
                            'gold_item_id' => $tItem->gold_item_id,
                        ];
                    }
                }
            }
        }

        return $discrepancies;
    }
}
