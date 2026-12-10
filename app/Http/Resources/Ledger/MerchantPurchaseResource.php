<?php

namespace App\Http\Resources\Ledger;

use App\Models\MerchantPurchase;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin MerchantPurchase
 */
class MerchantPurchaseResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'shop_id' => $this->shop_id,
            'merchant_id' => $this->merchant_id,
            'business_period_id' => $this->business_period_id,
            'purchase_number' => $this->purchase_number,
            'karat' => $this->karat,
            'gold_weight_mg' => $this->gold_weight_mg,
            'making_charges_piasters' => $this->making_charges_piasters,
            'status' => $this->status->value,
            'journal_entry_id' => $this->journal_entry_id,
            'reversed_by_journal_id' => $this->reversed_by_journal_id,
            'reversed_at' => $this->reversed_at?->toIso8601String(),
            'reversed_by' => $this->reversed_by,
            'reversal_reason' => $this->reversal_reason,
            'notes' => $this->notes,
            'journal_entry' => new JournalEntryResource($this->whenLoaded('journalEntry')),
            'reversed_by_journal' => new JournalEntryResource($this->whenLoaded('reversedByJournal')),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
