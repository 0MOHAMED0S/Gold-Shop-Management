<?php

namespace App\Http\Requests\Sync;

use App\Enums\PaymentMethod;
use App\Enums\SyncOperationType;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSyncOperationRequest extends FormRequest
{
    private const STRICT_ISO8601_WITH_TZ_REGEX = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/';

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $updates = [];

        if (is_string($this->input('device_code'))) {
            $updates['device_code'] = strtoupper(trim($this->input('device_code')));
        }

        if (is_string($this->input('operation_type'))) {
            $updates['operation_type'] = strtolower(trim($this->input('operation_type')));
        }

        $payload = $this->input('payload');
        if (is_array($payload)) {
            if (isset($payload['item_codes']) && is_array($payload['item_codes'])) {
                $payload['item_codes'] = array_map(
                    static fn (mixed $code): mixed => is_string($code) ? strtoupper(trim($code)) : $code,
                    $payload['item_codes']
                );
            }
            if (isset($payload['payment_method']) && is_string($payload['payment_method'])) {
                $trimmed = strtolower(trim($payload['payment_method']));
                $payload['payment_method'] = $trimmed !== '' ? $trimmed : null;
            }
            if (isset($payload['invoice_number']) && is_string($payload['invoice_number'])) {
                $trimmed = strtoupper(trim($payload['invoice_number']));
                $payload['invoice_number'] = $trimmed !== '' ? $trimmed : null;
            }
            if (isset($payload['operation_number']) && is_string($payload['operation_number'])) {
                $trimmed = strtoupper(trim($payload['operation_number']));
                $payload['operation_number'] = $trimmed !== '' ? $trimmed : null;
            }
            $updates['payload'] = $payload;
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
            'device_id' => ['required_without:device_code', 'prohibits:device_code', 'integer', 'min:1'],
            'device_code' => ['required_without:device_id', 'prohibits:device_id', 'string', 'max:64'],
            'sequence_number' => ['required', 'integer', 'min:1'],
            'operation_type' => ['nullable', 'string', Rule::in(SyncOperationType::values())],
            'client_operation_id' => ['nullable', 'string', 'max:128'],
            'client_created_at' => ['required', 'string', 'max:64', $this->iso8601WithTimezoneRule()],
            'payload' => ['required', 'array'],
            'payload.item_codes' => ['required_without:payload.item_ids', 'prohibits:payload.item_ids', 'array', 'min:1'],
            'payload.item_codes.*' => ['required', 'string', 'max:64', 'distinct'],
            'payload.item_ids' => ['required_without:payload.item_codes', 'prohibits:payload.item_codes', 'array', 'min:1'],
            'payload.item_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'payload.payment_method' => ['nullable', 'string', Rule::in(PaymentMethod::values())],
            'payload.invoice_number' => ['nullable', 'string', 'max:64', 'regex:/^[A-Z0-9_-]+$/'],
            'payload.operation_number' => ['nullable', 'string', 'max:64', 'regex:/^[A-Z0-9_-]+$/'],
            'payload.customer_name' => ['nullable', 'string', 'max:150'],
            'payload.customer_phone' => ['nullable', 'string', 'max:32'],
            'payload.notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    private function iso8601WithTimezoneRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value)) {
                $fail("The {$attribute} field must be a valid ISO-8601 timestamp with timezone offset.");

                return;
            }

            $trimmed = trim($value);
            if (preg_match(self::STRICT_ISO8601_WITH_TZ_REGEX, $trimmed) !== 1) {
                $fail("The {$attribute} field must be a valid ISO-8601 timestamp with an explicit timezone offset or Z.");

                return;
            }

            [$year, $month, $day] = array_map('intval', explode('-', substr($trimmed, 0, 10)));
            [$hour, $minute, $second] = array_map('intval', explode(':', substr($trimmed, 11, 8)));

            if (! checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
                $fail("The {$attribute} field contains an invalid calendar date or time.");
            }
        };
    }
}
