<?php

namespace App\Support\Recovery;

/**
 * Authoritative 49-table + Phase 5 DR control-plane topology for tenant-scoped
 * backup and PK-targeted selective restore without FOREIGN_KEY_CHECKS=0.
 */
final class TenantTableTopology
{
    /**
     * Exact parent -> child restoration order for all 34 shop_id-partitioned domain tables.
     *
     * Respects all 148 live foreign keys cleanly once:
     * - shops row is updated in-place (Cycle 1: shops <-> users)
     * - gold_items.in_transit_transfer_id is nulled prior to delete and restored with gold_items (Cycle 2: gold_items <-> branch_transfers)
     * - journal_entries deletes reversals before originals and inserts originals before reversals (Self-FK 3)
     *
     * @return list<string>
     */
    public static function restoreOrder(): array
    {
        return [
            // Phase 0: Core Tenant Tables
            'shop_settings',
            'branches',
            'users',
            'branch_user',

            // Phase 3: Master Ledger & Period Roots
            'merchants',
            'ledger_accounts',
            'business_periods',

            // Phase 2: Treasuries
            'treasuries',

            // Phase 1: Inventory Lifecycle
            'scrap_gold_lots',
            'workshop_orders',
            'workshop_receipts',
            'wastage_records',
            'consignment_receipts',
            'branch_transfers',
            'gold_items',
            'branch_transfer_items',
            'branch_transfer_receipts',
            'branch_transfer_receipt_items',

            // Phase 2: Sales, Inventory & Treasury Movements (inventory_movements after invoices for polymorphic source_id)
            'invoices',
            'invoice_items',
            'inventory_movements',
            'treasury_movements',

            // Phase 3: Journals, Merchant Documents & Daily Closings
            'journal_entries',
            'journal_lines',
            'merchant_purchases',
            'merchant_settlements',
            'merchant_settlement_items',
            'merchant_payments',
            'daily_closings',

            // Phase 4: Offline Sync & Transactional Receipt Outbox
            'pos_devices',
            'sync_operations',
            'receipt_deliveries',

            // Cross-Phase Infrastructure (Tenant-Scoped)
            'idempotency_keys',
            'audit_logs',
        ];
    }

    /**
     * Exact child -> parent deletion order for Shop A post-backup row cleanup.
     *
     * @return list<string>
     */
    public static function deleteOrder(): array
    {
        return array_reverse(self::restoreOrder());
    }

    /**
     * Phase 5 DR control-plane tables: carry shop_id, but are STRICTLY EXCLUDED
     * from Shop A pre-sales backup purge/restore so DR checkpoints & discrepancies survive restores!
     *
     * @return list<string>
     */
    public static function controlPlaneTables(): array
    {
        return [
            'recovery_runs',
            'recovery_run_steps',
            'recovery_discrepancies',
            'recovery_discrepancy_reviews',
        ];
    }

    /**
     * Stored generated columns across tenant tables that MUST be omitted from INSERT/UPDATE DML
     * so MariaDB 10.4+ and MySQL 8.0+ recompute them automatically without SQLSTATE 3105.
     *
     * @return array<string, list<string>>
     */
    public static function generatedColumns(): array
    {
        return [
            'treasuries' => ['branch_scope_id'],
            'ledger_accounts' => ['merchant_scope_id', 'system_role_key'],
            'business_periods' => ['open_slot'],
            'recovery_runs' => ['active_slot'],
        ];
    }

    /**
     * @return list<string>
     */
    public static function generatedColumnsForTable(string $table): array
    {
        return self::generatedColumns()[$table] ?? [];
    }

    /**
     * Non-tenant global, framework, and platform root tables (never deleted during Shop A restore).
     *
     * @return list<string>
     */
    public static function globalAndRootTables(): array
    {
        return [
            'shops',
            'migrations',
            'cache',
            'cache_locks',
            'jobs',
            'job_batches',
            'failed_jobs',
            'sessions',
            'password_reset_tokens',
            'personal_access_tokens',
            'roles',
            'permissions',
            'role_has_permissions',
            'model_has_roles',
            'model_has_permissions',
        ];
    }

    /**
     * Documented nullable FK cycle edges that require explicit pre-delete nulling / post-insert restoration
     * so restore succeeds with FOREIGN_KEY_CHECKS=1.
     *
     * @return list<array{child: string, parent: string, column: string}>
     */
    public static function documentedCycles(): array
    {
        return [
            ['child' => 'shops', 'parent' => 'users', 'column' => 'owner_user_id'],
            ['child' => 'gold_items', 'parent' => 'branch_transfers', 'column' => 'in_transit_transfer_id'],
            ['child' => 'journal_entries', 'parent' => 'journal_entries', 'column' => 'reversed_entry_id'],
        ];
    }

