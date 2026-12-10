<?php

namespace App\Services\Inventory;

use App\Enums\GoldItemStatus;
use App\Enums\InventoryLocationType;
use App\Enums\InventoryMovementType;
use App\Enums\OwnershipType;
use App\Enums\ScrapLotStatus;
use App\Enums\WastageLimitMode;
use App\Enums\WastageStatus;
use App\Enums\WorkshopOrderStatus;
use App\Enums\WorkshopReceiptStatus;
use App\Exceptions\InventoryException;
use App\Exceptions\TenantContextException;
use App\Models\Branch;
use App\Models\GoldItem;
use App\Models\ScrapGoldLot;
use App\Models\Shop;
use App\Models\User;
use App\Models\WastageRecord;
use App\Models\WorkshopOrder;
use App\Models\WorkshopReceipt;
use App\Services\Audit\AuditLogger;
use App\Support\Math\ExactIntegerMath;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Support\Facades\DB;

/**
 * Canonical top-down row lock acquisition hierarchy across all Workshop operations:
 * shops -> branches (when branch-scoped dispatch) -> scrap_gold_lots -> workshop_orders -> workshop_receipts -> wastage_records -> gold_items (ORDER BY id).
 *
 * Every method resolves shop-scoped parent IDs inside the active transaction, acquires FOR UPDATE
 * locks in strict top-down order without trusting unlocked model state for business decisions,
 * and relies on DB::transaction(..., 3) + ConcurrencyErrorDetector for transient deadlock retries.
 */
