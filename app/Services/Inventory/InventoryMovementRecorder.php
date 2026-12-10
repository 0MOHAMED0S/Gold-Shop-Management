<?php

namespace App\Services\Inventory;

use App\Enums\InventoryLocationType;
use App\Enums\InventoryMovementType;
use App\Enums\OwnershipType;
use App\Models\InventoryMovement;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class InventoryMovementRecorder
{
    public function record(
        int $shopId,
        InventoryMovementType $type,
        OwnershipType $ownership,
        int $karat,
        int $weightMg,
        Model $source,
        ?User $actor = null,
        ?int $goldItemId = null,
        ?int $scrapLotId = null,
        ?InventoryLocationType $fromType = null,
        ?int $fromBranchId = null,
        ?InventoryLocationType $toType = null,
        ?int $toBranchId = null,
        array $metadata = [],
    ): InventoryMovement {
        $sourceType = $source->getMorphClass();
        $sourceId = (int) $source->getKey();

        return InventoryMovement::query()->create([
            'shop_id' => $shopId,
            'movement_key' => InventoryMovement::buildMovementKey(
                $sourceType,
                $sourceId,
                $type,
                $goldItemId,
                $scrapLotId,
            ),
            'movement_type' => $type,
            'ownership_type' => $ownership,
            'karat' => $karat,
            'weight_mg' => $weightMg,
            'gold_item_id' => $goldItemId,
            'scrap_lot_id' => $scrapLotId,
            'from_location_type' => $fromType,
            'from_branch_id' => $fromBranchId,
            'to_location_type' => $toType,
            'to_branch_id' => $toBranchId,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'actor_user_id' => $actor?->getKey(),
            'metadata' => $metadata !== [] ? $metadata : null,
            'created_at' => now(),
        ]);
    }
}
