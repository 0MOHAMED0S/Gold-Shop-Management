<?php

namespace App\Http\Resources\Sales;

use App\Http\Resources\BranchResource;
use App\Models\TreasuryMovement;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TreasuryMovement
 */
class TreasuryMovementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'shop_id' => $this->shop_id,
            'branch_id' => $this->branch_id,
            'treasury_id' => $this->treasury_id,
            'movement_type' => $this->movement_type->value,
            'direction' => $this->direction->value,
            'amount_piasters' => $this->amount_piasters,
            'balance_before_piasters' => $this->balance_before_piasters,
            'balance_after_piasters' => $this->balance_after_piasters,
            'source_type' => $this->source_type,
            'source_id' => $this->source_id,
            'actor_user_id' => $this->actor_user_id,
            'metadata' => $this->metadata,
            'branch' => new BranchResource($this->whenLoaded('branch')),
            'treasury' => new TreasuryResource($this->whenLoaded('treasury')),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
