<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

trait TruncatesDatabaseTables
{
    protected function truncateAllTables(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');

        try {
            foreach ([
                'recovery_discrepancy_reviews',
                'recovery_discrepancies',
                'recovery_run_steps',
                'recovery_runs',
                'audit_logs',
                'idempotency_keys',
                'receipt_deliveries',
                'sync_operations',
                'pos_devices',
                'daily_closings',
                'merchant_payments',
                'merchant_settlement_items',
                'merchant_settlements',
                'merchant_purchases',
                'journal_lines',
                'journal_entries',
                'treasury_movements',
                'invoice_items',
                'invoices',
                'treasuries',
                'inventory_movements',
                'branch_transfer_receipt_items',
                'branch_transfer_receipts',
                'branch_transfer_items',
                'branch_transfers',
                'wastage_records',
                'workshop_receipts',
                'workshop_orders',
                'gold_items',
                'consignment_receipts',
                'scrap_gold_lots',
                'business_periods',
                'ledger_accounts',
                'merchants',
                'branch_user',
                'personal_access_tokens',
                'model_has_roles',
                'model_has_permissions',
                'role_has_permissions',
                'roles',
                'permissions',
                'branches',
                'shop_settings',
                'users',
                'shops',
            ] as $table) {
                DB::table($table)->truncate();
            }
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }
    }
}
