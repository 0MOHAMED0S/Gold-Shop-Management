<?php

namespace App\Exceptions;

final class SyncClosedPeriodException extends DomainException
{
    public function __construct(
        string $message,
        public readonly string $intendedBusinessDate,
        public readonly ?int $blockedBusinessPeriodId = null,
    ) {
        parent::__construct(
            $message,
            'ORIGINAL_BUSINESS_PERIOD_CLOSED',
            409,
            array_filter([
                'intended_business_date' => $intendedBusinessDate,
                'blocked_business_period_id' => $blockedBusinessPeriodId,
            ], static fn (mixed $v): bool => $v !== null)
        );
    }

    public static function forDate(string $intendedBusinessDate, ?int $blockedPeriodId = null): self
    {
        return new self(
            "Original accounting business period for {$intendedBusinessDate} is closed; silent posting into a later period is prohibited.",
            $intendedBusinessDate,
            $blockedPeriodId
        );
    }
}
