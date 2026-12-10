<?php

namespace App\Enums;

enum WastageStatus: string
{
    case PENDING_APPROVAL = 'pending_approval';
    case APPROVED = 'approved';
    case AUTO_APPROVED = 'auto_approved';

    public function isApproved(): bool
    {
        return $this === self::APPROVED || $this === self::AUTO_APPROVED;
    }
}
