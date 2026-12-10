<?php

namespace App\Http\Requests\Inventory;

use App\Http\Requests\Inventory\Concerns\NormalizesInventoryInputs;
use Illuminate\Foundation\Http\FormRequest;

class StoreWorkshopOrderRequest extends FormRequest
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
            'order_number' => ['required', 'string', 'max:64'],
            'workshop_name' => ['required', 'string', 'max:150'],
            'sent_weight_mg' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->normalizeInventoryFields(['order_number']);
    }
}
