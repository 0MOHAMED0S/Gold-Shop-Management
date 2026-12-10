<?php

namespace App\Enums;

enum TreasuryMovementType: string
{
    case SALE_INFLOW = 'sale_inflow';
    case MERCHANT_PAYMENT_OUTFLOW = 'merchant_payment_outflow';
    case MERCHANT_PAYMENT_REVERSAL_INFLOW = 'merchant_payment_reversal_inflow';
}
