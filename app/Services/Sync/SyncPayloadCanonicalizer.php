<?php

namespace App\Services\Sync;

use App\Enums\PaymentMethod;
use App\Enums\SyncOperationType;
use App\Exceptions\SyncException;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeImmutable;
use Throwable;

class SyncPayloadCanonicalizer
{
    private const STRICT_ISO8601_WITH_TZ_REGEX = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/';

    /**
     * Validate and parse a mandatory ISO-8601 client timestamp with explicit timezone offset or Z (R-Q1).
     */
    public function parseClientTimestamp(mixed $rawValue, ?int $maxFutureSkewSeconds = null): CarbonImmutable
    {
        if (! is_string($rawValue) || trim($rawValue) === '') {
            throw SyncException::invalidPayload('The client_created_at field is required.');
        }

        $trimmed = trim($rawValue);

        if (preg_match(self::STRICT_ISO8601_WITH_TZ_REGEX, $trimmed) !== 1) {
            throw SyncException::invalidPayload(
                'The client_created_at field must be a valid ISO-8601 timestamp with an explicit timezone offset or Z.'
            );
        }

        // Guard against calendar rollover (e.g., 2026-02-31) by validating date components strictly.
        $datePart = substr($trimmed, 0, 10);
        [$year, $month, $day] = array_map('intval', explode('-', $datePart));
        if (! checkdate($month, $day, $year)) {
            throw SyncException::invalidPayload('The client_created_at field contains an invalid calendar date.');
        }

        $timePart = substr($trimmed, 11, 8);
        [$hour, $minute, $second] = array_map('intval', explode(':', $timePart));
        if ($hour > 23 || $minute > 59 || $second > 59) {
            throw SyncException::invalidPayload('The client_created_at field contains an invalid time value.');
        }

        try {
            $parsed = CarbonImmutable::instance(new DateTimeImmutable($trimmed))->utc();
        } catch (Throwable) {
            throw SyncException::invalidPayload('The client_created_at field could not be parsed as a valid timestamp.');
        }

        $allowedSkew = max(0, $maxFutureSkewSeconds ?? (int) config('sync.max_future_clock_skew_seconds', 300));
        if ($parsed->gt(CarbonImmutable::now('UTC')->addSeconds($allowedSkew))) {
            throw SyncException::clientTimestampInFuture($allowedSkew);
        }

        return $parsed;
    }

    /**
     * Derive the intended accounting date strictly in the shop's configured timezone (R-Q1).
     */
    public function deriveIntendedBusinessDate(CarbonInterface $clientCreatedAtUtc, string $shopTimezone): string
    {
        $tz = trim($shopTimezone) !== '' ? $shopTimezone : 'UTC';

        return CarbonImmutable::instance($clientCreatedAtUtc)->setTimezone($tz)->toDateString();
    }

    /**
     * Canonicalize a sync operation payload (stripping client-forged shop_id/branch_id) and compute its SHA-256 hash.
     *
     * @param  array<string, mixed>  $rawPayload
     * @return array{canonical_payload: array<string, mixed>, payload_hash: string}
     */
    public function canonicalizeOperation(
        SyncOperationType $operationType,
        ?int $serverBranchId,
        array $rawPayload,
        CarbonInterface $clientCreatedAtUtc,
        string $intendedBusinessDate,
    ): array {
        $itemCodes = [];
        if (isset($rawPayload['item_codes']) && is_array($rawPayload['item_codes'])) {
            $itemCodes = array_values(array_map(
                static fn (mixed $code): string => strtoupper(trim((string) $code)),
                $rawPayload['item_codes']
            ));
            sort($itemCodes, SORT_STRING);
        }

        $itemIds = [];
        if (isset($rawPayload['item_ids']) && is_array($rawPayload['item_ids'])) {
            $itemIds = array_values(array_map('intval', $rawPayload['item_ids']));
            sort($itemIds, SORT_NUMERIC);
        }

        $paymentMethod = isset($rawPayload['payment_method']) && is_string($rawPayload['payment_method']) && trim($rawPayload['payment_method']) !== ''
            ? strtolower(trim($rawPayload['payment_method']))
            : PaymentMethod::CASH->value;

        $invoiceNumber = isset($rawPayload['invoice_number']) && is_string($rawPayload['invoice_number']) && trim($rawPayload['invoice_number']) !== ''
            ? strtoupper(trim($rawPayload['invoice_number']))
            : null;

        $operationNumber = isset($rawPayload['operation_number']) && is_string($rawPayload['operation_number']) && trim($rawPayload['operation_number']) !== ''
            ? strtoupper(trim($rawPayload['operation_number']))
            : null;

        $customerName = isset($rawPayload['customer_name']) && is_string($rawPayload['customer_name']) && trim($rawPayload['customer_name']) !== ''
            ? trim($rawPayload['customer_name'])
            : null;

        $customerPhone = isset($rawPayload['customer_phone']) && is_string($rawPayload['customer_phone']) && trim($rawPayload['customer_phone']) !== ''
            ? trim($rawPayload['customer_phone'])
            : null;

        $notes = isset($rawPayload['notes']) && is_string($rawPayload['notes']) && trim($rawPayload['notes']) !== ''
            ? trim($rawPayload['notes'])
            : null;

        $canonical = $this->recursiveSort([
            'operation_type' => $operationType->value,
            'branch_id' => $serverBranchId,
            'client_created_at_utc' => CarbonImmutable::instance($clientCreatedAtUtc)->utc()->format('Y-m-d\TH:i:s\Z'),
            'intended_business_date' => $intendedBusinessDate,
            'item_codes' => $itemCodes,
            'item_ids' => $itemIds,
            'payment_method' => $paymentMethod,
            'invoice_number' => $invoiceNumber,
            'operation_number' => $operationNumber,
            'customer_name' => $customerName,
            'customer_phone' => $customerPhone,
            'notes' => $notes,
        ]);

        return [
            'canonical_payload' => $canonical,
            'payload_hash' => hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR)),
        ];
    }

    /**
     * Build a deterministic canonical batch hash for batch-level Idempotency-Key conflict detection (Q3).
     *
     * @param  list<array{sequence_number: int, payload_hash: string}>  $operationDigests
     */
    public function hashBatch(int $deviceId, array $operationDigests): string
    {
        usort(
            $operationDigests,
            static fn (array $a, array $b): int => $a['sequence_number'] <=> $b['sequence_number']
        );

        $normalized = [
            'device_id' => $deviceId,
            'operations' => array_values(array_map(static fn (array $row): array => [
                'sequence_number' => (int) $row['sequence_number'],
                'payload_hash' => (string) $row['payload_hash'],
            ], $operationDigests)),
        ];

        return hash('sha256', json_encode($normalized, JSON_THROW_ON_ERROR));
    }

    private function recursiveSort(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map($this->recursiveSort(...), $value);
        }

        ksort($value);
        foreach ($value as $key => $item) {
            $value[$key] = $this->recursiveSort($item);
        }

        return $value;
    }
}
