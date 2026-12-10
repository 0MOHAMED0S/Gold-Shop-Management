<?php

namespace App\Http\Resources\Recovery;

use App\Models\RecoveryDiscrepancyReview;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin RecoveryDiscrepancyReview
 */
class RecoveryDiscrepancyReviewResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'recovery_discrepancy_id' => (int) $this->recovery_discrepancy_id,
            'previous_status' => $this->previous_status->value,
            'new_status' => $this->new_status->value,
            'reason' => $this->reason,
            'notes' => $this->notes,
            'actor_user_id' => $this->actor_user_id !== null ? (int) $this->actor_user_id : null,
            'actor_name' => $this->whenLoaded('actor', fn () => $this->actor?->name),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
