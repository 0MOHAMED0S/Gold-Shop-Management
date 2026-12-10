<?php

namespace App\Services\Inventory;

use App\Enums\InventoryLocationType;
use App\Enums\InventoryMovementType;
use App\Enums\OwnershipType;
use App\Enums\ScrapLotStatus;
use App\Exceptions\InventoryException;
use App\Exceptions\TenantContextException;
use App\Models\Branch;
use App\Models\ScrapGoldLot;
use App\Models\Shop;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Support\Facades\DB;

class ScrapGoldService
{
    public function __construct(
        private readonly InventoryMovementRecorder $movementRecorder,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Lock order: shops -> branches (when branched).
     */
    public function receiveScrap(OperatingContext $context, array $data, User $actor): ScrapGoldLot
    {
        return DB::transaction(function () use ($context, $data, $actor): ScrapGoldLot {
            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->lockForUpdate()->findOrFail($context->shopId);

            if (! $lockedShop->isOperational()) {
                throw TenantContextException::inactiveShop();
            }

            $resolvedBranchId = null;
            if ($lockedShop->has_branches) {
                if ($context->branchId === null) {
                    throw InventoryException::invalidBranchForOperation(
                        'Active operating branch is required to receive scrap gold.'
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
                    'Branchless shops cannot receive scrap gold into a branch.'
                );
            }

            $weightMg = (int) $data['weight_mg'];
            $karat = (int) $data['karat'];

            $lot = ScrapGoldLot::query()->create([
                'shop_id' => $lockedShop->id,
                'branch_id' => $resolvedBranchId,
                'lot_code' => strtoupper(trim((string) $data['lot_code'])),
                'karat' => $karat,
                'initial_weight_mg' => $weightMg,
                'available_weight_mg' => $weightMg,
                'in_workshop_weight_mg' => 0,
                'ownership_type' => OwnershipType::SHOP_OWNED,
                'status' => ScrapLotStatus::AVAILABLE,
                'notes' => $data['notes'] ?? null,
                'created_by' => $actor->id,
            ]);

            $toLocation = $resolvedBranchId !== null
                ? InventoryLocationType::BRANCH
                : InventoryLocationType::SHOP;

            $this->movementRecorder->record(
                shopId: $lockedShop->id,
                type: InventoryMovementType::SCRAP_RECEIVED,
                ownership: OwnershipType::SHOP_OWNED,
                karat: $karat,
                weightMg: $weightMg,
                source: $lot,
                actor: $actor,
                scrapLotId: $lot->id,
                toType: $toLocation,
                toBranchId: $resolvedBranchId,
                metadata: ['lot_code' => $lot->lot_code],
            );

            $this->auditLogger->log(
                action: 'inventory.scrap_received',
                auditable: $lot,
                shopId: $lockedShop->id,
                branchId: $resolvedBranchId,
                actor: $actor,
                newValues: $lot->only(['lot_code', 'karat', 'initial_weight_mg', 'branch_id']),
            );

            return $lot->fresh(['branch']);
        }, 3);
    }
}
