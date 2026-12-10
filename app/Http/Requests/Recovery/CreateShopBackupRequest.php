<?php

namespace App\Http\Requests\Recovery;

use App\Support\Recovery\RecoveryPathGuard;
use Illuminate\Foundation\Http\FormRequest;

class CreateShopBackupRequest extends FormRequest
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
            'snapshot_id' => RecoveryPathGuard::validationRules(maxLength: 100),
        ];
    }
}
