<?php

namespace App\Http\Resources\Inventory;

use App\Models\BranchTransferItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin BranchTransferItem
 */
class BranchTransferItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'shop_id' => $this->shop_id,
            'branch_transfer_id' => $this->branch_transfer_id,
            'gold_item_id' => $this->gold_item_id,
            'weight_mg' => $this->weight_mg,
            'status' => $this->status->value,
            'accepted_by' => $this->accepted_by,
            'accepted_at' => $this->accepted_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'gold_item' => new HistoricalGoldItemResource($this->whenLoaded('goldItem')),
        ];
    }
}
