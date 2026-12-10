<?php

namespace App\Http\Resources\Recovery;

use App\Models\RecoveryDiscrepancy;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin RecoveryDiscrepancy
 */
class RecoveryDiscrepancyResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'uuid' => $this->uuid,
            'shop_id' => (int) $this->shop_id,
            'recovery_run_id' => (int) $this->recovery_run_id,
            'branch_id' => $this->branch_id !== null ? (int) $this->branch_id : null,
            'branch_code' => $this->whenLoaded('branch', fn () => $this->branch?->code),
            'category' => $this->category->value,
            'discrepancy_type' => $this->discrepancy_type->value,
            'status' => $this->status->value,
            'operation_number' => $this->operation_number,
            'invoice_number' => $this->invoice_number,
            'receipt_idempotency_key' => $this->receipt_idempotency_key,
            'external_receipt_ref' => $this->external_receipt_ref,
            'details' => $this->decodedDetails(),
            'reviewed_by' => $this->reviewed_by !== null ? (int) $this->reviewed_by : null,
            'reviewed_by_name' => $this->whenLoaded('reviewedBy', fn () => $this->reviewedBy?->name),
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'review_reason' => $this->review_reason,
            'review_notes' => $this->review_notes,
            'reviews' => RecoveryDiscrepancyReviewResource::collection($this->whenLoaded('reviews')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
