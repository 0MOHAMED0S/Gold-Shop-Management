<?php

namespace App\Exceptions;

final class SyncException extends DomainException
{
    public static function deviceNotFound(): self
    {
        return new self(
            'POS device was not found in this shop.',
            'POS_DEVICE_NOT_FOUND',
            404
        );
    }

    public static function deviceCodeAlreadyExists(string $deviceCode): self
    {
        return new self(
            "POS device code '{$deviceCode}' already exists in this shop.",
            'POS_DEVICE_CODE_EXISTS',
            409,
            ['device_code' => $deviceCode]
        );
    }

    public static function deviceRevoked(string $deviceCode): self
    {
        return new self(
            "POS device '{$deviceCode}' has been revoked and cannot submit operations.",
            'POS_DEVICE_REVOKED',
            403,
            ['device_code' => $deviceCode]
        );
    }

    public static function deviceBranchMismatch(): self
    {
        return new self(
            'POS device does not belong to the active operating branch.',
            'POS_DEVICE_BRANCH_MISMATCH',
            403
        );
    }

    public static function deviceAlreadyRevoked(string $deviceCode): self
    {
        return new self(
            "POS device '{$deviceCode}' is already revoked.",
            'POS_DEVICE_ALREADY_REVOKED',
            409,
            ['device_code' => $deviceCode]
        );
    }

    public static function deviceAlreadyActive(string $deviceCode): self
    {
        return new self(
            "POS device '{$deviceCode}' is already active.",
            'POS_DEVICE_ALREADY_ACTIVE',
            409,
            ['device_code' => $deviceCode]
        );
    }

    public static function sequenceConflict(string $deviceCode, int $sequenceNumber): self
    {
        return new self(
            "Sequence number {$sequenceNumber} for device '{$deviceCode}' was already submitted with a different payload.",
            'SYNC_SEQUENCE_CONFLICT',
            409,
            [
                'device_code' => $deviceCode,
                'sequence_number' => $sequenceNumber,
            ]
        );
    }

    public static function batchIdempotencyInProgress(): self
    {
        return new self(
            'A sync batch with this Idempotency-Key is currently being processed. Retry shortly to retrieve the live outcome.',
            'IDEMPOTENCY_IN_PROGRESS',
            409
        );
    }

    public static function sequenceInvalid(string $message): self
    {
        return new self($message, 'SYNC_SEQUENCE_INVALID', 422);
    }

    public static function clientTimestampInFuture(int $maxSkewSeconds): self
    {
        return new self(
            "Client operation timestamp cannot be more than {$maxSkewSeconds} seconds in the future.",
            'SYNC_CLIENT_TIMESTAMP_IN_FUTURE',
            422,
            ['max_future_skew_seconds' => $maxSkewSeconds]
        );
    }

    public static function invalidPayload(string $message, array $details = []): self
    {
        return new self($message, 'SYNC_PAYLOAD_INVALID', 422, $details);
    }

    public static function notAwaitingResolution(string $currentStatus): self
    {
        return new self(
            "Sync operation cannot be manually resolved while in '{$currentStatus}' status.",
            'SYNC_OPERATION_NOT_AWAITING_RESOLUTION',
            409,
            ['current_status' => $currentStatus]
        );
    }

    public static function resolutionTypeMismatch(string $expected, ?string $actual): self
    {
        return new self(
            "Resolution endpoint requires resolution_type '{$expected}', but operation is held for '".($actual ?? 'none')."'.",
            'SYNC_RESOLUTION_TYPE_MISMATCH',
            409,
            [
                'expected_resolution_type' => $expected,
                'actual_resolution_type' => $actual,
            ]
        );
    }

    public static function notNextInSequence(int $sequenceNumber, int $expectedSequence): self
    {
        return new self(
            "Sync operation sequence {$sequenceNumber} cannot be resolved before expected next sequence {$expectedSequence}.",
            'SYNC_OPERATION_NOT_NEXT_IN_SEQUENCE',
            409,
            [
                'sequence_number' => $sequenceNumber,
                'expected_sequence' => $expectedSequence,
            ]
        );
    }

    public static function targetTreasuryUnavailable(string $message = 'Selected treasury does not exist, is inactive, or has been retired.'): self
    {
        return new self($message, 'TARGET_TREASURY_UNAVAILABLE', 422);
    }

    public static function crossBranchTreasuryNotAllowed(): self
    {
        return new self(
            'Cannot route an offline branch sale into another branch treasury.',
            'CROSS_BRANCH_TREASURY_NOT_ALLOWED',
            422
        );
    }

    public static function centralTreasuryAccessRequired(): self
    {
        return new self(
            'All-branches access is required to route a branch sale to a shop-level central treasury.',
            'CENTRAL_TREASURY_ACCESS_REQUIRED',
            403
        );
    }
}
