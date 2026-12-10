<?php

namespace App\Enums;

enum RecoveryVerdict: string
{
    case PENDING = 'pending';
    case MATCHED = 'matched';
    case DISCREPANCIES_DETECTED = 'discrepancies_detected';
    case UNVERIFIABLE = 'unverifiable';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
