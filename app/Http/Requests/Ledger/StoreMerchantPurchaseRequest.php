<?php

namespace App\Http\Requests\Ledger;

use Illuminate\Foundation\Http\FormRequest;

class StoreMerchantPurchaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('purchase_number'))) {
            $this->merge(['purchase_number' => strtoupper(trim((string) $this->input('purchase_number')))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'purchase_number' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^[A-Z0-9_-]+$/'],
            'karat' => ['sometimes', 'integer', 'min:1', 'max:24'],
            'gold_weight_mg' => ['sometimes', 'integer', 'min:0', 'max:100000000000'],
            'making_charges_piasters' => ['sometimes', 'integer', 'min:0', 'max:100000000000000'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
