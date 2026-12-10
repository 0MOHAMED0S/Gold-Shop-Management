<?php

namespace Database\Factories;

use App\Enums\GoldItemStatus;
use App\Enums\InventoryLocationType;
use App\Enums\OwnershipType;
use App\Models\GoldItem;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<GoldItem>
 */
class GoldItemFactory extends Factory
{
    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'shop_id' => Shop::factory()->branchless(),
            'code' => 'ITM-'.strtoupper(Str::random(6)),
            'name' => '21k Gold Ring',
            'karat' => 21,
            'weight_mg' => 12_000,
            'price_piasters' => 1_200_000,
            'ownership_type' => OwnershipType::SHOP_OWNED,
            'status' => GoldItemStatus::AVAILABLE,
            'location_type' => InventoryLocationType::SHOP,
            'branch_id' => null,
            'in_transit_transfer_id' => null,
            'source_scrap_lot_id' => null,
            'workshop_order_id' => null,
            'workshop_receipt_id' => null,
            'consignment_receipt_id' => null,
            'merchant_id' => null,
            'merchant_code' => null,
            'merchant_name' => null,
            'consignment_settlement_status' => null,
            'created_by' => User::factory(),
        ];
    }

    public function forBranch(int $shopId, int $branchId): static
    {
        return $this->state(fn (): array => [
            'shop_id' => $shopId,
            'location_type' => InventoryLocationType::BRANCH,
            'branch_id' => $branchId,
        ]);
    }
}
