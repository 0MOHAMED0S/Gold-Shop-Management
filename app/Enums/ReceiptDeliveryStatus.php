<?php

namespace App\Enums;

enum ReceiptDeliveryStatus: string
{
    case PENDING = 'pending';
    case SENDING = 'sending';
    case DELIVERED = 'delivered';
    case FAILED_PERMANENT = 'failed_permanent';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
