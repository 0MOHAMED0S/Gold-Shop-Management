<?php

namespace App\Http\Resources\Inventory;

use App\Models\InventoryMovement;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin InventoryMovement
 */
class InventoryMovementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'shop_id' => $this->shop_id,
            'movement_key' => $this->movement_key,
            'movement_type' => $this->movement_type->value,
            'ownership_type' => $this->ownership_type->value,
            'karat' => $this->karat,
            'weight_mg' => $this->weight_mg,
            'gold_item_id' => $this->gold_item_id,
            'scrap_lot_id' => $this->scrap_lot_id,
            'from_location_type' => $this->from_location_type?->value,
            'from_branch_id' => $this->from_branch_id,
            'to_location_type' => $this->to_location_type?->value,
            'to_branch_id' => $this->to_branch_id,
            'source_type' => $this->source_type,
            'source_id' => $this->source_id,
            'actor_user_id' => $this->actor_user_id,
            'metadata' => $this->metadata,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
