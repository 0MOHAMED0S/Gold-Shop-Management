<?php

namespace App\Http\Requests\Recovery;

use App\Enums\RecoveryDiscrepancyStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReviewRecoveryDiscrepancyRequest extends FormRequest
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
            'new_status' => [
                'required',
                'string',
                Rule::in([
                    RecoveryDiscrepancyStatus::REVIEWED_ACKNOWLEDGED->value,
                    RecoveryDiscrepancyStatus::RESOLVED->value,
                ]),
            ],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
