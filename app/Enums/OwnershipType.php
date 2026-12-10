<?php

namespace App\Enums;

enum OwnershipType: string
{
    case SHOP_OWNED = 'shop_owned';
    case CONSIGNMENT = 'consignment';
}
