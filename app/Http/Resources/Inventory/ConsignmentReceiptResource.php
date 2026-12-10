<?php

namespace App\Http\Resources\Inventory;

use App\Http\Resources\BranchResource;
use App\Models\ConsignmentReceipt;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ConsignmentReceipt
 */
class ConsignmentReceiptResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'shop_id' => $this->shop_id,
            'branch_id' => $this->branch_id,
            'receipt_number' => $this->receipt_number,
            'merchant_id' => $this->merchant_id,
            'merchant_code' => $this->merchant_code,
            'merchant_name' => $this->merchant_name,
            'total_weight_mg' => $this->total_weight_mg,
            'notes' => $this->notes,
            'received_by' => $this->received_by,
            'received_at' => $this->received_at?->toIso8601String(),
            'branch' => new BranchResource($this->whenLoaded('branch')),
            'items' => HistoricalGoldItemResource::collection($this->whenLoaded('items')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
