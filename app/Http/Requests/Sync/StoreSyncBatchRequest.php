<?php

namespace App\Http\Requests\Sync;

use App\Enums\PaymentMethod;
use App\Enums\SyncOperationType;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSyncBatchRequest extends FormRequest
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

        $operations = $this->input('operations');
        if (is_array($operations)) {
            foreach ($operations as $idx => $op) {
                if (! is_array($op)) {
                    continue;
                }
                if (isset($op['operation_type']) && is_string($op['operation_type'])) {
                    $op['operation_type'] = strtolower(trim($op['operation_type']));
                }
                if (isset($op['payload']) && is_array($op['payload'])) {
                    if (isset($op['payload']['item_codes']) && is_array($op['payload']['item_codes'])) {
                        $op['payload']['item_codes'] = array_map(
                            static fn (mixed $code): mixed => is_string($code) ? strtoupper(trim($code)) : $code,
                            $op['payload']['item_codes']
                        );
                    }
                    if (isset($op['payload']['payment_method']) && is_string($op['payload']['payment_method'])) {
                        $trimmed = strtolower(trim($op['payload']['payment_method']));
                        $op['payload']['payment_method'] = $trimmed !== '' ? $trimmed : null;
                    }
                    if (isset($op['payload']['invoice_number']) && is_string($op['payload']['invoice_number'])) {
                        $trimmed = strtoupper(trim($op['payload']['invoice_number']));
                        $op['payload']['invoice_number'] = $trimmed !== '' ? $trimmed : null;
                    }
                    if (isset($op['payload']['operation_number']) && is_string($op['payload']['operation_number'])) {
                        $trimmed = strtoupper(trim($op['payload']['operation_number']));
                        $op['payload']['operation_number'] = $trimmed !== '' ? $trimmed : null;
                    }
                }
                $operations[$idx] = $op;
            }
            $updates['operations'] = $operations;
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
        $maxBatch = max(1, (int) config('sync.max_batch_size', 100));

        return [
            'device_id' => ['required_without:device_code', 'prohibits:device_code', 'integer', 'min:1'],
            'device_code' => ['required_without:device_id', 'prohibits:device_id', 'string', 'max:64'],
            'operations' => ['required', 'array', 'min:1', "max:{$maxBatch}"],
            'operations.*.sequence_number' => ['required', 'integer', 'min:1', 'distinct'],
            'operations.*.operation_type' => ['nullable', 'string', Rule::in(SyncOperationType::values())],
            'operations.*.client_operation_id' => ['nullable', 'string', 'max:128'],
            'operations.*.client_created_at' => ['required', 'string', 'max:64', $this->iso8601WithTimezoneRule()],
            'operations.*.payload' => ['required', 'array'],
            'operations.*.payload.item_codes' => [
                'required_without:operations.*.payload.item_ids',
                'prohibits:operations.*.payload.item_ids',
                'array',
                'min:1',
                $this->uniqueWithinArrayRule(),
            ],
            'operations.*.payload.item_codes.*' => ['required', 'string', 'max:64'],
            'operations.*.payload.item_ids' => [
                'required_without:operations.*.payload.item_codes',
                'prohibits:operations.*.payload.item_codes',
                'array',
                'min:1',
                $this->uniqueWithinArrayRule(),
            ],
            'operations.*.payload.item_ids.*' => ['required', 'integer', 'min:1'],
            'operations.*.payload.payment_method' => ['nullable', 'string', Rule::in(PaymentMethod::values())],
            'operations.*.payload.invoice_number' => ['nullable', 'string', 'max:64', 'regex:/^[A-Z0-9_-]+$/'],
            'operations.*.payload.operation_number' => ['nullable', 'string', 'max:64', 'regex:/^[A-Z0-9_-]+$/'],
            'operations.*.payload.customer_name' => ['nullable', 'string', 'max:150'],
            'operations.*.payload.customer_phone' => ['nullable', 'string', 'max:32'],
            'operations.*.payload.notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    private function uniqueWithinArrayRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_array($value)) {
                return;
            }

            if (count($value) !== count(array_unique($value, SORT_REGULAR))) {
                $fail("The {$attribute} field must not contain duplicate items within the same operation.");
            }
        };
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
