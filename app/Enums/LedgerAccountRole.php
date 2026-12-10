<?php

namespace App\Enums;

enum LedgerAccountRole: string
{
    case GOLD_INVENTORY_ASSET = 'gold_inventory_asset';
    case MAKING_CHARGES_EXPENSE = 'making_charges_expense';
    case CASH_TREASURY_ASSET = 'cash_treasury_asset';
    case GOLD_CONVERSION_CLEARING = 'gold_conversion_clearing';
    case CONSIGNMENT_COST_CLEARING = 'consignment_cost_clearing';
    case MERCHANT_PAYABLE_GOLD = 'merchant_payable_gold';
    case MERCHANT_PAYABLE_MONEY = 'merchant_payable_money';
    case CUSTOM = 'custom';
}