    /**
     * Complete map of foreign-key columns (excluding shop_id) for every table in restoreOrder(),
     * enabling DR-Q3 old_id -> new_id remapping whenever an original PK is occupied by another tenant.
     *
     * @return array<string, array<string, string>>
     */
    public static function foreignKeyColumns(): array
    {
        return [
            'shop_settings' => [],
            'branches' => [],
            'users' => [],
            'branch_user' => [
                'branch_id' => 'branches',
                'user_id' => 'users',
                'assigned_by' => 'users',
            ],
            'merchants' => [
                'created_by' => 'users',
            ],
            'ledger_accounts' => [
                'merchant_id' => 'merchants',
            ],
            'business_periods' => [
                'opened_by' => 'users',
                'closed_by' => 'users',
            ],
            'treasuries' => [
                'branch_id' => 'branches',
            ],
            'scrap_gold_lots' => [
                'branch_id' => 'branches',
                'created_by' => 'users',
            ],
            'workshop_orders' => [
                'branch_id' => 'branches',
                'scrap_lot_id' => 'scrap_gold_lots',
                'dispatched_by' => 'users',
            ],
            'workshop_receipts' => [
                'branch_id' => 'branches',
                'workshop_order_id' => 'workshop_orders',
                'received_by' => 'users',
            ],
            'wastage_records' => [
                'branch_id' => 'branches',
                'workshop_order_id' => 'workshop_orders',
                'workshop_receipt_id' => 'workshop_receipts',
                'approved_by' => 'users',
            ],
            'consignment_receipts' => [
                'branch_id' => 'branches',
                'merchant_id' => 'merchants',
                'received_by' => 'users',
            ],
            'branch_transfers' => [
                'from_branch_id' => 'branches',
                'to_branch_id' => 'branches',
                'created_by' => 'users',
                'cancelled_by' => 'users',
            ],
            'gold_items' => [
                'branch_id' => 'branches',
                'consignment_receipt_id' => 'consignment_receipts',
                'merchant_id' => 'merchants',
                'source_scrap_lot_id' => 'scrap_gold_lots',
                'in_transit_transfer_id' => 'branch_transfers',
                'workshop_order_id' => 'workshop_orders',
                'workshop_receipt_id' => 'workshop_receipts',
                'created_by' => 'users',
            ],
            'branch_transfer_items' => [
                'branch_transfer_id' => 'branch_transfers',
                'gold_item_id' => 'gold_items',
                'accepted_by' => 'users',
            ],
            'branch_transfer_receipts' => [
                'branch_id' => 'branches',
                'branch_transfer_id' => 'branch_transfers',
                'received_by' => 'users',
            ],
            'branch_transfer_receipt_items' => [
                'branch_transfer_id' => 'branch_transfers',
                'branch_transfer_item_id' => 'branch_transfer_items',
                'branch_transfer_receipt_id' => 'branch_transfer_receipts',
                'gold_item_id' => 'gold_items',
            ],
            'inventory_movements' => [
                'from_branch_id' => 'branches',
                'to_branch_id' => 'branches',
                'gold_item_id' => 'gold_items',
                'scrap_lot_id' => 'scrap_gold_lots',
                'actor_user_id' => 'users',
            ],
            'invoices' => [
                'branch_id' => 'branches',
                'treasury_id' => 'treasuries',
                'business_period_id' => 'business_periods',
                'sold_by' => 'users',
            ],
            'invoice_items' => [
                'invoice_id' => 'invoices',
                'gold_item_id' => 'gold_items',
            ],
            'treasury_movements' => [
                'branch_id' => 'branches',
                'treasury_id' => 'treasuries',
                'actor_user_id' => 'users',
            ],
            'journal_entries' => [
                'branch_id' => 'branches',
                'merchant_id' => 'merchants',
                'business_period_id' => 'business_periods',
                'reversed_entry_id' => 'journal_entries',
                'posted_by' => 'users',
            ],
            'journal_lines' => [
                'journal_entry_id' => 'journal_entries',
                'ledger_account_id' => 'ledger_accounts',
                'merchant_id' => 'merchants',
            ],
            'merchant_purchases' => [
                'merchant_id' => 'merchants',
                'business_period_id' => 'business_periods',
                'journal_entry_id' => 'journal_entries',
                'reversed_by_journal_id' => 'journal_entries',
                'created_by' => 'users',
                'reversed_by' => 'users',
            ],
            'merchant_settlements' => [
                'merchant_id' => 'merchants',
                'business_period_id' => 'business_periods',
                'journal_entry_id' => 'journal_entries',
                'reversed_by_journal_id' => 'journal_entries',
                'created_by' => 'users',
                'reversed_by' => 'users',
            ],
            'merchant_settlement_items' => [
                'merchant_settlement_id' => 'merchant_settlements',
                'gold_item_id' => 'gold_items',
                'active_gold_item_id' => 'gold_items',
            ],
            'merchant_payments' => [
                'branch_id' => 'branches',
                'merchant_id' => 'merchants',
                'business_period_id' => 'business_periods',
                'settlement_id' => 'merchant_settlements',
                'treasury_id' => 'treasuries',
                'treasury_movement_id' => 'treasury_movements',
                'reversal_treasury_movement_id' => 'treasury_movements',
                'journal_entry_id' => 'journal_entries',
                'reversed_by_journal_id' => 'journal_entries',
                'created_by' => 'users',
                'reversed_by' => 'users',
            ],
            'daily_closings' => [
                'business_period_id' => 'business_periods',
                'closed_by' => 'users',
            ],
            'pos_devices' => [
                'branch_id' => 'branches',
                'registered_by' => 'users',
                'revoked_by' => 'users',
            ],
            'sync_operations' => [
                'branch_id' => 'branches',
                'device_id' => 'pos_devices',
                'submitted_by_user_id' => 'users',
                'result_invoice_id' => 'invoices',
                'blocked_business_period_id' => 'business_periods',
                'posted_business_period_id' => 'business_periods',
                'blocked_treasury_id' => 'treasuries',
                'selected_treasury_id' => 'treasuries',
                'resolved_by_user_id' => 'users',
            ],
            'receipt_deliveries' => [
                'branch_id' => 'branches',
                'invoice_id' => 'invoices',
            ],
            'idempotency_keys' => [],
            'audit_logs' => [
                'branch_id' => 'branches',
                'actor_user_id' => 'users',
            ],
        ];
    }

