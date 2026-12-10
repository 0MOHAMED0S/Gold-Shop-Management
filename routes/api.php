<?php

use App\Http\Controllers\Api\V1\Admin\AdminRecoveryController;
use App\Http\Controllers\Api\V1\Admin\ShopController as AdminShopController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\Inventory\BranchTransferController;
use App\Http\Controllers\Api\V1\Inventory\ConsignmentController;
use App\Http\Controllers\Api\V1\Inventory\GoldItemController;
use App\Http\Controllers\Api\V1\Inventory\InventoryReportController;
use App\Http\Controllers\Api\V1\Inventory\ScrapGoldLotController;
use App\Http\Controllers\Api\V1\Inventory\WorkshopController;
use App\Http\Controllers\Api\V1\Ledger\BusinessPeriodController;
use App\Http\Controllers\Api\V1\Ledger\JournalEntryController;
use App\Http\Controllers\Api\V1\Ledger\LedgerAccountController;
use App\Http\Controllers\Api\V1\Ledger\MerchantController;
use App\Http\Controllers\Api\V1\Ledger\MerchantPaymentController;
use App\Http\Controllers\Api\V1\Ledger\MerchantPurchaseController;
use App\Http\Controllers\Api\V1\Ledger\MerchantSettlementController;
use App\Http\Controllers\Api\V1\Receipts\ReceiptDeliveryController;
use App\Http\Controllers\Api\V1\Recovery\RecoveryController;
use App\Http\Controllers\Api\V1\Sales\SaleController;
use App\Http\Controllers\Api\V1\Sales\TreasuryController;
use App\Http\Controllers\Api\V1\Shop\AuditLogController;
use App\Http\Controllers\Api\V1\Shop\BranchController;
use App\Http\Controllers\Api\V1\Shop\CurrentShopController;
use App\Http\Controllers\Api\V1\Shop\ShopUserController;
use App\Http\Controllers\Api\V1\Sync\PosDeviceController;
use App\Http\Controllers\Api\V1\Sync\SyncOperationController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Authentication Endpoints (Part 6 Specification)
|--------------------------------------------------------------------------
*/
Route::prefix('auth')->group(function (): void {
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:auth-login');
    Route::post('forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:auth-password');
    Route::post('reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:auth-password');

    Route::middleware(['auth:sanctum', 'user.active', 'throttle:api'])->group(function (): void {
        Route::post('logout', [AuthController::class, 'logout']);
        Route::get('me', [AuthController::class, 'me']);
    });
});

