<?php

namespace App\Enums;

enum ShopStatus: string
{
    case ACTIVE = 'active';
    case SUSPENDED = 'suspended';
    case ARCHIVED = 'archived';

    public function isOperational(): bool
    {
        return $this === self::ACTIVE;
    }
}
