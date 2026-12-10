<?php

namespace App\Enums;

enum BranchTransferItemStatus: string
{
    case IN_TRANSIT = 'in_transit';
    case ACCEPTED = 'accepted';
    case CANCELLED = 'cancelled';
}
