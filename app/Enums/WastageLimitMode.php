<?php

namespace App\Enums;

enum WastageLimitMode: string
{
    case FIXED_MG = 'fixed_mg';
    case PER_GRAM_MG = 'per_gram_mg';
}
