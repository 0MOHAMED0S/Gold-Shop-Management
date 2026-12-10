<?php

namespace App\Http\Requests\Sync;

use App\Enums\SyncTreasuryResolutionAction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ResolveSyncTreasuryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $updates = [];

        if (is_string($this->input('action'))) {
            $updates['action'] = strtolower(trim($this->input('action')));
        }

        if (is_string($this->input('reason'))) {
            $updates['reason'] = trim($this->input('reason'));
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
            'action' => ['required', 'string', Rule::in(SyncTreasuryResolutionAction::values())],
            'target_treasury_id' => [
                'required_if:action,'.SyncTreasuryResolutionAction::POST_WITH_TREASURY->value,
                'prohibited_if:action,'.SyncTreasuryResolutionAction::REJECT->value,
                'nullable',
                'integer',
                'min:1',
            ],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ];
    }
}
