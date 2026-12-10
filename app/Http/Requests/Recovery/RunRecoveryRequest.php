<?php

namespace App\Http\Requests\Recovery;

use App\Support\Recovery\RecoveryPathGuard;
use Illuminate\Foundation\Http\FormRequest;

class RunRecoveryRequest extends FormRequest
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
            'backup_snapshot_id' => RecoveryPathGuard::validationRules(maxLength: 128),
            'run_key' => ['nullable', 'string', 'max:128', 'regex:/^[A-Za-z0-9:._-]+$/'],
        ];
    }
}
