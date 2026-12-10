<?php

namespace App\Http\Resources\Sync;

use App\Http\Resources\BranchResource;
use App\Models\PosDevice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PosDevice
 */
class PosDeviceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'shop_id' => $this->shop_id,
            'branch_id' => $this->branch_id,
            'device_code' => $this->device_code,
            'name' => $this->name,
            'is_active' => $this->is_active,
            'registered_by' => $this->registered_by,
            'revoked_at' => $this->revoked_at?->toIso8601String(),
            'revoked_by' => $this->revoked_by,
            'revocation_reason' => $this->revocation_reason,
            'last_processed_sequence' => $this->last_processed_sequence,
            'last_synced_at' => $this->last_synced_at?->toIso8601String(),
            'waiting_operations_count' => $this->when(isset($this->waiting_operations_count), fn (): int => (int) $this->waiting_operations_count),
            'retry_wait_operations_count' => $this->when(isset($this->retry_wait_operations_count), fn (): int => (int) $this->retry_wait_operations_count),
            'awaiting_resolution_operations_count' => $this->when(isset($this->awaiting_resolution_operations_count), fn (): int => (int) $this->awaiting_resolution_operations_count),
            'branch' => new BranchResource($this->whenLoaded('branch')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
