<?php

namespace App\Enums;

enum SyncOperationType: string
{
    case SALE = 'sale';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
