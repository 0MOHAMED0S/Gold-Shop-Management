<?php

namespace App\Exceptions;

final class SyncTreasuryRetiredException extends DomainException
{
    public function __construct(
        string $message,
        public readonly string $treasuryCode,
        public readonly int $blockedTreasuryId,
    ) {
        parent::__construct(
            $message,
            'TREASURY_RETIRED',
            409,
            [
                'treasury_code' => $treasuryCode,
                'blocked_treasury_id' => $blockedTreasuryId,
            ]
        );
    }

    public static function forTreasury(string $treasuryCode, int $treasuryId): self
    {
        return new self(
            "Operating treasury '{$treasuryCode}' has been permanently retired (soft-deleted) and requires explicit manual resolution.",
            $treasuryCode,
            $treasuryId
        );
    }
}
