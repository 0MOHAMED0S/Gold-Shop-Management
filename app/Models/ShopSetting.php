<?php

namespace App\Models;

use App\Enums\WastageLimitMode;
use App\Models\Concerns\BelongsToShop;
use Database\Factories\ShopSettingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ShopSetting extends Model
{
    use BelongsToShop;

    /** @use HasFactory<ShopSettingFactory> */
    use HasFactory;

    protected $fillable = [
        'shop_id',
        'default_karat',
        'allowed_wastage_mg',
        'wastage_limit_mode',
        'require_owner_approval_above_wastage',
        'allow_sale_on_closed_day',
        'auto_open_next_period_on_close',
        'receipt_delivery_enabled',
        'extra_settings',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'default_karat' => 'integer',
            'allowed_wastage_mg' => 'integer',
            'wastage_limit_mode' => WastageLimitMode::class,
            'require_owner_approval_above_wastage' => 'boolean',
            'allow_sale_on_closed_day' => 'boolean',
            'auto_open_next_period_on_close' => 'boolean',
            'receipt_delivery_enabled' => 'boolean',
            'extra_settings' => 'array',
        ];
    }
}
