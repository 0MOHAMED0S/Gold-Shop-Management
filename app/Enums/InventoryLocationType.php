<?php

namespace App\Enums;

enum InventoryLocationType: string
{
    case BRANCH = 'branch';
    case SHOP = 'shop';
    case WORKSHOP = 'workshop';
    case IN_TRANSIT = 'in_transit';
    case PENDING_APPROVAL = 'pending_approval';
    case WASTAGE = 'wastage';
    case SOLD = 'sold';
    case RETURNED_TO_MERCHANT = 'returned_to_merchant';
}
