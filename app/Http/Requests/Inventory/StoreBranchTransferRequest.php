<?php

namespace App\Http\Requests\Inventory;

use App\Http\Requests\Inventory\Concerns\NormalizesInventoryInputs;
use Illuminate\Foundation\Http\FormRequest;

class StoreBranchTransferRequest extends FormRequest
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
            'transfer_number' => ['required', 'string', 'max:64'],
            'to_branch_id' => ['required', 'integer', 'min:1'],
            'item_ids' => ['required', 'array', 'min:1'],
            'item_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->normalizeInventoryFields(['transfer_number']);
    }
}
