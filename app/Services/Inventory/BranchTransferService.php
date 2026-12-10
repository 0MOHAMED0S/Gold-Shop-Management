<?php

namespace App\Services\Inventory;

use App\Enums\BranchTransferItemStatus;
use App\Enums\BranchTransferStatus;
use App\Enums\GoldItemStatus;
use App\Enums\InventoryLocationType;
use App\Enums\InventoryMovementType;
use App\Exceptions\InventoryException;
use App\Models\Branch;
use App\Models\BranchTransfer;
use App\Models\BranchTransferItem;
use App\Models\BranchTransferReceipt;
use App\Models\BranchTransferReceiptItem;
use App\Models\GoldItem;
use App\Models\Shop;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Support\Facades\DB;

/**
 * Canonical top-down row lock acquisition hierarchy for inter-branch transfers:
 * shops -> branches (ORDER BY id) -> branch_transfers -> branch_transfer_items (ORDER BY id) -> gold_items (ORDER BY id).
 *
 * All validations are performed authoritatively after acquiring row locks inside the transaction so concurrent
 * shop or branch changes cannot cause stale reads, and distinct shops never serialize against each other.
 */
class BranchTransferService
{
    public function __construct(
        private readonly InventoryMovementRecorder $movementRecorder,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Lock order: shops -> branches (ORDER BY id) -> gold_items (ORDER BY id).
     */
    public function createTransfer(OperatingContext $context, array $data, User $actor): BranchTransfer
    {
        if (! $context->hasBranches || $context->branchId === null) {
            throw InventoryException::branchTransferRequiresBranchedShop();
        }

        $fromBranchId = (int) $context->branchId;
        $toBranchId = (int) $data['to_branch_id'];

        if ($fromBranchId === $toBranchId) {
            throw InventoryException::sameSourceAndDestinationBranch();
        }

        $itemIds = array_values(array_unique(array_map('intval', $data['item_ids'])));
        sort($itemIds);

        return DB::transaction(function () use ($context, $data, $actor, $fromBranchId, $toBranchId, $itemIds): BranchTransfer {
            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->lockForUpdate()->findOrFail($context->shopId);
            if (! $lockedShop->has_branches) {
                throw InventoryException::branchTransferRequiresBranchedShop();
            }

            $branchPair = [$fromBranchId, $toBranchId];
            sort($branchPair);

            $branches = Branch::query()
                ->where('shop_id', $context->shopId)
                ->where('is_active', true)
                ->whereIn('id', $branchPair)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($branches->count() !== 2) {
                throw InventoryException::invalidBranchForOperation('Destination branch is inactive or belongs to another shop.');
            }

            $items = GoldItem::query()
                ->where('shop_id', $context->shopId)
                ->whereIn('id', $itemIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($items->count() !== count($itemIds)) {
                $missing = array_diff($itemIds, $items->pluck('id')->all());
                throw InventoryException::itemNotAvailable((string) reset($missing), 'not_found');
            }

            foreach ($items as $item) {
                $item->assertAvailableForSaleOrTransfer($context);
            }

            $transfer = BranchTransfer::query()->create([
                'shop_id' => $context->shopId,
                'transfer_number' => strtoupper(trim((string) $data['transfer_number'])),
                'from_branch_id' => $fromBranchId,
                'to_branch_id' => $toBranchId,
                'status' => BranchTransferStatus::IN_TRANSIT,
                'notes' => $data['notes'] ?? null,
                'created_by' => $actor->id,
                'dispatched_at' => now(),
            ]);

            foreach ($items as $item) {
                BranchTransferItem::query()->create([
                    'shop_id' => $context->shopId,
                    'branch_transfer_id' => $transfer->id,
                    'gold_item_id' => $item->id,
                    'weight_mg' => $item->weight_mg,
                    'status' => BranchTransferItemStatus::IN_TRANSIT,
                ]);

                $item->update([
                    'status' => GoldItemStatus::IN_TRANSIT,
                    'location_type' => InventoryLocationType::IN_TRANSIT,
                    'branch_id' => null,
                    'in_transit_transfer_id' => $transfer->id,
                ]);

                $this->movementRecorder->record(
                    shopId: $context->shopId,
                    type: InventoryMovementType::TRANSFER_DISPATCH,
                    ownership: $item->ownership_type,
                    karat: $item->karat,
                    weightMg: $item->weight_mg,
                    source: $transfer,
                    actor: $actor,
                    goldItemId: $item->id,
                    fromType: InventoryLocationType::BRANCH,
                    fromBranchId: $fromBranchId,
                    toType: InventoryLocationType::IN_TRANSIT,
                    metadata: [
                        'transfer_number' => $transfer->transfer_number,
                        'to_branch_id' => $toBranchId,
                    ],
                );
            }

            $this->auditLogger->log(
                action: 'inventory.transfer_dispatched',
                auditable: $transfer,
                shopId: $context->shopId,
                branchId: $fromBranchId,
                actor: $actor,
                newValues: [
                    'transfer_number' => $transfer->transfer_number,
                    'from_branch_id' => $fromBranchId,
                    'to_branch_id' => $toBranchId,
                    'item_ids' => $itemIds,
                ],
            );

            return $transfer->fresh(['fromBranch', 'toBranch', 'items.goldItem.inTransitTransfer:id,shop_id,from_branch_id,to_branch_id']);
        }, 3);
    }

    /**
     * Lock order: shops -> branches (ORDER BY id) -> branch_transfers -> branch_transfer_items (ORDER BY id) -> gold_items (ORDER BY id).
     */
    public function acceptItems(
        OperatingContext $context,
        BranchTransfer $transfer,
        array $data,
        User $actor,
    ): BranchTransferReceipt {
        $acceptItemIds = array_values(array_unique(array_map('intval', $data['item_ids'])));
        sort($acceptItemIds);

        return DB::transaction(function () use ($context, $transfer, $data, $actor, $acceptItemIds): BranchTransferReceipt {
            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->lockForUpdate()->findOrFail($context->shopId);
            if (! $lockedShop->has_branches) {
                throw InventoryException::branchTransferRequiresBranchedShop();
            }

            $transferRef = BranchTransfer::query()
                ->where('shop_id', $context->shopId)
                ->findOrFail($transfer->id, ['id', 'from_branch_id', 'to_branch_id']);

            $branchPair = [(int) $transferRef->from_branch_id, (int) $transferRef->to_branch_id];
            sort($branchPair);

            $lockedBranches = Branch::query()
                ->where('shop_id', $context->shopId)
                ->whereIn('id', $branchPair)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            /** @var BranchTransfer $lockedTransfer */
            $lockedTransfer = BranchTransfer::query()
                ->where('shop_id', $context->shopId)
                ->lockForUpdate()
                ->findOrFail($transferRef->id);

            if ((int) $lockedTransfer->from_branch_id !== (int) $transferRef->from_branch_id
                || (int) $lockedTransfer->to_branch_id !== (int) $transferRef->to_branch_id) {
                throw InventoryException::transferLineageMismatch(
                    'Branch transfer branch references changed concurrently and failed post-lock validation.'
                );
            }

            if ((int) $lockedTransfer->from_branch_id === (int) $lockedTransfer->to_branch_id) {
                throw InventoryException::sameSourceAndDestinationBranch();
            }

            /** @var Branch|null $fromBranch */
            $fromBranch = $lockedBranches->get((int) $lockedTransfer->from_branch_id);
            /** @var Branch|null $toBranch */
            $toBranch = $lockedBranches->get((int) $lockedTransfer->to_branch_id);

            if ($fromBranch === null || $toBranch === null || ! $toBranch->is_active) {
                throw InventoryException::invalidBranchForOperation(
                    'Transfer source or destination branch is inactive or does not belong to this shop.'
                );
            }

            if ($context->isBranchScoped() && (int) $context->branchId !== (int) $lockedTransfer->to_branch_id) {
                throw InventoryException::invalidBranchForOperation(
                    'Transfer items can only be accepted while operating in the destination branch.'
                );
            }

            if (! in_array($lockedTransfer->status, [
                BranchTransferStatus::IN_TRANSIT,
                BranchTransferStatus::PARTIALLY_ACCEPTED,
            ], true)) {
                throw InventoryException::transferAlreadyFinalized($lockedTransfer->status->value);
            }

            $transferItems = BranchTransferItem::query()
                ->where('shop_id', $context->shopId)
                ->where('branch_transfer_id', $lockedTransfer->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('gold_item_id');

            $lockedGoldItems = GoldItem::query()
                ->where('shop_id', $context->shopId)
                ->whereIn('id', $acceptItemIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($acceptItemIds as $goldItemId) {
                /** @var BranchTransferItem|null $tItem */
                $tItem = $transferItems->get($goldItemId);
                if ($tItem === null) {
                    throw InventoryException::transferItemNotInTransfer($goldItemId);
                }

                /** @var GoldItem|null $gItem */
                $gItem = $lockedGoldItems->get($goldItemId);
                if ($gItem === null) {
                    throw InventoryException::transferItemNotInTransfer($goldItemId);
                }

                if ($tItem->status !== BranchTransferItemStatus::IN_TRANSIT) {
                    throw InventoryException::transferItemAlreadyAccepted($gItem->code);
                }

                if ($gItem->status !== GoldItemStatus::IN_TRANSIT
                    || (int) $gItem->in_transit_transfer_id !== (int) $lockedTransfer->id) {
                    throw InventoryException::transferLineageMismatch(
                        "Gold item '{$gItem->code}' in-transit linkage does not match locked transfer #{$lockedTransfer->id}."
                    );
                }
            }

            $receipt = BranchTransferReceipt::query()->create([
                'shop_id' => $context->shopId,
                'branch_transfer_id' => $lockedTransfer->id,
                'branch_id' => $lockedTransfer->to_branch_id,
                'receipt_number' => strtoupper(trim((string) $data['receipt_number'])),
                'notes' => $data['notes'] ?? null,
                'received_by' => $actor->id,
                'received_at' => now(),
            ]);

            foreach ($acceptItemIds as $goldItemId) {
                /** @var BranchTransferItem $tItem */
                $tItem = $transferItems->get($goldItemId);
                /** @var GoldItem $gItem */
                $gItem = $lockedGoldItems->get($goldItemId);

                $tItem->update([
                    'status' => BranchTransferItemStatus::ACCEPTED,
                    'accepted_by' => $actor->id,
                    'accepted_at' => now(),
                ]);

                BranchTransferReceiptItem::query()->create([
                    'shop_id' => $context->shopId,
                    'branch_transfer_receipt_id' => $receipt->id,
                    'branch_transfer_id' => $lockedTransfer->id,
                    'branch_transfer_item_id' => $tItem->id,
                    'gold_item_id' => $gItem->id,
                    'weight_mg' => $gItem->weight_mg,
                ]);

                $gItem->update([
                    'status' => GoldItemStatus::AVAILABLE,
                    'location_type' => InventoryLocationType::BRANCH,
                    'branch_id' => $lockedTransfer->to_branch_id,
                    'in_transit_transfer_id' => null,
                ]);

                $this->movementRecorder->record(
                    shopId: $context->shopId,
                    type: InventoryMovementType::TRANSFER_ACCEPTED,
                    ownership: $gItem->ownership_type,
                    karat: $gItem->karat,
                    weightMg: $gItem->weight_mg,
                    source: $receipt,
                    actor: $actor,
                    goldItemId: $gItem->id,
                    fromType: InventoryLocationType::IN_TRANSIT,
                    toType: InventoryLocationType::BRANCH,
                    toBranchId: $lockedTransfer->to_branch_id,
                    metadata: [
                        'transfer_number' => $lockedTransfer->transfer_number,
                        'receipt_number' => $receipt->receipt_number,
                    ],
                );
            }

            $remainingInTransit = $transferItems->filter(
                static fn (BranchTransferItem $item): bool => $item->status === BranchTransferItemStatus::IN_TRANSIT
            )->count();

            $lockedTransfer->update([
                'status' => $remainingInTransit === 0
                    ? BranchTransferStatus::COMPLETED
                    : BranchTransferStatus::PARTIALLY_ACCEPTED,
            ]);

            $this->auditLogger->log(
                action: 'inventory.transfer_items_accepted',
                auditable: $receipt,
                shopId: $context->shopId,
                branchId: $lockedTransfer->to_branch_id,
                actor: $actor,
                newValues: [
                    'transfer_id' => $lockedTransfer->id,
                    'transfer_status' => $lockedTransfer->status->value,
                    'receipt_number' => $receipt->receipt_number,
                    'accepted_item_ids' => $acceptItemIds,
                ],
            );

            return $receipt->fresh(['transfer.items.goldItem.inTransitTransfer:id,shop_id,from_branch_id,to_branch_id', 'items.goldItem.inTransitTransfer:id,shop_id,from_branch_id,to_branch_id', 'branch']);
        }, 3);
    }

    /**
     * Lock order: shops -> branches (ORDER BY id) -> branch_transfers -> branch_transfer_items (ORDER BY id) -> gold_items (ORDER BY id).
     */
    public function cancelTransfer(
        OperatingContext $context,
        BranchTransfer $transfer,
        ?string $reason,
        User $actor,
    ): BranchTransfer {
        return DB::transaction(function () use ($context, $transfer, $reason, $actor): BranchTransfer {
            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->lockForUpdate()->findOrFail($context->shopId);
            if (! $lockedShop->has_branches) {
                throw InventoryException::branchTransferRequiresBranchedShop();
            }

            $transferRef = BranchTransfer::query()
                ->where('shop_id', $context->shopId)
                ->findOrFail($transfer->id, ['id', 'from_branch_id', 'to_branch_id']);

            $branchPair = [(int) $transferRef->from_branch_id, (int) $transferRef->to_branch_id];
            sort($branchPair);

            $lockedBranches = Branch::query()
                ->where('shop_id', $context->shopId)
                ->whereIn('id', $branchPair)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            /** @var BranchTransfer $lockedTransfer */
            $lockedTransfer = BranchTransfer::query()
                ->where('shop_id', $context->shopId)
                ->lockForUpdate()
                ->findOrFail($transferRef->id);

            if ((int) $lockedTransfer->from_branch_id !== (int) $transferRef->from_branch_id
                || (int) $lockedTransfer->to_branch_id !== (int) $transferRef->to_branch_id) {
                throw InventoryException::transferLineageMismatch(
                    'Branch transfer branch references changed concurrently and failed post-lock validation.'
                );
            }

            if ((int) $lockedTransfer->from_branch_id === (int) $lockedTransfer->to_branch_id) {
                throw InventoryException::sameSourceAndDestinationBranch();
            }

            /** @var Branch|null $fromBranch */
            $fromBranch = $lockedBranches->get((int) $lockedTransfer->from_branch_id);
            /** @var Branch|null $toBranch */
            $toBranch = $lockedBranches->get((int) $lockedTransfer->to_branch_id);

            if ($fromBranch === null || $toBranch === null || ! $fromBranch->is_active) {
                throw InventoryException::invalidBranchForOperation(
                    'Transfer source branch is inactive or branches do not belong to this shop.'
                );
            }

            if ($context->isBranchScoped() && (int) $context->branchId !== (int) $lockedTransfer->from_branch_id) {
                throw InventoryException::invalidBranchForOperation(
                    'Transfer can only be cancelled from the source branch or by an authorized shop-wide user.'
                );
            }

            $transferItems = BranchTransferItem::query()
                ->where('shop_id', $context->shopId)
                ->where('branch_transfer_id', $lockedTransfer->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($lockedTransfer->status === BranchTransferStatus::PARTIALLY_ACCEPTED
                || $transferItems->contains(static fn (BranchTransferItem $i): bool => $i->status === BranchTransferItemStatus::ACCEPTED)) {
                throw InventoryException::transferAlreadyPartiallyAccepted();
            }

            if ($lockedTransfer->status !== BranchTransferStatus::IN_TRANSIT) {
                throw InventoryException::transferAlreadyFinalized($lockedTransfer->status->value);
            }

            $goldItemIds = $transferItems->pluck('gold_item_id')->sort()->values()->all();
            $goldItems = GoldItem::query()
                ->where('shop_id', $context->shopId)
                ->whereIn('id', $goldItemIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($transferItems as $tItem) {
                /** @var GoldItem|null $gItem */
                $gItem = $goldItems->get($tItem->gold_item_id);
                if ($gItem === null
                    || $tItem->status !== BranchTransferItemStatus::IN_TRANSIT
                    || $gItem->status !== GoldItemStatus::IN_TRANSIT
                    || (int) $gItem->in_transit_transfer_id !== (int) $lockedTransfer->id) {
                    throw InventoryException::transferLineageMismatch(
                        'Transfer item state does not match locked branch transfer during cancellation.'
                    );
                }
            }

            $lockedTransfer->update([
                'status' => BranchTransferStatus::CANCELLED,
                'cancelled_by' => $actor->id,
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
            ]);

            foreach ($transferItems as $tItem) {
                $tItem->update([
                    'status' => BranchTransferItemStatus::CANCELLED,
                    'cancelled_at' => now(),
                ]);

                /** @var GoldItem $gItem */
                $gItem = $goldItems->get($tItem->gold_item_id);
                $gItem->update([
                    'status' => GoldItemStatus::AVAILABLE,
                    'location_type' => InventoryLocationType::BRANCH,
                    'branch_id' => $lockedTransfer->from_branch_id,
                    'in_transit_transfer_id' => null,
                ]);

                $this->movementRecorder->record(
                    shopId: $context->shopId,
                    type: InventoryMovementType::TRANSFER_CANCELLED,
                    ownership: $gItem->ownership_type,
                    karat: $gItem->karat,
                    weightMg: $gItem->weight_mg,
                    source: $lockedTransfer,
                    actor: $actor,
                    goldItemId: $gItem->id,
                    fromType: InventoryLocationType::IN_TRANSIT,
                    toType: InventoryLocationType::BRANCH,
                    toBranchId: $lockedTransfer->from_branch_id,
                    metadata: ['transfer_number' => $lockedTransfer->transfer_number, 'reason' => $reason],
                );
            }

            $this->auditLogger->log(
                action: 'inventory.transfer_cancelled',
                auditable: $lockedTransfer,
                shopId: $context->shopId,
                branchId: $lockedTransfer->from_branch_id,
                actor: $actor,
                oldValues: ['status' => BranchTransferStatus::IN_TRANSIT->value],
                newValues: ['status' => BranchTransferStatus::CANCELLED->value, 'reason' => $reason],
            );

            return $lockedTransfer->fresh(['fromBranch', 'toBranch', 'items.goldItem.inTransitTransfer:id,shop_id,from_branch_id,to_branch_id']);
        }, 3);
    }
}
