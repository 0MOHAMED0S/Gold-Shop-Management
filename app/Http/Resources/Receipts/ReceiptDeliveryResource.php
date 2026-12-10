<?php

namespace App\Http\Resources\Receipts;

use App\Http\Resources\BranchResource;
use App\Models\ReceiptDelivery;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ReceiptDelivery
 */
class ReceiptDeliveryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'shop_id' => $this->shop_id,
            'branch_id' => $this->branch_id,
            'invoice_id' => $this->invoice_id,
            'idempotency_key' => $this->idempotency_key,
            'status' => $this->status->value,
            'attempt_count' => $this->attempt_count,
            'max_attempts' => $this->max_attempts,
            'leased_until' => $this->leased_until?->toIso8601String(),
            'next_retry_at' => $this->next_retry_at?->toIso8601String(),
            'external_receipt_ref' => $this->external_receipt_ref,
            'last_http_status' => $this->last_http_status,
            'last_error' => $this->last_error,
            'delivered_at' => $this->delivered_at?->toIso8601String(),
            'branch' => new BranchResource($this->whenLoaded('branch')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
