<?php

namespace App\Enums;

enum JournalEntryType: string
{
    case MERCHANT_PURCHASE = 'merchant_purchase';
    case MERCHANT_SETTLEMENT = 'merchant_settlement';
    case MERCHANT_PAYMENT = 'merchant_payment';
    case CONSIGNMENT_SALE_PAYABLE = 'consignment_sale_payable';
    case REVERSAL = 'reversal';
    case MANUAL_ADJUSTMENT = 'manual_adjustment';
}
