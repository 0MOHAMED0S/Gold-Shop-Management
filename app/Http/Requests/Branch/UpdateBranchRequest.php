<?php

namespace App\Http\Requests\Branch;

use App\Models\Branch;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateBranchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $shopId = app(OperatingContext::class)->shopId;
        /** @var Branch|int|string|null $branchParam */
        $branchParam = $this->route('branch');
        $branchId = $branchParam instanceof Branch ? $branchParam->id : $branchParam;

        return [
            'code' => [
                'sometimes',
                'string',
                'max:64',
                Rule::unique('branches', 'code')
                    ->where('shop_id', $shopId)
                    ->ignore($branchId),
            ],
            'name' => ['sometimes', 'string', 'max:150'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_main' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('code') && is_string($this->input('code'))) {
            $this->merge(['code' => strtoupper(trim($this->input('code')))]);
        }
    }
}
