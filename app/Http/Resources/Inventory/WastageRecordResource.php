<?php

namespace App\Http\Resources\Inventory;

use App\Http\Resources\BranchResource;
use App\Models\WastageRecord;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin WastageRecord
 */
class WastageRecordResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'shop_id' => $this->shop_id,
            'branch_id' => $this->branch_id,
            'workshop_order_id' => $this->workshop_order_id,
            'workshop_receipt_id' => $this->workshop_receipt_id,
            'karat' => $this->karat,
            'wastage_mg' => $this->wastage_mg,
            'allowed_wastage_mg' => $this->allowed_wastage_mg,
            'status' => $this->status->value,
            'approved_by' => $this->approved_by,
            'approved_at' => $this->approved_at?->toIso8601String(),
            'approval_notes' => $this->approval_notes,
            'branch' => new BranchResource($this->whenLoaded('branch')),
            'workshop_order' => new WorkshopOrderResource($this->whenLoaded('workshopOrder')),
            'workshop_receipt' => new WorkshopReceiptResource($this->whenLoaded('workshopReceipt')),
            'approver' => $this->whenLoaded('approver', fn (): ?array => $this->approver ? [
                'id' => $this->approver->id,
                'name' => $this->approver->name,
                'email' => $this->approver->email,
            ] : null),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
