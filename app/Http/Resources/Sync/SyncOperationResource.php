<?php

namespace App\Http\Resources\Sync;

use App\Http\Resources\BranchResource;
use App\Http\Resources\Sales\InvoiceResource;
use App\Models\SyncOperation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin SyncOperation
 */
class SyncOperationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'shop_id' => $this->shop_id,
            'branch_id' => $this->branch_id,
            'device_id' => $this->device_id,
            'device_code' => $this->whenLoaded('device', fn (): ?string => $this->device?->device_code),
            'device_last_processed_sequence' => $this->whenLoaded('device', fn (): ?int => $this->device?->last_processed_sequence),
            'sequence_number' => $this->sequence_number,
            'operation_type' => $this->operation_type->value,
            'client_operation_id' => $this->client_operation_id,
            'payload_hash' => $this->payload_hash,
            'status' => $this->status->value,
            'resolution_type' => $this->resolution_type?->value,
            'attempt_count' => $this->attempt_count,
            'next_retry_at' => $this->next_retry_at?->toIso8601String(),
            'submitted_by_user_id' => $this->submitted_by_user_id,
            'result_invoice_id' => $this->result_invoice_id,
            'result_payload' => $this->decodedResultPayload(),
            'error_code' => $this->error_code,
            'error_message' => $this->error_message,
            'client_created_at' => $this->client_created_at?->toIso8601String(),
            'intended_business_date' => $this->intended_business_date?->toDateString(),
            'received_at' => $this->received_at?->toIso8601String(),
            'processed_at' => $this->processed_at?->toIso8601String(),
            'blocked_business_period_id' => $this->blocked_business_period_id,
            'posted_business_period_id' => $this->posted_business_period_id,
            'blocked_treasury_id' => $this->blocked_treasury_id,
            'selected_treasury_id' => $this->selected_treasury_id,
            'resolution_action' => $this->resolution_action,
            'resolved_by_user_id' => $this->resolved_by_user_id,
            'resolution_reason' => $this->resolution_reason,
            'resolved_at' => $this->resolved_at?->toIso8601String(),
            'branch' => new BranchResource($this->whenLoaded('branch')),
            'result_invoice' => new InvoiceResource($this->whenLoaded('resultInvoice')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
