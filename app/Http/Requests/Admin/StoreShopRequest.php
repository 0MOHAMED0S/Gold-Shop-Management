<?php

namespace App\Http\Requests\Admin;

use App\Enums\ShopStatus;
use App\Enums\WastageLimitMode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class StoreShopRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:64', 'alpha_dash', 'unique:shops,code'],
            'name' => ['required', 'string', 'max:150'],
            'slug' => ['sometimes', 'string', 'max:120', 'alpha_dash', 'unique:shops,slug'],
            'has_branches' => ['required', 'boolean'],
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

            'owner' => ['sometimes', 'array'],
            'owner.name' => ['required_with:owner', 'string', 'max:255'],
            'owner.email' => ['required_with:owner', 'string', 'email', 'max:255', 'unique:users,email'],
            'owner.phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'owner.employee_code' => ['sometimes', 'string', 'max:64'],
            'owner.password' => ['required_with:owner', 'string', Password::min(8)],

            'initial_branch' => [
                'sometimes',
                Rule::prohibitedIf(fn (): bool => $this->has('has_branches') && ! $this->boolean('has_branches')),
                'array',
            ],
            'initial_branch.code' => ['required_with:initial_branch', 'string', 'max:64', 'alpha_dash'],
            'initial_branch.name' => ['required_with:initial_branch', 'string', 'max:150'],
            'initial_branch.phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'initial_branch.address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'initial_branch.is_main' => ['sometimes', 'boolean'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('code') && is_string($this->input('code'))) {
            $this->merge(['code' => strtoupper(trim($this->input('code')))]);
        }

        if (is_array($this->input('owner'))) {
            $owner = $this->input('owner');
            if (isset($owner['employee_code']) && is_string($owner['employee_code'])) {
                $owner['employee_code'] = strtoupper(trim($owner['employee_code']));
            }
            if (isset($owner['email']) && is_string($owner['email'])) {
                $owner['email'] = strtolower(trim($owner['email']));
            }
            $this->merge(['owner' => $owner]);
        }

        if (is_array($this->input('initial_branch'))) {
            $branch = $this->input('initial_branch');
            if (isset($branch['code']) && is_string($branch['code'])) {
                $branch['code'] = strtoupper(trim($branch['code']));
            }
            $this->merge(['initial_branch' => $branch]);
        }
    }
}
