<?php

namespace Database\Factories;

use App\Enums\OwnershipType;
use App\Enums\ScrapLotStatus;
use App\Models\ScrapGoldLot;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ScrapGoldLot>
 */
class ScrapGoldLotFactory extends Factory
{
    public function definition(): array
    {
        $weightMg = 20_000;

        return [
            'uuid' => (string) Str::uuid(),
            'shop_id' => Shop::factory()->branchless(),
            'branch_id' => null,
            'lot_code' => 'LOT-'.strtoupper(Str::random(6)),
            'karat' => 21,
            'initial_weight_mg' => $weightMg,
            'available_weight_mg' => $weightMg,
            'in_workshop_weight_mg' => 0,
            'ownership_type' => OwnershipType::SHOP_OWNED,
            'status' => ScrapLotStatus::AVAILABLE,
            'notes' => null,
            'created_by' => User::factory(),
        ];
    }
}
