<?php

namespace App\Http\Resources\Inventory;

use App\Http\Resources\BranchResource;
use App\Models\BranchTransfer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin BranchTransfer
 */
class BranchTransferResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'shop_id' => $this->shop_id,
            'transfer_number' => $this->transfer_number,
            'from_branch_id' => $this->from_branch_id,
            'to_branch_id' => $this->to_branch_id,
            'status' => $this->status->value,
            'notes' => $this->notes,
            'created_by' => $this->created_by,
            'dispatched_at' => $this->dispatched_at?->toIso8601String(),
            'cancelled_by' => $this->cancelled_by,
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancellation_reason' => $this->cancellation_reason,
            'from_branch' => new BranchResource($this->whenLoaded('fromBranch')),
            'to_branch' => new BranchResource($this->whenLoaded('toBranch')),
            'items' => BranchTransferItemResource::collection($this->whenLoaded('items')),
            'receipts' => BranchTransferReceiptResource::collection($this->whenLoaded('receipts')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
