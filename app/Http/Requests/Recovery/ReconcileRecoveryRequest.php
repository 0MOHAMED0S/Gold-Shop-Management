<?php

namespace App\Http\Requests\Recovery;

use Illuminate\Foundation\Http\FormRequest;

class ReconcileRecoveryRequest extends FormRequest
{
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
            'recovery_run_id' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