class WorkshopService
{
    public function __construct(
        private readonly InventoryMovementRecorder $movementRecorder,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Lock order: shops -> branches (if branched) -> scrap_gold_lots.
     */
    public function dispatchToWorkshop(
        OperatingContext $context,
        ScrapGoldLot $scrapLot,
        array $data,
        User $actor,
    ): WorkshopOrder {
        return DB::transaction(function () use ($context, $scrapLot, $data, $actor): WorkshopOrder {
            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->with('settings')->lockForUpdate()->findOrFail($context->shopId);

            if (! $lockedShop->isOperational()) {
                throw TenantContextException::inactiveShop();
            }

            if ($lockedShop->has_branches) {
                if ($context->branchId === null) {
                    throw InventoryException::invalidBranchForOperation(
                        'Active operating branch is required to dispatch scrap gold to a workshop.'
                    );
                }

                /** @var Branch|null $lockedBranch */
                $lockedBranch = Branch::query()
                    ->where('shop_id', $lockedShop->id)
                    ->where('id', $context->branchId)
                    ->lockForUpdate()
                    ->first();

                if ($lockedBranch === null || ! $lockedBranch->is_active) {
                    throw InventoryException::invalidBranchForOperation(
                        'Operating branch is inactive or does not belong to this shop.'
                    );
                }
            } elseif ($context->branchId !== null) {
                throw InventoryException::invalidBranchForOperation(
                    'Branchless shops cannot dispatch workshop orders under a branch context.'
                );
            }

            /** @var ScrapGoldLot $lockedLot */
            $lockedLot = ScrapGoldLot::query()
                ->where('shop_id', $lockedShop->id)
                ->lockForUpdate()
                ->findOrFail($scrapLot->id);

            if ((int) $lockedLot->shop_id !== (int) $lockedShop->id) {
                throw InventoryException::workshopLineageMismatch(
                    'Scrap gold lot does not belong to the locked shop.'
                );
            }

            if ($lockedLot->ownership_type !== OwnershipType::SHOP_OWNED) {
                throw InventoryException::workshopLineageMismatch(
                    'Only shop-owned scrap gold lots may be dispatched to a workshop.'
                );
            }

            if ((! $lockedShop->has_branches && $lockedLot->branch_id !== null)
                || ($lockedShop->has_branches && $lockedLot->branch_id === null)) {
                throw InventoryException::workshopLineageMismatch(
                    'Scrap gold lot location does not match shop branch configuration.'
                );
            }

            if ($lockedShop->has_branches && (int) $lockedLot->branch_id !== (int) $context->branchId) {
                throw InventoryException::invalidBranchForOperation(
                    'Scrap gold lot does not belong to your active operating branch.'
                );
            }

            $sentWeightMg = (int) $data['sent_weight_mg'];
            if ($lockedLot->available_weight_mg < $sentWeightMg) {
                throw InventoryException::insufficientScrapWeight($lockedLot->available_weight_mg, $sentWeightMg);
            }

            if (! in_array($lockedLot->status, [ScrapLotStatus::AVAILABLE, ScrapLotStatus::PARTIALLY_IN_WORKSHOP], true)) {
                throw InventoryException::workshopLineageMismatch(
                    "Scrap gold lot '{$lockedLot->lot_code}' is not dispatchable in its current status ({$lockedLot->status->value})."
                );
            }

            $newAvailable = $lockedLot->available_weight_mg - $sentWeightMg;
            $newInWorkshop = $lockedLot->in_workshop_weight_mg + $sentWeightMg;

            $lockedLot->update([
                'available_weight_mg' => $newAvailable,
                'in_workshop_weight_mg' => $newInWorkshop,
                'status' => $newAvailable > 0 ? ScrapLotStatus::PARTIALLY_IN_WORKSHOP : ScrapLotStatus::IN_WORKSHOP,
            ]);

            $allowedWastageMg = $this->resolveAllowedWastageMg($lockedShop, $sentWeightMg);

            $order = WorkshopOrder::query()->create([
                'shop_id' => $context->shopId,
                'branch_id' => $lockedLot->branch_id,
                'scrap_lot_id' => $lockedLot->id,
                'order_number' => strtoupper(trim((string) $data['order_number'])),
                'workshop_name' => trim((string) $data['workshop_name']),
                'karat' => $lockedLot->karat,
                'sent_weight_mg' => $sentWeightMg,
                'allowed_wastage_mg' => $allowedWastageMg,
                'status' => WorkshopOrderStatus::DISPATCHED,
                'dispatched_by' => $actor->id,
                'dispatched_at' => now(),
                'notes' => $data['notes'] ?? null,
            ]);

            $fromLocation = $lockedLot->branch_id !== null
                ? InventoryLocationType::BRANCH
                : InventoryLocationType::SHOP;

            $this->movementRecorder->record(
                shopId: $context->shopId,
                type: InventoryMovementType::WORKSHOP_DISPATCH,
                ownership: OwnershipType::SHOP_OWNED,
                karat: $order->karat,
                weightMg: $sentWeightMg,
                source: $order,
                actor: $actor,
                scrapLotId: $lockedLot->id,
                fromType: $fromLocation,
                fromBranchId: $lockedLot->branch_id,
                toType: InventoryLocationType::WORKSHOP,
                metadata: ['order_number' => $order->order_number],
            );

            $this->auditLogger->log(
                action: 'inventory.workshop_dispatched',
                auditable: $order,
                shopId: $context->shopId,
                branchId: $order->branch_id,
                actor: $actor,
                newValues: $order->only(['order_number', 'scrap_lot_id', 'sent_weight_mg', 'allowed_wastage_mg', 'status']),
            );

            return $order->fresh(['scrapLot', 'branch']);
        }, 3);
    }

    /**
     * Lock order: shops -> scrap_gold_lots -> workshop_orders.
     */
    public function receiveFromWorkshop(
        OperatingContext $context,
        WorkshopOrder $order,
        array $data,
        User $actor,
    ): WorkshopReceipt {
        return DB::transaction(function () use ($context, $order, $data, $actor): WorkshopReceipt {
            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->with('settings')->lockForUpdate()->findOrFail($context->shopId);

            if (! $lockedShop->isOperational()) {
                throw TenantContextException::inactiveShop();
            }

            if (! $lockedShop->has_branches && $context->isBranchScoped()) {
                throw InventoryException::invalidBranchForOperation(
                    'Branchless shops cannot receive workshop orders under a branch context.'
                );
            }

            // Resolve immutable parent scrap_lot_id from shop-scoped DB row inside transaction before locking top-down.
            $orderRef = WorkshopOrder::query()
                ->where('shop_id', $context->shopId)
                ->findOrFail($order->id, ['id', 'scrap_lot_id']);

            /** @var ScrapGoldLot $lockedLot */
            $lockedLot = ScrapGoldLot::query()
                ->where('shop_id', $context->shopId)
                ->lockForUpdate()
                ->findOrFail($orderRef->scrap_lot_id);

            /** @var WorkshopOrder $lockedOrder */
            $lockedOrder = WorkshopOrder::query()
                ->where('shop_id', $context->shopId)
                ->lockForUpdate()
                ->findOrFail($orderRef->id);

            if ((int) $lockedOrder->shop_id !== $context->shopId
                || (int) $lockedLot->shop_id !== $context->shopId
                || (int) $lockedOrder->scrap_lot_id !== (int) $lockedLot->id) {
                throw InventoryException::workshopLineageMismatch(
                    'Locked workshop order does not match expected shop or source scrap gold lot.'
                );
            }

            if ($lockedLot->branch_id !== $lockedOrder->branch_id) {
                throw InventoryException::workshopLineageMismatch(
                    'Workshop order branch does not match its source scrap gold lot branch.'
                );
            }

            if ($lockedLot->ownership_type !== OwnershipType::SHOP_OWNED) {
                throw InventoryException::workshopLineageMismatch(
                    'Source scrap gold lot does not carry expected shop_owned ownership.'
                );
            }

            if ((! $lockedShop->has_branches && $lockedOrder->branch_id !== null)
                || ($lockedShop->has_branches && $lockedOrder->branch_id === null)) {
                throw InventoryException::workshopLineageMismatch(
                    'Workshop order branch state conflicts with the shop branch configuration.'
                );
            }

            if ($lockedShop->has_branches && $context->isBranchScoped() && (int) $lockedOrder->branch_id !== (int) $context->branchId) {
                throw InventoryException::invalidBranchForOperation(
                    'Workshop order belongs to a different branch than your active operating context.'
                );
            }

            if ($lockedOrder->status !== WorkshopOrderStatus::DISPATCHED) {
                throw InventoryException::workshopOrderNotDispatched();
            }

            $returnedItemsInput = $data['items'];
            $returnedWeightMg = 0;
            foreach ($returnedItemsInput as $itemInput) {
                $itemKarat = isset($itemInput['karat']) ? (int) $itemInput['karat'] : (int) $lockedOrder->karat;
                if ($itemKarat !== (int) $lockedOrder->karat) {
                    throw InventoryException::workshopKaratMismatch(
                        itemCode: strtoupper(trim((string) $itemInput['code'])),
                        expectedKarat: (int) $lockedOrder->karat,
                        actualKarat: $itemKarat,
                    );
                }

                $returnedWeightMg += (int) $itemInput['weight_mg'];
            }

            if ($returnedWeightMg > $lockedOrder->sent_weight_mg) {
                throw InventoryException::returnedWeightExceedsSentWeight($returnedWeightMg, $lockedOrder->sent_weight_mg);
            }

            if ((int) $lockedLot->in_workshop_weight_mg < (int) $lockedOrder->sent_weight_mg) {
                throw InventoryException::insufficientInWorkshopWeight(
                    inWorkshopMg: (int) $lockedLot->in_workshop_weight_mg,
                    sentMg: (int) $lockedOrder->sent_weight_mg,
                );
            }

            $wastageMg = $lockedOrder->sent_weight_mg - $returnedWeightMg;
            $requireApproval = (bool) ($lockedShop->settings?->require_owner_approval_above_wastage ?? true);
            $exceedsThreshold = $requireApproval && ($wastageMg > $lockedOrder->allowed_wastage_mg);

            $remainingInWorkshop = (int) $lockedLot->in_workshop_weight_mg - (int) $lockedOrder->sent_weight_mg;
            $lockedLot->update([
                'in_workshop_weight_mg' => $remainingInWorkshop,
                'status' => match (true) {
                    $remainingInWorkshop > 0 => ScrapLotStatus::PARTIALLY_IN_WORKSHOP,
                    $lockedLot->available_weight_mg > 0 => ScrapLotStatus::AVAILABLE,
                    default => ScrapLotStatus::DEPLETED,
                },
            ]);

            $receiptStatus = $exceedsThreshold
                ? WorkshopReceiptStatus::PENDING_OWNER_APPROVAL
                : WorkshopReceiptStatus::APPROVED;

            $orderStatus = $exceedsThreshold
                ? WorkshopOrderStatus::PENDING_OWNER_APPROVAL
                : WorkshopOrderStatus::COMPLETED;

            $wastageStatus = $exceedsThreshold
                ? WastageStatus::PENDING_APPROVAL
                : WastageStatus::AUTO_APPROVED;

            $lockedOrder->update([
                'status' => $orderStatus,
                'completed_at' => $exceedsThreshold ? null : now(),
            ]);

            $receipt = WorkshopReceipt::query()->create([
                'shop_id' => $context->shopId,
                'branch_id' => $lockedOrder->branch_id,
                'workshop_order_id' => $lockedOrder->id,
                'receipt_number' => strtoupper(trim((string) $data['receipt_number'])),
                'returned_weight_mg' => $returnedWeightMg,
                'wastage_mg' => $wastageMg,
                'status' => $receiptStatus,
                'received_by' => $actor->id,
                'received_at' => now(),
                'notes' => $data['notes'] ?? null,
            ]);

            $wastageRecord = WastageRecord::query()->create([
                'shop_id' => $context->shopId,
                'branch_id' => $lockedOrder->branch_id,
                'workshop_order_id' => $lockedOrder->id,
                'workshop_receipt_id' => $receipt->id,
                'karat' => $lockedOrder->karat,
                'wastage_mg' => $wastageMg,
                'allowed_wastage_mg' => $lockedOrder->allowed_wastage_mg,
                'status' => $wastageStatus,
                'approved_by' => $exceedsThreshold ? null : $actor->id,
                'approved_at' => $exceedsThreshold ? null : now(),
            ]);

            $targetLocation = $exceedsThreshold
                ? InventoryLocationType::PENDING_APPROVAL
                : ($lockedOrder->branch_id !== null ? InventoryLocationType::BRANCH : InventoryLocationType::SHOP);

            $targetStatus = $exceedsThreshold
                ? GoldItemStatus::PENDING_APPROVAL
                : GoldItemStatus::AVAILABLE;

            $movementType = $exceedsThreshold
                ? InventoryMovementType::WORKSHOP_RETURN_PENDING
                : InventoryMovementType::WORKSHOP_RETURN_APPROVED;

            foreach ($returnedItemsInput as $itemInput) {
                $item = GoldItem::query()->create([
                    'shop_id' => $context->shopId,
                    'code' => strtoupper(trim((string) $itemInput['code'])),
                    'name' => trim((string) $itemInput['name']),
                    'karat' => (int) $lockedOrder->karat,
                    'weight_mg' => (int) $itemInput['weight_mg'],
                    'price_piasters' => isset($itemInput['price_piasters']) ? (int) $itemInput['price_piasters'] : null,
                    'ownership_type' => OwnershipType::SHOP_OWNED,
                    'status' => $targetStatus,
                    'location_type' => $targetLocation,
                    'branch_id' => $lockedOrder->branch_id,
                    'source_scrap_lot_id' => $lockedLot->id,
                    'workshop_order_id' => $lockedOrder->id,
                    'workshop_receipt_id' => $receipt->id,
                    'created_by' => $actor->id,
                ]);

                $this->movementRecorder->record(
                    shopId: $context->shopId,
                    type: $movementType,
                    ownership: OwnershipType::SHOP_OWNED,
                    karat: $item->karat,
                    weightMg: $item->weight_mg,
                    source: $receipt,
                    actor: $actor,
                    goldItemId: $item->id,
                    fromType: InventoryLocationType::WORKSHOP,
                    toType: $targetLocation,
                    toBranchId: $lockedOrder->branch_id,
                    metadata: ['item_code' => $item->code, 'order_number' => $lockedOrder->order_number],
                );
            }

            if (! $exceedsThreshold && $wastageMg > 0) {
                $this->movementRecorder->record(
                    shopId: $context->shopId,
                    type: InventoryMovementType::WORKSHOP_WASTAGE,
                    ownership: OwnershipType::SHOP_OWNED,
                    karat: $lockedOrder->karat,
                    weightMg: $wastageMg,
                    source: $wastageRecord,
                    actor: $actor,
                    scrapLotId: $lockedLot->id,
                    fromType: InventoryLocationType::WORKSHOP,
                    toType: InventoryLocationType::WASTAGE,
                    metadata: ['auto_approved' => true],
                );
            }

            $this->auditLogger->log(
                action: 'inventory.workshop_received',
                auditable: $receipt,
                shopId: $context->shopId,
                branchId: $lockedOrder->branch_id,
                actor: $actor,
                newValues: [
                    'receipt_number' => $receipt->receipt_number,
                    'returned_weight_mg' => $returnedWeightMg,
                    'wastage_mg' => $wastageMg,
                    'allowed_wastage_mg' => $lockedOrder->allowed_wastage_mg,
                    'status' => $receiptStatus->value,
                ],
            );

            return $receipt->fresh(['workshopOrder', 'wastageRecord', 'items']);
        }, 3);
    }

    /**
     * Lock order: shops -> scrap_gold_lots -> workshop_orders -> workshop_receipts -> wastage_records -> gold_items (ORDER BY id).
     */
    public function approveWastage(
        OperatingContext $context,
        WastageRecord $wastage,
        ?string $notes,
        User $actor,
    ): WastageRecord {
        return DB::transaction(function () use ($context, $wastage, $notes, $actor): WastageRecord {
            // 1. Lock parent Shop row first in canonical hierarchy.
            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->lockForUpdate()->findOrFail($context->shopId);

            if (! $lockedShop->isOperational()) {
                throw TenantContextException::inactiveShop();
            }

            // Resolve immutable foreign key lineage scoped strictly to this shop before acquiring remaining locks top-down.
            $wastageRef = WastageRecord::query()
                ->where('shop_id', $lockedShop->id)
                ->findOrFail($wastage->id, ['id', 'workshop_order_id', 'workshop_receipt_id']);

            $orderRef = WorkshopOrder::query()
                ->where('shop_id', $lockedShop->id)
                ->findOrFail($wastageRef->workshop_order_id, ['id', 'scrap_lot_id']);

            // 2. Lock ScrapGoldLot
            /** @var ScrapGoldLot $lockedLot */
            $lockedLot = ScrapGoldLot::query()
                ->where('shop_id', $lockedShop->id)
                ->lockForUpdate()
                ->findOrFail($orderRef->scrap_lot_id);

            // 3. Lock WorkshopOrder
            /** @var WorkshopOrder $lockedOrder */
            $lockedOrder = WorkshopOrder::query()
                ->where('shop_id', $lockedShop->id)
                ->lockForUpdate()
                ->findOrFail($orderRef->id);

            // 4. Lock WorkshopReceipt
            /** @var WorkshopReceipt $lockedReceipt */
            $lockedReceipt = WorkshopReceipt::query()
                ->where('shop_id', $lockedShop->id)
                ->lockForUpdate()
                ->findOrFail($wastageRef->workshop_receipt_id);

            // 5. Lock WastageRecord
            /** @var WastageRecord $lockedWastage */
            $lockedWastage = WastageRecord::query()
                ->where('shop_id', $lockedShop->id)
                ->lockForUpdate()
                ->findOrFail($wastageRef->id);

            if ((int) $lockedLot->shop_id !== (int) $lockedShop->id
                || (int) $lockedOrder->shop_id !== (int) $lockedShop->id
                || (int) $lockedReceipt->shop_id !== (int) $lockedShop->id
                || (int) $lockedWastage->shop_id !== (int) $lockedShop->id
                || (int) $lockedOrder->scrap_lot_id !== (int) $lockedLot->id
                || (int) $lockedReceipt->workshop_order_id !== (int) $lockedOrder->id
                || (int) $lockedWastage->workshop_receipt_id !== (int) $lockedReceipt->id
                || (int) $lockedWastage->workshop_order_id !== (int) $lockedOrder->id
                || $lockedLot->branch_id !== $lockedOrder->branch_id
                || $lockedOrder->branch_id !== $lockedReceipt->branch_id
                || $lockedOrder->branch_id !== $lockedWastage->branch_id) {
                throw InventoryException::workshopLineageMismatch(
                    'Wastage record lineage across scrap lot, workshop order, and receipt is inconsistent.'
                );
            }

            if ($lockedLot->ownership_type !== OwnershipType::SHOP_OWNED) {
                throw InventoryException::workshopLineageMismatch(
                    'Source scrap gold lot does not carry expected shop_owned ownership.'
                );
            }

            if ((! $lockedShop->has_branches && $lockedOrder->branch_id !== null)
                || ($lockedShop->has_branches && $lockedOrder->branch_id === null)) {
                throw InventoryException::workshopLineageMismatch(
                    'Workshop order branch state conflicts with the locked shop branch configuration.'
                );
            }

            if ((! $lockedShop->has_branches && $context->isBranchScoped())
                || ($lockedShop->has_branches && $context->isBranchScoped() && (int) $lockedOrder->branch_id !== (int) $context->branchId)) {
                throw InventoryException::invalidBranchForOperation(
                    'Wastage record belongs to a different branch than your active operating context.'
                );
            }

            if ($lockedWastage->status !== WastageStatus::PENDING_APPROVAL) {
                throw InventoryException::wastageAlreadyApproved();
            }

            if ($lockedOrder->status !== WorkshopOrderStatus::PENDING_OWNER_APPROVAL
                || $lockedReceipt->status !== WorkshopReceiptStatus::PENDING_OWNER_APPROVAL) {
                throw InventoryException::workshopLineageMismatch(
                    'Workshop order or receipt is not in pending_owner_approval state.'
                );
            }

            // 6. Lock GoldItems deterministically by primary key ascending
            $items = GoldItem::query()
                ->where('shop_id', $lockedShop->id)
                ->where('workshop_receipt_id', $lockedReceipt->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ((int) $lockedReceipt->returned_weight_mg > 0 && $items->isEmpty()) {
                throw InventoryException::workshopLineageMismatch(
                    'Workshop receipt is missing expected pending gold items.'
                );
            }

            foreach ($items as $item) {
                if ((int) $item->shop_id !== (int) $lockedShop->id
                    || (int) $item->workshop_order_id !== (int) $lockedOrder->id
                    || (int) $item->workshop_receipt_id !== (int) $lockedReceipt->id
                    || (int) $item->source_scrap_lot_id !== (int) $lockedLot->id
                    || $item->ownership_type !== OwnershipType::SHOP_OWNED
                    || $item->branch_id !== $lockedOrder->branch_id
                    || $item->status !== GoldItemStatus::PENDING_APPROVAL
                    || $item->location_type !== InventoryLocationType::PENDING_APPROVAL) {
                    throw InventoryException::workshopLineageMismatch(
                        "Gold item '{$item->code}' state or lineage is inconsistent with pending workshop approval."
                    );
                }
            }

            if ((int) $items->sum('weight_mg') !== (int) $lockedReceipt->returned_weight_mg) {
                throw InventoryException::workshopLineageMismatch(
                    'Pending gold item weights do not match locked workshop receipt returned weight.'
                );
            }

            $lockedWastage->update([
                'status' => WastageStatus::APPROVED,
                'approved_by' => $actor->id,
                'approved_at' => now(),
                'approval_notes' => $notes,
            ]);

            $lockedReceipt->update([
                'status' => WorkshopReceiptStatus::APPROVED,
            ]);

            $lockedOrder->update([
                'status' => WorkshopOrderStatus::COMPLETED,
                'completed_at' => now(),
            ]);

            $targetLocation = $lockedOrder->branch_id !== null
                ? InventoryLocationType::BRANCH
                : InventoryLocationType::SHOP;

            foreach ($items as $item) {
                $item->update([
                    'status' => GoldItemStatus::AVAILABLE,
                    'location_type' => $targetLocation,
                    'branch_id' => $lockedOrder->branch_id,
                ]);

                $this->movementRecorder->record(
                    shopId: $context->shopId,
                    type: InventoryMovementType::WORKSHOP_RETURN_APPROVED,
                    ownership: OwnershipType::SHOP_OWNED,
                    karat: $item->karat,
                    weightMg: $item->weight_mg,
                    source: $lockedWastage,
                    actor: $actor,
                    goldItemId: $item->id,
                    fromType: InventoryLocationType::PENDING_APPROVAL,
                    fromBranchId: $lockedOrder->branch_id,
                    toType: $targetLocation,
                    toBranchId: $lockedOrder->branch_id,
                    metadata: ['item_code' => $item->code, 'workshop_receipt_id' => $lockedReceipt->id],
                );
            }

            if ($lockedWastage->wastage_mg > 0) {
                $this->movementRecorder->record(
                    shopId: $context->shopId,
                    type: InventoryMovementType::WORKSHOP_WASTAGE,
                    ownership: OwnershipType::SHOP_OWNED,
                    karat: $lockedWastage->karat,
                    weightMg: $lockedWastage->wastage_mg,
                    source: $lockedWastage,
                    actor: $actor,
                    scrapLotId: $lockedLot->id,
                    fromType: InventoryLocationType::WORKSHOP,
                    toType: InventoryLocationType::WASTAGE,
                    metadata: ['approved_by' => $actor->id, 'workshop_order_id' => $lockedOrder->id],
                );
            }

            $this->auditLogger->log(
                action: 'inventory.wastage_approved',
                auditable: $lockedWastage,
                shopId: $context->shopId,
                branchId: $lockedOrder->branch_id,
                actor: $actor,
                oldValues: ['status' => WastageStatus::PENDING_APPROVAL->value],
                newValues: [
                    'status' => WastageStatus::APPROVED->value,
                    'wastage_mg' => $lockedWastage->wastage_mg,
                    'activated_item_ids' => $items->pluck('id')->all(),
                ],
            );

            return $lockedWastage->fresh(['workshopOrder', 'workshopReceipt.items', 'approver']);
        }, 3);
    }

    private function resolveAllowedWastageMg(Shop $shop, int $sentWeightMg): int
    {
        $configured = (int) ($shop->settings?->allowed_wastage_mg ?? 200);
        $mode = $shop->settings?->wastage_limit_mode ?? WastageLimitMode::FIXED_MG;

        if ($mode === WastageLimitMode::PER_GRAM_MG) {
            return ExactIntegerMath::multiplyDivideHalfUp($sentWeightMg, $configured, 1000);
        }

        return $configured;
    }
}
