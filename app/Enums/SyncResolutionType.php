<?php

namespace App\Enums;

enum SyncResolutionType: string
{
    case CLOSED_PERIOD = 'closed_period';
    case TREASURY_RETIRED = 'treasury_retired';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
