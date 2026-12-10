<?php

namespace App\Enums;

enum MerchantDocumentStatus: string
{
    case ACTIVE = 'active';
    case REVERSED = 'reversed';
}
