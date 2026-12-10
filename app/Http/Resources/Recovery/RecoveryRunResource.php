<?php

namespace App\Http\Resources\Recovery;

use App\Models\RecoveryRun;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin RecoveryRun
 */
class RecoveryRunResource extends JsonResource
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
            'run_key' => $this->run_key,
            'backup_snapshot_id' => $this->backup_snapshot_id,
            'status' => $this->status->value,
            'verdict' => $this->verdict->value,
            'checkpoint' => $this->decodedCheckpoint(),
            'summary' => $this->decodedSummary(),
            'failure_code' => $this->failure_code,
            'failure_reason' => $this->failure_reason,
            'triggered_by' => $this->triggered_by !== null ? (int) $this->triggered_by : null,
            'triggered_by_name' => $this->whenLoaded('triggeredBy', fn () => $this->triggeredBy?->name),
            'started_at' => $this->started_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'steps' => RecoveryRunStepResource::collection($this->whenLoaded('steps')),
            'discrepancies' => RecoveryDiscrepancyResource::collection($this->whenLoaded('discrepancies')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
