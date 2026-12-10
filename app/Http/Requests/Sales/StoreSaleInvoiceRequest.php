<?php

namespace App\Http\Requests\Sales;

use App\Enums\PaymentMethod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSaleInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $updates = [];

        if (is_array($this->input('item_codes'))) {
            $updates['item_codes'] = array_map(
                static fn (mixed $code): mixed => is_string($code) ? strtoupper(trim($code)) : $code,
                $this->input('item_codes')
            );
        }

        if (is_string($this->input('invoice_number'))) {
            $trimmed = strtoupper(trim($this->input('invoice_number')));
            $updates['invoice_number'] = $trimmed !== '' ? $trimmed : null;
        }

        if (is_string($this->input('operation_number'))) {
            $trimmed = strtoupper(trim($this->input('operation_number')));
            $updates['operation_number'] = $trimmed !== '' ? $trimmed : null;
        }

        if (is_string($this->input('payment_method'))) {
            $trimmed = strtolower(trim($this->input('payment_method')));
            $updates['payment_method'] = $trimmed !== '' ? $trimmed : null;
        }

        if ($updates !== []) {
            $this->merge($updates);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'item_codes' => ['required_without:item_ids', 'prohibits:item_ids', 'array', 'min:1'],
            'item_codes.*' => ['required', 'string', 'max:64', 'distinct'],
            'item_ids' => ['required_without:item_codes', 'prohibits:item_codes', 'array', 'min:1'],
            'item_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'payment_method' => ['nullable', 'string', Rule::in(PaymentMethod::values())],
            'invoice_number' => ['nullable', 'string', 'max:64', 'regex:/^[A-Z0-9_-]+$/'],
            'operation_number' => ['nullable', 'string', 'max:64', 'regex:/^[A-Z0-9_-]+$/'],
            'customer_name' => ['nullable', 'string', 'max:150'],
            'customer_phone' => ['nullable', 'string', 'max:32'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
