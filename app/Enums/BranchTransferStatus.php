<?php

namespace App\Enums;

enum BranchTransferStatus: string
{
    case IN_TRANSIT = 'in_transit';
    case PARTIALLY_ACCEPTED = 'partially_accepted';
    case COMPLETED = 'completed';
    case CANCELLED = 'cancelled';
}
