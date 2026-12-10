<?php

namespace App\Http\Requests\Inventory;

use App\Http\Requests\Inventory\Concerns\NormalizesInventoryInputs;
use Illuminate\Foundation\Http\FormRequest;

class StoreConsignmentReceiptRequest extends FormRequest
{
    use NormalizesInventoryInputs;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'receipt_number' => ['required', 'string', 'max:64'],
            'merchant_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'merchant_code' => ['required', 'string', 'max:64'],
            'merchant_name' => ['required', 'string', 'max:150'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.code' => ['required', 'string', 'max:64', 'distinct:ignore_case'],
            'items.*.name' => ['required', 'string', 'max:150'],
            'items.*.karat' => ['required', 'integer', 'min:1', 'max:24'],
            'items.*.weight_mg' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'items.*.price_piasters' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->normalizeInventoryFields(['receipt_number', 'merchant_code'], true);
    }
}