    /**
     * Polymorphic (type_column, id_column) pairs across tenant tables that must be remapped
     * whenever the referenced parent primary key is remapped (DR-Q3).
     *
     * @return array<string, list<array{type_column: string, id_column: string}>>
     */
    public static function polymorphicColumns(): array
    {
        return [
            'inventory_movements' => [
                ['type_column' => 'source_type', 'id_column' => 'source_id'],
            ],
            'treasury_movements' => [
                ['type_column' => 'source_type', 'id_column' => 'source_id'],
            ],
            'journal_entries' => [
                ['type_column' => 'source_type', 'id_column' => 'source_id'],
            ],
            'idempotency_keys' => [
                ['type_column' => 'resource_type', 'id_column' => 'resource_id'],
            ],
            'audit_logs' => [
                ['type_column' => 'auditable_type', 'id_column' => 'auditable_id'],
            ],
        ];
    }

    public static function morphClassToTable(?string $morphClass): ?string
    {
        if ($morphClass === null || trim($morphClass) === '') {
            return null;
        }

        return match (ltrim(trim($morphClass), '\\')) {
            'App\Models\Shop' => 'shops',
            'App\Models\ShopSetting' => 'shop_settings',
            'App\Models\Branch' => 'branches',
            'App\Models\User' => 'users',
            'App\Models\BranchUser' => 'branch_user',
            'App\Models\Merchant' => 'merchants',
            'App\Models\LedgerAccount' => 'ledger_accounts',
            'App\Models\BusinessPeriod' => 'business_periods',
            'App\Models\Treasury' => 'treasuries',
            'App\Models\ScrapGoldLot' => 'scrap_gold_lots',
            'App\Models\WorkshopOrder' => 'workshop_orders',
            'App\Models\WorkshopReceipt' => 'workshop_receipts',
            'App\Models\WastageRecord' => 'wastage_records',
            'App\Models\ConsignmentReceipt' => 'consignment_receipts',
            'App\Models\BranchTransfer' => 'branch_transfers',
            'App\Models\GoldItem' => 'gold_items',
            'App\Models\BranchTransferItem' => 'branch_transfer_items',
            'App\Models\BranchTransferReceipt' => 'branch_transfer_receipts',
            'App\Models\BranchTransferReceiptItem' => 'branch_transfer_receipt_items',
            'App\Models\InventoryMovement' => 'inventory_movements',
            'App\Models\Invoice' => 'invoices',
            'App\Models\InvoiceItem' => 'invoice_items',
            'App\Models\TreasuryMovement' => 'treasury_movements',
            'App\Models\JournalEntry' => 'journal_entries',
            'App\Models\JournalLine' => 'journal_lines',
            'App\Models\MerchantPurchase' => 'merchant_purchases',
            'App\Models\MerchantSettlement' => 'merchant_settlements',
            'App\Models\MerchantSettlementItem' => 'merchant_settlement_items',
            'App\Models\MerchantPayment' => 'merchant_payments',
            'App\Models\DailyClosing' => 'daily_closings',
            'App\Models\PosDevice' => 'pos_devices',
            'App\Models\SyncOperation' => 'sync_operations',
            'App\Models\ReceiptDelivery' => 'receipt_deliveries',
            'App\Models\IdempotencyKey' => 'idempotency_keys',
            'App\Models\AuditLog' => 'audit_logs',
            default => null,
        };
    }
}
