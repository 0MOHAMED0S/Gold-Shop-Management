<?php

namespace App\Http\Resources;

use App\Models\ShopSetting;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ShopSetting
 */
class ShopSettingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'default_karat' => $this->default_karat,
            'allowed_wastage_mg' => $this->allowed_wastage_mg,
            'wastage_limit_mode' => $this->wastage_limit_mode?->value ?? $this->wastage_limit_mode,
            'require_owner_approval_above_wastage' => $this->require_owner_approval_above_wastage,
            'allow_sale_on_closed_day' => $this->allow_sale_on_closed_day,
            'auto_open_next_period_on_close' => $this->auto_open_next_period_on_close,
            'receipt_delivery_enabled' => $this->receipt_delivery_enabled,
            'extra_settings' => $this->extra_settings,
        ];
    }
}
