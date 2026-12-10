<?php

namespace App\Enums;

enum GoldItemStatus: string
{
    case PENDING_APPROVAL = 'pending_approval';
    case AVAILABLE = 'available';
    case IN_TRANSIT = 'in_transit';
    case SOLD = 'sold';
    case MELTED_SCRAP = 'melted_scrap';
    case RETURNED_TO_MERCHANT = 'returned_to_merchant';

    public function isSellableOrTransferable(): bool
    {
        return $this === self::AVAILABLE;
    }
}
