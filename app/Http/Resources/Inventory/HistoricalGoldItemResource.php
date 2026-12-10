<?php

namespace App\Http\Resources\Inventory;

use App\Enums\GoldItemStatus;
use App\Http\Resources\BranchResource;
use App\Models\GoldItem;
use App\Support\Inventory\GoldItemVisibility;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Historical document item projection that separates originating document traceability
 * from current live item custody/state visibility for branch-restricted users.
 *
 * @mixin GoldItem
 */
class HistoricalGoldItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        if (! GoldItemVisibility::canViewCurrentState($request->user(), $this->resource, $request)) {
            return GoldItemVisibility::historicalAttributes($this->resource);
        }

        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'shop_id' => $this->shop_id,
            'code' => $this->code,
            'name' => $this->name,
            'karat' => $this->karat,
            'weight_mg' => $this->weight_mg,
            'price_piasters' => $this->price_piasters,
            'ownership_type' => $this->ownership_type->value,
            'status' => $this->status->value,
            'location_type' => $this->location_type->value,
            'branch_id' => $this->branch_id,
            'is_sellable_or_transferable' => $this->status === GoldItemStatus::AVAILABLE,
            'in_transit_transfer_id' => $this->in_transit_transfer_id,
            'source_scrap_lot_id' => $this->source_scrap_lot_id,
            'workshop_order_id' => $this->workshop_order_id,
            'workshop_receipt_id' => $this->workshop_receipt_id,
            'consignment_receipt_id' => $this->consignment_receipt_id,
            'merchant_id' => $this->merchant_id,
            'merchant_code' => $this->merchant_code,
            'merchant_name' => $this->merchant_name,
            'consignment_settlement_status' => $this->consignment_settlement_status,
            'created_by' => $this->created_by,
            'branch' => new BranchResource($this->whenLoaded('branch')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'current_state_redacted' => false,
        ];
    }
}
