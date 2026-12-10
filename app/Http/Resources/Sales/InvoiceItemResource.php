<?php

namespace App\Http\Resources\Sales;

use App\Models\InvoiceItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin InvoiceItem
 */
class InvoiceItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'shop_id' => $this->shop_id,
            'invoice_id' => $this->invoice_id,
            'gold_item_id' => $this->gold_item_id,
            'item_code' => $this->item_code,
            'item_name' => $this->item_name,
            'karat' => $this->karat,
            'weight_mg' => $this->weight_mg,
            'ownership_type' => $this->ownership_type->value,
            'unit_price_piasters' => $this->unit_price_piasters,
            'line_total_piasters' => $this->line_total_piasters,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
