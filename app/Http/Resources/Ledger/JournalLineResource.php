<?php

namespace App\Http\Resources\Ledger;

use App\Models\JournalLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin JournalLine
 */
class JournalLineResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'line_number' => $this->line_number,
            'ledger_account_id' => $this->ledger_account_id,
            'ledger_account_code' => $this->whenLoaded('ledgerAccount', fn () => $this->ledgerAccount?->code),
            'ledger_account_name' => $this->whenLoaded('ledgerAccount', fn () => $this->ledgerAccount?->name),
            'ledger_account_role' => $this->whenLoaded('ledgerAccount', fn () => $this->ledgerAccount?->account_role?->value),
            'merchant_id' => $this->merchant_id,
            'karat' => $this->karat,
            'debit_piasters' => $this->debit_piasters,
            'credit_piasters' => $this->credit_piasters,
            'debit_mg' => $this->debit_mg,
            'credit_mg' => $this->credit_mg,
            'memo' => $this->memo,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
