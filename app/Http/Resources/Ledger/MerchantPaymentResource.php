<?php

namespace App\Http\Resources\Ledger;

use App\Http\Resources\Sales\TreasuryMovementResource;
use App\Http\Resources\Sales\TreasuryResource;
use App\Models\MerchantPayment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin MerchantPayment
 */
class MerchantPaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'shop_id' => $this->shop_id,
            'branch_id' => $this->branch_id,
            'merchant_id' => $this->merchant_id,
            'business_period_id' => $this->business_period_id,
            'settlement_id' => $this->settlement_id,
            'treasury_id' => $this->treasury_id,
            'treasury_movement_id' => $this->treasury_movement_id,
            'reversal_treasury_movement_id' => $this->reversal_treasury_movement_id,
            'payment_number' => $this->payment_number,
            'amount_piasters' => $this->amount_piasters,
            'payment_method' => $this->payment_method->value,
            'status' => $this->status->value,
            'journal_entry_id' => $this->journal_entry_id,
            'reversed_by_journal_id' => $this->reversed_by_journal_id,
            'reversed_at' => $this->reversed_at?->toIso8601String(),
            'reversed_by' => $this->reversed_by,
            'reversal_reason' => $this->reversal_reason,
            'notes' => $this->notes,
            'treasury' => new TreasuryResource($this->whenLoaded('treasury')),
            'treasury_movement' => new TreasuryMovementResource($this->whenLoaded('treasuryMovement')),
            'reversal_treasury_movement' => new TreasuryMovementResource($this->whenLoaded('reversalTreasuryMovement')),
            'journal_entry' => new JournalEntryResource($this->whenLoaded('journalEntry')),
            'reversed_by_journal' => new JournalEntryResource($this->whenLoaded('reversedByJournal')),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
