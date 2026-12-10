<?php

namespace App\Enums;

enum WorkshopOrderStatus: string
{
    case DISPATCHED = 'dispatched';
    case PENDING_OWNER_APPROVAL = 'pending_owner_approval';
    case COMPLETED = 'completed';
}
