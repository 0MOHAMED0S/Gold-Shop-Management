<?php

namespace App\Http\Resources\Ledger;

use App\Models\BusinessPeriod;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin BusinessPeriod
 */
class BusinessPeriodResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'shop_id' => $this->shop_id,
            'period_number' => $this->period_number,
            'business_date' => $this->business_date?->toDateString(),
            'status' => $this->status->value,
            'opened_by' => $this->opened_by,
            'opened_at' => $this->opened_at?->toIso8601String(),
            'closed_by' => $this->closed_by,
            'closed_at' => $this->closed_at?->toIso8601String(),
            'notes' => $this->notes,
            'daily_closing' => new DailyClosingResource($this->whenLoaded('dailyClosing')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
