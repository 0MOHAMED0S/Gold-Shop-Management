<?php

namespace App\Http\Requests\Ledger;

use Illuminate\Foundation\Http\FormRequest;

class StoreMerchantSettlementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('settlement_number'))) {
            $this->merge(['settlement_number' => strtoupper(trim((string) $this->input('settlement_number')))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'settlement_number' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^[A-Z0-9_-]+$/'],
            'karat' => ['sometimes', 'integer', 'min:1', 'max:24'],
            'weight_mg' => ['required_without:gold_item_ids', 'integer', 'min:1', 'max:100000000000'],
            'rate_piasters_per_gram' => ['required', 'integer', 'min:1', 'max:10000000000'],
            'gold_item_ids' => ['sometimes', 'array', 'min:1'],
            'gold_item_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
