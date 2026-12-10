<?php

namespace App\Http\Requests\Ledger;

use Illuminate\Foundation\Http\FormRequest;

class StoreJournalEntryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('entry_number'))) {
            $this->merge(['entry_number' => strtoupper(trim((string) $this->input('entry_number')))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'entry_number' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^[A-Z0-9_-]+$/'],
            'description' => ['required', 'string', 'max:500'],
            'merchant_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'branch_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'lines' => ['required', 'array', 'min:2'],
            'lines.*.ledger_account_id' => ['required', 'integer', 'min:1'],
            'lines.*.debit_piasters' => ['sometimes', 'integer', 'min:0', 'max:100000000000000'],
            'lines.*.credit_piasters' => ['sometimes', 'integer', 'min:0', 'max:100000000000000'],
            'lines.*.debit_mg' => ['sometimes', 'integer', 'min:0', 'max:100000000000'],
            'lines.*.credit_mg' => ['sometimes', 'integer', 'min:0', 'max:100000000000'],
            'lines.*.karat' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:24'],
            'lines.*.memo' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }
}