/*
|--------------------------------------------------------------------------
| V1 API Endpoints
|--------------------------------------------------------------------------
*/
Route::prefix('v1')->middleware(['auth:sanctum', 'user.active', 'throttle:api'])->group(function (): void {
    // Platform Administration (Super Admin strictly isolated from tenant operations)
    Route::prefix('admin')->middleware('platform.admin')->group(function (): void {
        Route::get('shops', [AdminShopController::class, 'index']);
        Route::post('shops', [AdminShopController::class, 'store']);
        Route::get('shops/{shop}', [AdminShopController::class, 'show'])->whereNumber('shop');
        Route::patch('shops/{shop}', [AdminShopController::class, 'update'])->whereNumber('shop');
        Route::post('shops/{shop}/transfer-ownership', [AdminShopController::class, 'transferOwnership'])
            ->whereNumber('shop');
        Route::post('shops/{shop}/employees', [AdminShopController::class, 'storeEmployee'])
            ->whereNumber('shop');

        // Phase 5: Platform-Level Disaster Recovery (DR-Q2 — zero destructive HTTP restore endpoint!)
        Route::get('recovery/durable-store/verify', [AdminRecoveryController::class, 'verifyDurableStore']);
        Route::get('shops/{shop}/recovery/backups', [AdminRecoveryController::class, 'indexBackups'])->whereNumber('shop');
        Route::post('shops/{shop}/recovery/backups', [AdminRecoveryController::class, 'storeBackup'])->whereNumber('shop');
        Route::get('shops/{shop}/recovery/runs', [AdminRecoveryController::class, 'indexRuns'])->whereNumber('shop');
        Route::post('shops/{shop}/recovery/runs', [AdminRecoveryController::class, 'storeRun'])->whereNumber('shop');
        Route::get('shops/{shop}/recovery/runs/{recoveryRun}', [AdminRecoveryController::class, 'showRun'])
            ->whereNumber(['shop', 'recoveryRun']);
        Route::post('shops/{shop}/recovery/runs/{recoveryRun}/resume', [AdminRecoveryController::class, 'resumeRun'])
            ->whereNumber(['shop', 'recoveryRun']);
        Route::post('shops/{shop}/recovery/reconcile', [AdminRecoveryController::class, 'reconcile'])->whereNumber('shop');
        Route::get('shops/{shop}/recovery/discrepancies', [AdminRecoveryController::class, 'indexDiscrepancies'])
            ->whereNumber('shop');
        Route::get('shops/{shop}/recovery/discrepancies/{recoveryDiscrepancy}', [AdminRecoveryController::class, 'showDiscrepancy'])
            ->whereNumber(['shop', 'recoveryDiscrepancy']);
    });

    // Tenant Operational & Management Scope
    Route::prefix('shops')->middleware('tenant.context')->group(function (): void {
        Route::get('current', [CurrentShopController::class, 'showCurrent']);
        Route::patch('current', [CurrentShopController::class, 'updateCurrent']);
        Route::post('current/transfer-ownership', [CurrentShopController::class, 'transferOwnership']);

        Route::get('operating-context', [CurrentShopController::class, 'operatingContext']);
        Route::get('branch-context', [CurrentShopController::class, 'branchContext'])
            ->middleware('branch.context');

        Route::get('branches', [BranchController::class, 'index']);
        Route::post('branches', [BranchController::class, 'store']);
        Route::get('branches/{branch}', [BranchController::class, 'show'])->whereNumber('branch');
        Route::patch('branches/{branch}', [BranchController::class, 'update'])->whereNumber('branch');

        Route::get('users', [ShopUserController::class, 'index']);
        Route::post('users', [ShopUserController::class, 'store']);
        Route::get('users/{user}', [ShopUserController::class, 'show'])->whereNumber('user');
        Route::patch('users/{user}', [ShopUserController::class, 'update'])->whereNumber('user');
        Route::put('users/{user}/branches', [ShopUserController::class, 'assignBranches'])->whereNumber('user');
        Route::put('users/{user}/roles', [ShopUserController::class, 'assignRoles'])->whereNumber('user');

        Route::get('audit-logs', [AuditLogController::class, 'index']);

        // Direct ID endpoints protected strictly by ShopPolicy ($user->shop_id === $shop->id)
        Route::get('{shop}', [CurrentShopController::class, 'showById'])->whereNumber('shop');
        Route::patch('{shop}', [CurrentShopController::class, 'updateById'])->whereNumber('shop');
    });

    // Phase 1: Inventory Lifecycle (Tenant-Scoped Operational Endpoints)
    Route::prefix('inventory')->middleware('tenant.context')->group(function (): void {
        // Items & Reporting
        Route::get('items', [GoldItemController::class, 'index']);
        Route::get('items/{goldItem}', [GoldItemController::class, 'show'])->whereNumber('goldItem');
        Route::get('reconciliation', [InventoryReportController::class, 'reconciliation']);
        Route::get('movements', [InventoryReportController::class, 'movements']);

        // Scrap Gold
        Route::get('scrap-lots', [ScrapGoldLotController::class, 'index']);
        Route::post('scrap-lots', [ScrapGoldLotController::class, 'store'])
            ->middleware('branch.context');
        Route::get('scrap-lots/{scrapGoldLot}', [ScrapGoldLotController::class, 'show'])
            ->whereNumber('scrapGoldLot');

        // Workshop Dispatch, Receipt & Wastage Approval
        Route::get('workshop-orders', [WorkshopController::class, 'index']);
        Route::post('scrap-lots/{scrapGoldLot}/workshop-orders', [WorkshopController::class, 'storeOrder'])
            ->whereNumber('scrapGoldLot')
            ->middleware('branch.context');
        Route::get('workshop-orders/{workshopOrder}', [WorkshopController::class, 'showOrder'])
            ->whereNumber('workshopOrder');
        Route::post('workshop-orders/{workshopOrder}/receipts', [WorkshopController::class, 'receiveOrder'])
            ->whereNumber('workshopOrder');
        Route::post('wastages/{wastageRecord}/approve', [WorkshopController::class, 'approveWastage'])
            ->whereNumber('wastageRecord');

        // Inter-Branch Transfers
        Route::get('transfers', [BranchTransferController::class, 'index']);
        Route::post('transfers', [BranchTransferController::class, 'store'])
            ->middleware('branch.context');
        Route::get('transfers/{branchTransfer}', [BranchTransferController::class, 'show'])
            ->whereNumber('branchTransfer');
        Route::post('transfers/{branchTransfer}/accept', [BranchTransferController::class, 'accept'])
            ->whereNumber('branchTransfer');
        Route::post('transfers/{branchTransfer}/cancel', [BranchTransferController::class, 'cancel'])
            ->whereNumber('branchTransfer');

        // Consigned Gold
        Route::get('consignments', [ConsignmentController::class, 'index']);
        Route::post('consignments', [ConsignmentController::class, 'store'])
            ->middleware('branch.context');
        Route::get('consignments/{consignmentReceipt}', [ConsignmentController::class, 'show'])
            ->whereNumber('consignmentReceipt');
    });

    // Phase 2: Sales & Idempotency (Ticket 01 — Tenant-Scoped Operational Endpoints)
    Route::middleware('tenant.context')->group(function (): void {
        Route::get('sales', [SaleController::class, 'index']);
        Route::post('sales', [SaleController::class, 'store'])
            ->middleware('branch.context');
        Route::get('sales/{invoice}', [SaleController::class, 'show'])
            ->whereNumber('invoice');

        Route::get('treasuries', [TreasuryController::class, 'index']);
        Route::get('treasuries/movements', [TreasuryController::class, 'movements']);
    });

    // Phase 3: Merchant Ledger & Daily Closing (Ticket 02 — Tenant-Scoped Operational Endpoints)
    Route::middleware('tenant.context')->group(function (): void {
        // Merchants & Ledger-Derived Statements
        Route::get('merchants', [MerchantController::class, 'index']);
        Route::post('merchants', [MerchantController::class, 'store']);
        Route::get('merchants/{merchant}', [MerchantController::class, 'show'])->whereNumber('merchant');
        Route::patch('merchants/{merchant}', [MerchantController::class, 'update'])->whereNumber('merchant');
        Route::get('merchants/{merchant}/statement', [MerchantController::class, 'statement'])->whereNumber('merchant');

        // Merchant Purchases, Gold-to-Money Settlements & Linked Payments
        Route::get('merchants/{merchant}/purchases', [MerchantPurchaseController::class, 'index'])->whereNumber('merchant');
        Route::post('merchants/{merchant}/purchases', [MerchantPurchaseController::class, 'store'])->whereNumber('merchant');
        Route::get('purchases/{merchantPurchase}', [MerchantPurchaseController::class, 'show'])->whereNumber('merchantPurchase');
        Route::post('purchases/{merchantPurchase}/reverse', [MerchantPurchaseController::class, 'reverse'])->whereNumber('merchantPurchase');

        Route::get('merchants/{merchant}/settlements', [MerchantSettlementController::class, 'index'])->whereNumber('merchant');
        Route::post('merchants/{merchant}/settlements', [MerchantSettlementController::class, 'store'])->whereNumber('merchant');
        Route::get('settlements/{merchantSettlement}', [MerchantSettlementController::class, 'show'])->whereNumber('merchantSettlement');
        Route::post('settlements/{merchantSettlement}/reverse', [MerchantSettlementController::class, 'reverse'])->whereNumber('merchantSettlement');

        Route::get('merchants/{merchant}/payments', [MerchantPaymentController::class, 'index'])->whereNumber('merchant');
        Route::post('merchants/{merchant}/payments', [MerchantPaymentController::class, 'store'])->whereNumber('merchant');
        Route::get('payments/{merchantPayment}', [MerchantPaymentController::class, 'show'])->whereNumber('merchantPayment');
        Route::post('payments/{merchantPayment}/reverse', [MerchantPaymentController::class, 'reverse'])->whereNumber('merchantPayment');

        // General Ledger Accounts & Dual-Unit Journals
        Route::get('ledger/accounts', [LedgerAccountController::class, 'index']);
        Route::get('ledger/journals', [JournalEntryController::class, 'index']);
        Route::post('ledger/journals', [JournalEntryController::class, 'store']);
        Route::get('ledger/journals/{journalEntry}', [JournalEntryController::class, 'show'])->whereNumber('journalEntry');
        Route::post('ledger/journals/{journalEntry}/reverse', [JournalEntryController::class, 'reverse'])->whereNumber('journalEntry');

        // Business Periods & Immutable Daily Closing Snapshots
        Route::get('periods', [BusinessPeriodController::class, 'index']);
        Route::post('periods', [BusinessPeriodController::class, 'store']);
        Route::post('periods/close', [BusinessPeriodController::class, 'closeCurrent']);
        Route::get('periods/{businessPeriod}', [BusinessPeriodController::class, 'show'])->whereNumber('businessPeriod');
        Route::post('periods/{businessPeriod}/close', [BusinessPeriodController::class, 'close'])->whereNumber('businessPeriod');
        Route::get('periods/{businessPeriod}/statement', [BusinessPeriodController::class, 'statement'])->whereNumber('businessPeriod');
    });

    // Phase 4: Offline POS Gold Sales Synchronization & Transactional Receipt Outbox (Ticket 03)
    Route::middleware('tenant.context')->group(function (): void {
        // POS Device Management & Authorization Lifecycle
        Route::get('sync/devices', [PosDeviceController::class, 'index']);
        Route::post('sync/devices', [PosDeviceController::class, 'store'])
            ->middleware('branch.context');
        Route::get('sync/devices/{posDevice}', [PosDeviceController::class, 'show'])->whereNumber('posDevice');
        Route::patch('sync/devices/{posDevice}', [PosDeviceController::class, 'update'])->whereNumber('posDevice');
        Route::post('sync/devices/{posDevice}/revoke', [PosDeviceController::class, 'revoke'])->whereNumber('posDevice');
        Route::post('sync/devices/{posDevice}/activate', [PosDeviceController::class, 'activate'])->whereNumber('posDevice');

        // Offline Sync Operation & Batch Ingestion, Inspection & Separate Manual Resolution
        Route::get('sync/operations', [SyncOperationController::class, 'index']);
        Route::post('sync/operations', [SyncOperationController::class, 'store'])
            ->middleware('branch.context');
        Route::post('sync/batches', [SyncOperationController::class, 'storeBatch'])
            ->middleware('branch.context');
        Route::get('sync/operations/{syncOperation}', [SyncOperationController::class, 'show'])->whereNumber('syncOperation');
        Route::post('sync/operations/{syncOperation}/resolve-period', [SyncOperationController::class, 'resolvePeriod'])
            ->whereNumber('syncOperation');
        Route::post('sync/operations/{syncOperation}/resolve-treasury', [SyncOperationController::class, 'resolveTreasury'])
            ->whereNumber('syncOperation');

        // Transactional Receipt Outbox Monitoring & Manual Retry
        Route::get('receipts/deliveries', [ReceiptDeliveryController::class, 'index']);
        Route::get('receipts/deliveries/{receiptDelivery}', [ReceiptDeliveryController::class, 'show'])->whereNumber('receiptDelivery');
        Route::post('receipts/deliveries/{receiptDelivery}/retry', [ReceiptDeliveryController::class, 'retry'])
            ->whereNumber('receiptDelivery');
    });

    // Phase 5: Disaster Recovery & Cross-Source Reconciliation (Ticket 05 — Tenant Scope, DR-Q2 & DR-Q5)
    Route::prefix('recovery')->middleware('tenant.context')->group(function (): void {
        Route::get('runs', [RecoveryController::class, 'indexRuns']);
        Route::post('runs', [RecoveryController::class, 'storeRun']);
        Route::get('runs/{recoveryRun}', [RecoveryController::class, 'showRun'])->whereNumber('recoveryRun');
        Route::post('runs/{recoveryRun}/resume', [RecoveryController::class, 'resumeRun'])->whereNumber('recoveryRun');
        Route::post('reconcile', [RecoveryController::class, 'reconcile']);
        Route::get('discrepancies', [RecoveryController::class, 'indexDiscrepancies']);
        Route::get('discrepancies/{recoveryDiscrepancy}', [RecoveryController::class, 'showDiscrepancy'])
            ->whereNumber('recoveryDiscrepancy');
        Route::post('discrepancies/{recoveryDiscrepancy}/review', [RecoveryController::class, 'reviewDiscrepancy'])
            ->whereNumber('recoveryDiscrepancy');
    });
});
