<?php

namespace App\Enums;

enum SyncPeriodResolutionAction: string
{
    case POST_TO_CURRENT_OPEN_PERIOD = 'post_to_current_open_period';
    case REJECT = 'reject';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
