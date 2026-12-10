<?php

namespace App\Enums;

/**
 * DR-Q6: Strictly bounded to Ticket 05 authoritative scope (approved cashier sales and daily closings).
 */
enum DurableOperationType: string
{
    case SALE = 'sale';
    case DAILY_CLOSING = 'daily_closing';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
