<?php

namespace App\Http\Resources\Ledger;

use App\Models\LedgerAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin LedgerAccount
 */
class LedgerAccountResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'shop_id' => $this->shop_id,
            'merchant_id' => $this->merchant_id,
            'code' => $this->code,
            'name' => $this->name,
            'account_type' => $this->account_type->value,
            'account_role' => $this->account_role->value,
            'unit' => $this->unit->value,
            'normal_balance' => $this->normal_balance->value,
            'karat' => $this->karat,
            'is_system' => (bool) $this->is_system,
            'is_active' => (bool) $this->is_active,
            'totals' => $this->when(isset($this->derived_totals), fn () => $this->derived_totals),
        ];
    }
}
