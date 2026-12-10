<?php

namespace App\Enums;

enum LedgerAccountType: string
{
    case ASSET = 'asset';
    case LIABILITY = 'liability';
    case EXPENSE = 'expense';
    case CLEARING = 'clearing';
}
