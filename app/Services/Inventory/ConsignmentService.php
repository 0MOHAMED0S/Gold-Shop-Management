<?php

namespace App\Services\Inventory;

use App\Enums\GoldItemStatus;
use App\Enums\InventoryLocationType;
use App\Enums\InventoryMovementType;
use App\Enums\OwnershipType;
use App\Exceptions\InventoryException;
use App\Exceptions\LedgerException;
use App\Exceptions\TenantContextException;
use App\Models\Branch;
use App\Models\ConsignmentReceipt;
use App\Models\GoldItem;
use App\Models\Merchant;
use App\Models\Shop;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Support\Facades\DB;

class ConsignmentService
{
    public function __construct(
        private readonly InventoryMovementRecorder $movementRecorder,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Lock order: shops -> branches (when branched).
     */
    public function receiveConsignment(OperatingContext $context, array $data, User $actor): ConsignmentReceipt
    {
        return DB::transaction(function () use ($context, $data, $actor): ConsignmentReceipt {
            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->lockForUpdate()->findOrFail($context->shopId);

            if (! $lockedShop->isOperational()) {
                throw TenantContextException::inactiveShop();
            }

            $resolvedBranchId = null;
            if ($lockedShop->has_branches) {
                if ($context->branchId === null) {
                    throw InventoryException::invalidBranchForOperation(
                        'Active operating branch is required to receive consigned gold.'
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

                $resolvedBranchId = $lockedBranch->id;
            } elseif ($context->branchId !== null) {
                throw InventoryException::invalidBranchForOperation(
                    'Branchless shops cannot receive consigned gold into a branch.'
                );
            }

            $itemsInput = $data['items'];
            $totalWeightMg = 0;
            foreach ($itemsInput as $itemInput) {
                $totalWeightMg += (int) $itemInput['weight_mg'];
            }

            $merchantCode = strtoupper(trim((string) $data['merchant_code']));
            $merchantName = trim((string) $data['merchant_name']);
            $merchantId = isset($data['merchant_id']) ? (int) $data['merchant_id'] : null;

            if ($merchantId !== null) {
                /** @var Merchant|null $lockedMerchant */
                $lockedMerchant = Merchant::withTrashed()
                    ->where('shop_id', $lockedShop->id)
                    ->where('id', $merchantId)
                    ->lockForUpdate()
                    ->first();

                if ($lockedMerchant === null) {
                    throw LedgerException::merchantNotFound();
                }

                if ($lockedMerchant->trashed() || ! $lockedMerchant->is_active) {
                    throw LedgerException::merchantInactive($lockedMerchant->code);
                }

                $merchantCode = $lockedMerchant->code;
                $merchantName = $lockedMerchant->name;
            } else {
                /** @var Merchant|null $matchedMerchant */
                $matchedMerchant = Merchant::withTrashed()
                    ->where('shop_id', $lockedShop->id)
                    ->where('code', $merchantCode)
                    ->lockForUpdate()
                    ->first();

                if ($matchedMerchant !== null) {
                    if ($matchedMerchant->trashed() || ! $matchedMerchant->is_active) {
                        throw LedgerException::merchantInactive($matchedMerchant->code);
                    }

                    $merchantId = (int) $matchedMerchant->id;
                    $merchantName = $matchedMerchant->name;
                }
            }

            $receipt = ConsignmentReceipt::query()->create([
                'shop_id' => $lockedShop->id,
                'branch_id' => $resolvedBranchId,
                'receipt_number' => strtoupper(trim((string) $data['receipt_number'])),
                'merchant_id' => $merchantId,
                'merchant_code' => $merchantCode,
                'merchant_name' => $merchantName,
                'total_weight_mg' => $totalWeightMg,
                'notes' => $data['notes'] ?? null,
                'received_by' => $actor->id,
                'received_at' => now(),
            ]);

            $targetLocation = $resolvedBranchId !== null
                ? InventoryLocationType::BRANCH
                : InventoryLocationType::SHOP;

            foreach ($itemsInput as $itemInput) {
                $item = GoldItem::query()->create([
                    'shop_id' => $lockedShop->id,
                    'code' => strtoupper(trim((string) $itemInput['code'])),
                    'name' => trim((string) $itemInput['name']),
                    'karat' => (int) $itemInput['karat'],
                    'weight_mg' => (int) $itemInput['weight_mg'],
                    'price_piasters' => isset($itemInput['price_piasters']) ? (int) $itemInput['price_piasters'] : null,
                    'ownership_type' => OwnershipType::CONSIGNMENT,
                    'status' => GoldItemStatus::AVAILABLE,
                    'location_type' => $targetLocation,
                    'branch_id' => $resolvedBranchId,
                    'consignment_receipt_id' => $receipt->id,
                    'merchant_id' => $merchantId,
                    'merchant_code' => $merchantCode,
                    'merchant_name' => $merchantName,
                    'consignment_settlement_status' => 'unsettled',
                    'created_by' => $actor->id,
                ]);

                $this->movementRecorder->record(
                    shopId: $lockedShop->id,
                    type: InventoryMovementType::CONSIGNMENT_RECEIVED,
                    ownership: OwnershipType::CONSIGNMENT,
                    karat: $item->karat,
                    weightMg: $item->weight_mg,
                    source: $receipt,
                    actor: $actor,
                    goldItemId: $item->id,
                    toType: $targetLocation,
                    toBranchId: $resolvedBranchId,
                    metadata: [
                        'receipt_number' => $receipt->receipt_number,
                        'merchant_code' => $merchantCode,
                    ],
                );
            }

            $this->auditLogger->log(
                action: 'inventory.consignment_received',
                auditable: $receipt,
                shopId: $lockedShop->id,
                branchId: $resolvedBranchId,
                actor: $actor,
                newValues: [
                    'receipt_number' => $receipt->receipt_number,
                    'merchant_code' => $merchantCode,
                    'total_weight_mg' => $totalWeightMg,
                ],
            );

            return $receipt->fresh(['items', 'branch']);
        }, 3);
    }
}
