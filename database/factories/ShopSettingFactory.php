<?php

namespace Database\Factories;

use App\Enums\WastageLimitMode;
use App\Models\Shop;
use App\Models\ShopSetting;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ShopSetting>
 */
class ShopSettingFactory extends Factory
{
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'default_karat' => 21,
            'allowed_wastage_mg' => 200,
            'wastage_limit_mode' => WastageLimitMode::FIXED_MG,
            'require_owner_approval_above_wastage' => true,
            'allow_sale_on_closed_day' => false,
            'auto_open_next_period_on_close' => false,
            'receipt_delivery_enabled' => true,
            'extra_settings' => null,
        ];
    }
}
