<?php

namespace App\Http\Requests\User;

use App\Models\User;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class UpdateEmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $shopId = app(OperatingContext::class)->shopId;
        /** @var User|int|string|null $userParam */
        $userParam = $this->route('user');
        $userId = $userParam instanceof User ? $userParam->id : $userParam;

        return [
            'employee_code' => [
                'sometimes',
                'nullable',
                'string',
                'max:64',
                Rule::unique('users', 'employee_code')
                    ->where('shop_id', $shopId)
                    ->ignore($userId),
            ],
            'name' => ['sometimes', 'string', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'password' => ['sometimes', 'string', Password::min(8)],
            'is_active' => ['sometimes', 'boolean'],
            'all_branches_access' => ['sometimes', 'boolean'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('employee_code') && is_string($this->input('employee_code'))) {
            $this->merge(['employee_code' => strtoupper(trim($this->input('employee_code')))]);
        }
    }
}
