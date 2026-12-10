<?php

namespace App\Enums;

enum ScrapLotStatus: string
{
    case AVAILABLE = 'available';
    case PARTIALLY_IN_WORKSHOP = 'partially_in_workshop';
    case IN_WORKSHOP = 'in_workshop';
    case DEPLETED = 'depleted';
}
