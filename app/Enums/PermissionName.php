<?php

namespace App\Enums;

enum PermissionName: string
{
    // Platform administration (Super Admin scope)
    case PLATFORM_SHOPS_VIEW_ANY = 'platform.shops.view-any';
    case PLATFORM_SHOPS_VIEW = 'platform.shops.view';
    case PLATFORM_SHOPS_CREATE = 'platform.shops.create';
    case PLATFORM_SHOPS_UPDATE = 'platform.shops.update';
    case PLATFORM_SHOPS_TRANSFER_OWNERSHIP = 'platform.shops.transfer-ownership';

    // Tenant Shop & Settings
    case SHOPS_VIEW = 'shops.view';
    case SHOPS_UPDATE = 'shops.update';
    case SHOPS_SETTINGS_UPDATE = 'shops.settings.update';
    case SHOPS_TRANSFER_OWNERSHIP = 'shops.transfer-ownership';

    // Branches
    case BRANCHES_VIEW = 'branches.view';
    case BRANCHES_CREATE = 'branches.create';
    case BRANCHES_UPDATE = 'branches.update';
    case BRANCHES_ACCESS_ALL = 'branches.access-all';

    // Employees & Assignments
    case USERS_VIEW = 'users.view';
    case USERS_CREATE = 'users.create';
    case USERS_UPDATE = 'users.update';
    case USERS_ASSIGN_BRANCHES = 'users.assign-branches';
    case USERS_ASSIGN_ROLES = 'users.assign-roles';

    // Audit Logs
    case AUDIT_LOGS_VIEW = 'audit-logs.view';

    // Phase 1: Inventory Lifecycle (Ticket 04)
    case INVENTORY_VIEW = 'inventory.view';
    case INVENTORY_MANAGE = 'inventory.manage';
    case WORKSHOP_MANAGE = 'workshop.manage';
    case WORKSHOP_APPROVE_WASTAGE = 'workshop.approve-wastage';
    case TRANSFERS_CREATE = 'transfers.create';
    case TRANSFERS_ACCEPT = 'transfers.accept';
    case TRANSFERS_CANCEL = 'transfers.cancel';
    case CONSIGNMENT_MANAGE = 'consignment.manage';

    // Phase 2: Sales & Treasury (Ticket 01)
    case SALES_CREATE = 'sales.create';
    case SALES_VIEW = 'sales.view';
    case TREASURY_VIEW = 'treasury.view';
    case TREASURY_MANAGE = 'treasury.manage';

    // Phase 3: Merchant Ledger & Daily Closing (Ticket 02)
    case MERCHANTS_VIEW = 'merchants.view';
    case MERCHANTS_MANAGE = 'merchants.manage';
    case LEDGER_VIEW = 'ledger.view';
    case LEDGER_POST = 'ledger.post';
    case LEDGER_REVERSE = 'ledger.reverse';
    case PERIOD_CLOSE = 'period.close';

    // Phase 4: Offline Sync & Receipts (Ticket 03)
    case SYNC_DEVICES_MANAGE = 'sync.devices.manage';
    case SYNC_SUBMIT = 'sync.submit';
    case SYNC_VIEW = 'sync.view';
    case RECEIPTS_RETRY = 'receipts.retry';

    // Phase 5: Disaster Recovery (Ticket 05)
    case RECOVERY_EXECUTE = 'recovery.execute';
    case RECOVERY_RECONCILE = 'recovery.reconcile';
    case RECOVERY_REVIEW_DISCREPANCIES = 'recovery.review-discrepancies';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case) => $case->value, self::cases());
    }

    /**
     * @return list<string>
     */
    public static function tenantAssignableValues(): array
    {
        return array_values(array_filter(
            self::values(),
            static fn (string $perm): bool => ! str_starts_with($perm, 'platform.')
        ));
    }
}
