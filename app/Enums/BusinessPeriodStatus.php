<?php

namespace App\Enums;

enum BusinessPeriodStatus: string
{
    case OPEN = 'open';
    case CLOSING = 'closing';
    case CLOSED = 'closed';
}
