<?php

namespace App\Http\Requests\Sync;

use Illuminate\Foundation\Http\FormRequest;

class StorePosDeviceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('device_code'))) {
            $this->merge([
                'device_code' => strtoupper(trim($this->input('device_code'))),
            ]);
        }

        if (is_string($this->input('name'))) {
            $this->merge([
                'name' => trim($this->input('name')),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'device_code' => ['required', 'string', 'max:64', 'regex:/^[A-Z0-9_-]+$/'],
            'name' => ['required', 'string', 'min:2', 'max:150'],
        ];
    }
}
