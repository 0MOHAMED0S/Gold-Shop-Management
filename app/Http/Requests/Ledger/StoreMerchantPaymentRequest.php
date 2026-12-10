<?php

namespace App\Http\Requests\Ledger;

use App\Enums\PaymentMethod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreMerchantPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('payment_number'))) {
            $this->merge(['payment_number' => strtoupper(trim((string) $this->input('payment_number')))]);
        }

        if (is_string($this->input('payment_method'))) {
            $this->merge(['payment_method' => strtolower(trim((string) $this->input('payment_method')))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'payment_number' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^[A-Z0-9_-]+$/'],
            'amount_piasters' => ['required', 'integer', 'min:1', 'max:100000000000000'],
            'settlement_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'treasury_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'business_period_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'payment_method' => ['sometimes', 'nullable', 'string', Rule::in(array_map(static fn (PaymentMethod $m) => $m->value, PaymentMethod::cases()))],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
