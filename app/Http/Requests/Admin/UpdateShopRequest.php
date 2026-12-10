<?php

namespace App\Http\Requests\Admin;

use App\Enums\ShopStatus;
use App\Enums\WastageLimitMode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateShopRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:150'],
            'has_branches' => ['sometimes', 'boolean'],
            'status' => ['sometimes', Rule::enum(ShopStatus::class)],
            'currency_code' => ['sometimes', 'string', 'size:3'],
            'timezone' => ['sometimes', 'string', 'timezone', 'max:64'],

            'settings' => ['sometimes', 'array'],
            'settings.default_karat' => ['sometimes', 'integer', 'between:14,24'],
            'settings.allowed_wastage_mg' => ['sometimes', 'integer', 'min:0'],
            'settings.wastage_limit_mode' => ['sometimes', Rule::enum(WastageLimitMode::class)],
            'settings.require_owner_approval_above_wastage' => ['sometimes', 'boolean'],
            'settings.allow_sale_on_closed_day' => ['sometimes', 'boolean'],
            'settings.auto_open_next_period_on_close' => ['sometimes', 'boolean'],
            'settings.receipt_delivery_enabled' => ['sometimes', 'boolean'],
            'settings.extra_settings' => ['sometimes', 'nullable', 'array'],
        ];
    }
}
