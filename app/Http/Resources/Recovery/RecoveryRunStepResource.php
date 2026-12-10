<?php

namespace App\Http\Resources\Recovery;

use App\Models\RecoveryRunStep;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin RecoveryRunStep
 */
class RecoveryRunStepResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'step_name' => $this->step_name->value,
            'item_key' => $this->item_key,
            'status' => $this->status->value,
            'attempt_count' => (int) $this->attempt_count,
            'result' => $this->decodedResult(),
            'error_message' => $this->error_message,
            'started_at' => $this->started_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
        ];
    }
}
