<?php

namespace App\Http\Resources\Ledger;

use App\Models\MerchantSettlement;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin MerchantSettlement
 */
class MerchantSettlementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'shop_id' => $this->shop_id,
            'merchant_id' => $this->merchant_id,
            'business_period_id' => $this->business_period_id,
            'settlement_number' => $this->settlement_number,
            'karat' => $this->karat,
            'weight_mg' => $this->weight_mg,
            'rate_piasters_per_gram' => $this->rate_piasters_per_gram,
            'total_piasters' => $this->total_piasters,
            'rounding_mode' => $this->rounding_mode,
            'status' => $this->status->value,
            'journal_entry_id' => $this->journal_entry_id,
            'reversed_by_journal_id' => $this->reversed_by_journal_id,
            'reversed_at' => $this->reversed_at?->toIso8601String(),
            'reversed_by' => $this->reversed_by,
            'reversal_reason' => $this->reversal_reason,
            'notes' => $this->notes,
            'journal_entry' => new JournalEntryResource($this->whenLoaded('journalEntry')),
            'reversed_by_journal' => new JournalEntryResource($this->whenLoaded('reversedByJournal')),
            'settled_items' => $this->whenLoaded('settlementItems', function () {
                return $this->settlementItems->map(static fn ($item): array => [
                    'gold_item_id' => (int) $item->gold_item_id,
                    'item_code' => $item->goldItem?->code,
                    'weight_mg' => (int) $item->weight_mg,
                    'karat' => (int) $item->karat,
                    'consignment_settlement_status' => $item->goldItem?->consignment_settlement_status,
                ])->values()->all();
            }),
            'payments' => MerchantPaymentResource::collection($this->whenLoaded('payments')),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
