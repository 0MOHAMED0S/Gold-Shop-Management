<?php

namespace App\Enums;

enum SyncTreasuryResolutionAction: string
{
    case POST_WITH_TREASURY = 'post_with_treasury';
    case REJECT = 'reject';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
