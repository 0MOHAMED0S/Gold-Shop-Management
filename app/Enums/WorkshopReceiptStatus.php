<?php

namespace App\Enums;

enum WorkshopReceiptStatus: string
{
    case PENDING_OWNER_APPROVAL = 'pending_owner_approval';
    case APPROVED = 'approved';
}
