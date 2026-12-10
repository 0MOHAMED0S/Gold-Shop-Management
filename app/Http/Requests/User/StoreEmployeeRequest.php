<?php

namespace App\Http\Requests\User;

use App\Enums\RoleName;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class StoreEmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return self::rulesForShop(app(OperatingContext::class)->shopId);
    }

    /**
     * @return array<string, mixed>
     */
    public static function rulesForShop(int $shopId): array
    {
        $tenantRoles = array_map(static fn (RoleName $role): string => $role->value, RoleName::tenantRoles());

        return [
            'employee_code' => [
                'sometimes',
                'nullable',
                'string',
                'max:64',
                Rule::unique('users', 'employee_code')->where('shop_id', $shopId),
            ],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'password' => ['required', 'string', Password::min(8)],
            'is_active' => ['sometimes', 'boolean'],
            'all_branches_access' => ['sometimes', 'boolean'],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['required', 'string', Rule::in($tenantRoles)],
            'branches' => ['sometimes', 'array'],
            'branches.*.branch_id' => ['required_with:branches', 'integer'],
            'branches.*.is_default' => ['sometimes', 'boolean'],
            'branches.*.is_active' => ['sometimes', 'boolean'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('employee_code') && is_string($this->input('employee_code'))) {
            $this->merge(['employee_code' => strtoupper(trim($this->input('employee_code')))]);
        }
        if ($this->has('email') && is_string($this->input('email'))) {
            $this->merge(['email' => strtolower(trim($this->input('email')))]);
        }
    }
}
