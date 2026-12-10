<?php

namespace App\Enums;

/**
 * Mandatory Invariant #5: Reconciliation explicitly distinguishes missing, duplicated,
 * conflicting, and unverifiable cross-source anomalies.
 */
enum RecoveryDiscrepancyCategory: string
{
    case MISSING = 'missing';
    case DUPLICATED = 'duplicated';
    case CONFLICTING = 'conflicting';
    case UNVERIFIABLE = 'unverifiable';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
