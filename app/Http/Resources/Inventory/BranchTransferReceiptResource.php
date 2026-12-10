<?php

namespace App\Http\Resources\Inventory;

use App\Http\Resources\BranchResource;
use App\Models\BranchTransferReceipt;
use App\Models\BranchTransferReceiptItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin BranchTransferReceipt
 */
class BranchTransferReceiptResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'shop_id' => $this->shop_id,
            'branch_transfer_id' => $this->branch_transfer_id,
            'branch_id' => $this->branch_id,
            'receipt_number' => $this->receipt_number,
            'notes' => $this->notes,
            'received_by' => $this->received_by,
            'received_at' => $this->received_at?->toIso8601String(),
            'branch' => new BranchResource($this->whenLoaded('branch')),
            'transfer' => new BranchTransferResource($this->whenLoaded('transfer')),
            'items' => $this->whenLoaded('items', fn (): array => $this->items->map(
                static fn (BranchTransferReceiptItem $receiptItem): array => [
                    'id' => $receiptItem->id,
                    'branch_transfer_item_id' => $receiptItem->branch_transfer_item_id,
                    'gold_item_id' => $receiptItem->gold_item_id,
                    'weight_mg' => $receiptItem->weight_mg,
                    'gold_item' => $receiptItem->relationLoaded('goldItem')
                        ? (new HistoricalGoldItemResource($receiptItem->goldItem))->resolve($request)
                        : null,
                ]
            )->values()->all()),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
