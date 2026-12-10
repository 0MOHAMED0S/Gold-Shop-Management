<?php

namespace App\Http\Resources\Inventory;

use App\Http\Resources\BranchResource;
use App\Models\WorkshopReceipt;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin WorkshopReceipt
 */
class WorkshopReceiptResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'shop_id' => $this->shop_id,
            'branch_id' => $this->branch_id,
            'workshop_order_id' => $this->workshop_order_id,
            'receipt_number' => $this->receipt_number,
            'returned_weight_mg' => $this->returned_weight_mg,
            'wastage_mg' => $this->wastage_mg,
            'status' => $this->status->value,
            'received_by' => $this->received_by,
            'received_at' => $this->received_at?->toIso8601String(),
            'notes' => $this->notes,
            'branch' => new BranchResource($this->whenLoaded('branch')),
            'workshop_order' => new WorkshopOrderResource($this->whenLoaded('workshopOrder')),
            'wastage_record' => new WastageRecordResource($this->whenLoaded('wastageRecord')),
            'items' => HistoricalGoldItemResource::collection($this->whenLoaded('items')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
