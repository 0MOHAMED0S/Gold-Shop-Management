<?php

namespace App\Http\Resources\Ledger;

use App\Models\JournalEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin JournalEntry
 */
class JournalEntryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'shop_id' => $this->shop_id,
            'branch_id' => $this->branch_id,
            'business_period_id' => $this->business_period_id,
            'entry_number' => $this->entry_number,
            'entry_type' => $this->entry_type->value,
            'merchant_id' => $this->merchant_id,
            'source_type' => $this->source_type,
            'source_id' => $this->source_id,
            'reversed_entry_id' => $this->reversed_entry_id,
            'description' => $this->description,
            'total_debit_piasters' => $this->total_debit_piasters,
            'total_credit_piasters' => $this->total_credit_piasters,
            'total_debit_mg' => $this->total_debit_mg,
            'total_credit_mg' => $this->total_credit_mg,
            'posted_by' => $this->posted_by,
            'posted_at' => $this->posted_at?->toIso8601String(),
            'metadata' => $this->metadata,
            'lines' => JournalLineResource::collection($this->whenLoaded('lines')),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
