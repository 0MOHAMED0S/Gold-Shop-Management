<?php

namespace App\Http\Resources\Inventory;

use App\Http\Resources\BranchResource;
use App\Models\ScrapGoldLot;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ScrapGoldLot
 */
class ScrapGoldLotResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'shop_id' => $this->shop_id,
            'branch_id' => $this->branch_id,
            'lot_code' => $this->lot_code,
            'karat' => $this->karat,
            'initial_weight_mg' => $this->initial_weight_mg,
            'available_weight_mg' => $this->available_weight_mg,
            'in_workshop_weight_mg' => $this->in_workshop_weight_mg,
            'ownership_type' => $this->ownership_type->value,
            'status' => $this->status->value,
            'notes' => $this->notes,
            'created_by' => $this->created_by,
            'branch' => new BranchResource($this->whenLoaded('branch')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
