<?php

namespace App\Http\Requests\Inventory;

use App\Http\Requests\Inventory\Concerns\NormalizesInventoryInputs;
use Illuminate\Foundation\Http\FormRequest;

class AcceptBranchTransferRequest extends FormRequest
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
            'item_ids' => ['required', 'array', 'min:1'],
            'item_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->normalizeInventoryFields(['receipt_number']);
    }
}
