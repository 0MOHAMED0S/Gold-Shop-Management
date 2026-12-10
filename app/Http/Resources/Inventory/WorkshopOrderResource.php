<?php

namespace App\Http\Resources\Inventory;

use App\Http\Resources\BranchResource;
use App\Models\WorkshopOrder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin WorkshopOrder
 */
class WorkshopOrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'shop_id' => $this->shop_id,
            'branch_id' => $this->branch_id,
            'scrap_lot_id' => $this->scrap_lot_id,
            'order_number' => $this->order_number,
            'workshop_name' => $this->workshop_name,
            'karat' => $this->karat,
            'sent_weight_mg' => $this->sent_weight_mg,
            'allowed_wastage_mg' => $this->allowed_wastage_mg,
            'status' => $this->status->value,
            'dispatched_by' => $this->dispatched_by,
            'dispatched_at' => $this->dispatched_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'notes' => $this->notes,
            'branch' => new BranchResource($this->whenLoaded('branch')),
            'scrap_lot' => new ScrapGoldLotResource($this->whenLoaded('scrapLot')),
            'receipt' => new WorkshopReceiptResource($this->whenLoaded('receipt')),
            'wastage_record' => new WastageRecordResource($this->whenLoaded('wastageRecord')),
            'returned_items' => HistoricalGoldItemResource::collection($this->whenLoaded('returnedItems')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
