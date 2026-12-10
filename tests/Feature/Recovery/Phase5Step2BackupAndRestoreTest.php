<?php

namespace Tests\Feature\Recovery;

use App\Enums\GoldItemStatus;
use App\Enums\OwnershipType;
use App\Enums\RecoveryRunStatus;
use App\Exceptions\RecoveryException;
use App\Models\AuditLog;
use App\Models\BusinessPeriod;
use App\Models\DailyClosing;
use App\Models\IdempotencyKey;
use App\Models\InventoryMovement;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Merchant;
use App\Models\ReceiptDelivery;
use App\Models\RecoveryRun;
use App\Models\Treasury;
use App\Models\TreasuryMovement;
use App\Services\Recovery\ShopBackupService;
use App\Services\Recovery\ShopRestoreService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\CreatesSyncFixtures;
use Tests\Support\TruncatesDatabaseTables;
use Tests\TestCase;

class Phase5Step2BackupAndRestoreTest extends TestCase
{
    use CreatesSyncFixtures;
    use DatabaseTruncation;
    use TruncatesDatabaseTables;

    private string $tempBackupsDir;

    private string $originalEnv;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalEnv = (string) $this->app['env'];
        $this->seed(RoleAndPermissionSeeder::class);
        $this->initIsolatedFakeReceiptStore();

        $this->tempBackupsDir = storage_path('framework/testing/backups_step2_'.Str::uuid());
        mkdir($this->tempBackupsDir, 0775, true);
        config()->set('recovery.backups.path', $this->tempBackupsDir);
        config()->set('recovery.durable.capture_enabled', false);
    }

    protected function tearDown(): void
    {
        try {
            $this->app['env'] = $this->originalEnv;
            $this->cleanupIsolatedFakeReceiptStore();
            $this->removeDirectory($this->tempBackupsDir);
            $this->truncateAllTables();
        } finally {
            parent::tearDown();
        }
    }

    public function test_backup_exports_strictly_target_shop_and_selective_restore_never_touches_shop_b(): void
    {
        $fxA = $this->createBranchedSyncShopFixture('BKP-A');
        $fxB = $this->createBranchlessSyncShopFixture('BKP-B');

        $shopA = $fxA['shop'];
        $branchA1 = $fxA['branch1'];
        $ownerA = $fxA['owner'];
        $cashierA = $fxA['cashier'];
        $headersA = ['X-Branch-Id' => (string) $branchA1->id];

        $shopB = $fxB['shop'];
        $ownerB = $fxB['owner'];
        $cashierB = $fxB['cashier'];

        $today = now($shopA->timezone)->toDateString();
        $pA = $this->actingAs($ownerA)->postJson('/api/v1/periods', ['business_date' => $today], ['Idempotency-Key' => 'bkp-pa']);
        $pA->assertStatus(201);
        $periodAId = (int) $pA->json('data.id');

        $pB = $this->actingAs($ownerB)->postJson('/api/v1/periods', ['business_date' => $today], ['Idempotency-Key' => 'bkp-pb']);
        $pB->assertStatus(201);

        $itemA0 = $this->createDirectAvailableGoldItem($shopA, $branchA1, 'P0', 500_000, 5_000);
        $itemA1 = $this->createDirectAvailableGoldItem($shopA, $branchA1, 'P1', 1_200_000, 10_000);
        $itemA2 = $this->createDirectAvailableGoldItem($shopA, $branchA1, 'P2', 1_800_000, 15_000);

        $this->createDirectAvailableGoldItem($shopB, null, 'P0', 700_000, 6_000);
        $this->createDirectAvailableGoldItem($shopB, null, 'P1', 1_500_000, 12_000);

        // Pre-backup sale in Shop A ('OP-100') and Shop B ('OP-100').
        $this->actingAs($cashierA)->postJson('/api/v1/sales', [
            'item_codes' => ['P0'],
            'operation_number' => 'OP-100',
        ], array_merge($headersA, ['Idempotency-Key' => 'pre-a-0']))->assertStatus(201);

        $this->actingAs($cashierB)->postJson('/api/v1/sales', [
            'item_codes' => ['P0'],
            'operation_number' => 'OP-100',
        ], ['Idempotency-Key' => 'pre-b-0'])->assertStatus(201);

        // 1. Capture pre-sales backup of Shop A ONLY!
        $backupSvc = app(ShopBackupService::class);
        $manifest = $backupSvc->createBackup($shopA->id, 'shop-a-pre-sales', $ownerA);

        $this->assertSame($shopA->id, $manifest->shopId);
        $this->assertSame(['OP-100'], $manifest->operationNumbers);
        $this->assertSame(1, $manifest->tableRowCounts['invoices']);
        $this->assertFileExists($manifest->snapshotPath);
        $this->assertFileExists($manifest->manifestPath);

        // Verify snapshot contains ZERO Shop B rows and ZERO global/DR tables!
        $verified = $backupSvc->loadVerifiedSnapshot($shopA->id, 'shop-a-pre-sales');
        foreach ($verified['data']['tables'] as $tbl => $rows) {
            foreach ($rows as $row) {
                $this->assertSame($shopA->id, (int) $row['shop_id'], "Foreign tenant row leaked into {$tbl} backup!");
            }
        }
        $this->assertArrayNotHasKey('recovery_runs', $verified['data']['tables']);
        $this->assertArrayNotHasKey('migrations', $verified['data']['tables']);

        // 2. Post-backup activity in BOTH Shop A and Shop B!
        $this->actingAs($cashierA)->postJson('/api/v1/sales', [
            'item_codes' => ['P1'],
            'operation_number' => 'OP-501',
        ], array_merge($headersA, ['Idempotency-Key' => 'post-a-1']))->assertStatus(201);

        $this->actingAs($cashierA)->postJson('/api/v1/sales', [
            'item_codes' => ['P2'],
            'operation_number' => 'OP-502',
        ], array_merge($headersA, ['Idempotency-Key' => 'post-a-2']))->assertStatus(201);

        $this->actingAs($ownerA)->postJson("/api/v1/periods/{$periodAId}/close", [
            'notes' => 'Closed post-backup',
        ], ['Idempotency-Key' => 'post-a-close'])->assertStatus(200);

        $bPostSale = $this->actingAs($cashierB)->postJson('/api/v1/sales', [
            'item_codes' => ['P1'],
            'operation_number' => 'OP-501',
        ], ['Idempotency-Key' => 'post-b-1']);
        $bPostSale->assertStatus(201);

        $shopBInvoicesBefore = Invoice::query()->forShop($shopB->id)->orderBy('id')->get()->toArray();
        $shopBTreasuryBefore = (int) Treasury::query()->forShop($shopB->id)->value('balance_piasters');

        // 3. Execute Shop A selective restore!
        $restoreSvc = app(ShopRestoreService::class);
        $result = $restoreSvc->restore(
            shopId: $shopA->id,
            snapshotId: 'shop-a-pre-sales',
            confirmShopCode: $shopA->code,
            restoreKey: 'step2-restore-clean',
            actor: $ownerA,
        );

        $this->assertFalse($result['replayed']);
        $this->assertFalse($result['resumed']);
        $this->assertSame([], $result['remapped_ids']);

        // Shop A is reverted strictly to pre-sales state!
        $this->assertSame(1, Invoice::query()->forShop($shopA->id)->count());
        $this->assertSame('OP-100', Invoice::query()->forShop($shopA->id)->value('operation_number'));
        $this->assertSame(GoldItemStatus::SOLD, $itemA0->fresh()->status);
        $this->assertSame(GoldItemStatus::AVAILABLE, $itemA1->fresh()->status);
        $this->assertSame(GoldItemStatus::AVAILABLE, $itemA2->fresh()->status);
        $this->assertSame(500_000, (int) Treasury::query()->forShop($shopA->id)->where('branch_id', $branchA1->id)->value('balance_piasters'));
        $this->assertSame(0, DailyClosing::query()->forShop($shopA->id)->count());
        $this->assertSame('open', BusinessPeriod::query()->findOrFail($periodAId)->status->value);

        // Recovery audit logs preserved (Invariant #7)!
        $this->assertGreaterThanOrEqual(
            2,
            AuditLog::query()->where('shop_id', $shopA->id)->where('action', 'like', 'recovery.%')->count()
        );

        // Shop B is 100% UNCHANGED!
        $this->assertSame($shopBInvoicesBefore, Invoice::query()->forShop($shopB->id)->orderBy('id')->get()->toArray());
        $this->assertSame($shopBTreasuryBefore, (int) Treasury::query()->forShop($shopB->id)->value('balance_piasters'));
        $this->assertSame(2_200_000, $shopBTreasuryBefore);
    }

    public function test_dr_q3_occupied_foreign_tenant_ids_are_never_overwritten_and_all_dependent_fks_remap(): void
    {
        $fxA = $this->createBranchedSyncShopFixture('RMP-A');
        $fxB = $this->createBranchlessSyncShopFixture('RMP-B');

        $shopA = $fxA['shop'];
        $branchA1 = $fxA['branch1'];
        $ownerA = $fxA['owner'];
        $cashierA = $fxA['cashier'];
        $headersA = ['X-Branch-Id' => (string) $branchA1->id];

        $shopB = $fxB['shop'];
        $cashierB = $fxB['cashier'];

        $today = now($shopA->timezone)->toDateString();
        $this->actingAs($ownerA)->postJson('/api/v1/periods', ['business_date' => $today], ['Idempotency-Key' => 'rmp-pa'])->assertStatus(201);

        $merchantA = Merchant::query()->create([
            'shop_id' => $shopA->id,
            'code' => 'MRC-RMP',
            'name' => 'Remap Merchant',
            'is_active' => true,
            'created_by' => $ownerA->id,
        ]);

        $itemA = $this->createDirectAvailableGoldItem($shopA, $branchA1, 'RMP-P1', 1_200_000, 10_000);
        $itemA->update([
            'ownership_type' => OwnershipType::CONSIGNMENT->value,
            'merchant_id' => $merchantA->id,
            'consignment_settlement_status' => 'unsettled',
        ]);

        // Create a consigned sale in Shop A -> produces invoice, invoice_item, inventory_movement,
        // treasury_movement, receipt_delivery, idempotency_key, audit_log, AND consignment journal_entry + journal_lines!
        $saleA = $this->actingAs($cashierA)->postJson('/api/v1/sales', [
            'item_codes' => ['RMP-P1'],
            'operation_number' => 'OP-REMAP-1',
        ], array_merge($headersA, ['Idempotency-Key' => 'rmp-sale-1']));
        $saleA->assertStatus(201);

        $origInvoiceId = (int) $saleA->json('data.id');
        $origJournalId = (int) JournalEntry::query()->forShop($shopA->id)->value('id');
        $this->assertGreaterThan(0, $origInvoiceId);
        $this->assertGreaterThan(0, $origJournalId);

        // Take Shop A backup INCLUDING this consigned sale!
        $backupSvc = app(ShopBackupService::class);
        $backupSvc->createBackup($shopA->id, 'shop-a-with-sale', $ownerA);

        // Simulate catastrophic loss of Shop A's sale + journal rows AND Shop B legitimately occupying those EXACT PKs!
        DB::transaction(function () use ($shopA, $shopB, $origInvoiceId, $origJournalId, $cashierB): void {
            DB::table('receipt_deliveries')->where('shop_id', $shopA->id)->delete();
            DB::table('idempotency_keys')->where('shop_id', $shopA->id)->delete();
            DB::table('invoice_items')->where('shop_id', $shopA->id)->delete();
            DB::table('inventory_movements')->where('shop_id', $shopA->id)->delete();
            DB::table('treasury_movements')->where('shop_id', $shopA->id)->delete();
            DB::table('journal_lines')->where('shop_id', $shopA->id)->delete();
            DB::table('journal_entries')->where('shop_id', $shopA->id)->delete();
            DB::table('invoices')->where('shop_id', $shopA->id)->delete();

            // Shop B occupies exact PK $origInvoiceId in `invoices` and $origJournalId in `journal_entries`!
            $trsBId = (int) DB::table('treasuries')->insertGetId([
                'uuid' => (string) Str::uuid(),
                'shop_id' => $shopB->id,
                'branch_id' => null,
                'code' => 'TRS-B-OCC',
                'name' => 'Shop B Treasury',
                'currency_code' => 'EGP',
                'balance_piasters' => 9_000_000,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('invoices')->insert([
                'id' => $origInvoiceId,
                'uuid' => (string) Str::uuid(),
                'shop_id' => $shopB->id,
                'branch_id' => null,
                'treasury_id' => $trsBId,
                'invoice_number' => 'INV-SHOP-B-OCC',
                'operation_number' => 'OP-B-OCC',
                'status' => 'completed',
                'currency_code' => 'EGP',
                'subtotal_piasters' => 9_000_000,
                'total_piasters' => 9_000_000,
                'total_weight_mg' => 50_000,
                'payment_method' => 'cash',
                'sold_by' => $cashierB->id,
                'sold_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $bpBId = (int) DB::table('business_periods')->insertGetId([
                'uuid' => (string) Str::uuid(),
                'shop_id' => $shopB->id,
                'period_number' => 1,
                'business_date' => now()->toDateString(),
                'status' => 'open',
                'opened_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('journal_entries')->insert([
                'id' => $origJournalId,
                'uuid' => (string) Str::uuid(),
                'shop_id' => $shopB->id,
                'business_period_id' => $bpBId,
                'entry_number' => 'JE-SHOP-B-OCC',
                'entry_type' => 'manual_adjustment',
                'description' => 'Shop B occupying journal PK',
                'posted_at' => now(),
                'created_at' => now(),
            ]);
        });

        // Execute Shop A restore -> MUST NEVER overwrite Shop B's rows AND MUST remap every dependent Shop A FK!
        $restoreSvc = app(ShopRestoreService::class);
        $res = $restoreSvc->restore(
            shopId: $shopA->id,
            snapshotId: 'shop-a-with-sale',
            confirmShopCode: $shopA->code,
            restoreKey: 'step2-remap-test',
            actor: $ownerA,
        );

        // 1. Shop B's occupying rows at $origInvoiceId & $origJournalId remain 100% UNTOUCHED!
        $shopBOccupyingInvoice = Invoice::query()->findOrFail($origInvoiceId);
        $this->assertSame($shopB->id, (int) $shopBOccupyingInvoice->shop_id);
        $this->assertSame('INV-SHOP-B-OCC', $shopBOccupyingInvoice->invoice_number);

        $shopBOccupyingJournal = JournalEntry::query()->findOrFail($origJournalId);
        $this->assertSame($shopB->id, (int) $shopBOccupyingJournal->shop_id);
        $this->assertSame('JE-SHOP-B-OCC', $shopBOccupyingJournal->entry_number);

        // 2. Shop A's restored invoice & journal got new remapped PKs recorded in remapped_ids!
        $this->assertArrayHasKey('invoices', $res['remapped_ids']);
        $this->assertArrayHasKey('journal_entries', $res['remapped_ids']);
        $newInvoiceId = $res['remapped_ids']['invoices'][$origInvoiceId];
        $newJournalId = $res['remapped_ids']['journal_entries'][$origJournalId];
        $this->assertNotSame($origInvoiceId, $newInvoiceId);
        $this->assertNotSame($origJournalId, $newJournalId);

        // 3. EVERY dependent child FK, polymorphic link, AND embedded JSON payload points to $newInvoiceId / $newJournalId!
        $restoredInv = Invoice::query()->forShop($shopA->id)->findOrFail($newInvoiceId);
        $this->assertSame('OP-REMAP-1', $restoredInv->operation_number);

        $this->assertSame($newInvoiceId, (int) InvoiceItem::query()->forShop($shopA->id)->value('invoice_id'));
        $this->assertSame($newInvoiceId, (int) TreasuryMovement::query()->forShop($shopA->id)->value('source_id'));
        $this->assertSame($newInvoiceId, (int) InventoryMovement::query()->forShop($shopA->id)->where('source_type', Invoice::class)->value('source_id'));

        $rcpt = ReceiptDelivery::query()->forShop($shopA->id)->firstOrFail();
        $this->assertSame($newInvoiceId, (int) $rcpt->invoice_id);
        $this->assertSame($newInvoiceId, (int) $rcpt->decodedPayload()['invoice_id']);
        $this->assertSame('OP-REMAP-1', $rcpt->decodedPayload()['operation_number']);

        $idem = IdempotencyKey::query()->where('shop_id', $shopA->id)->where('idempotency_key', 'rmp-sale-1')->firstOrFail();
        $this->assertSame($newInvoiceId, (int) $idem->resource_id);
        $this->assertSame($newInvoiceId, (int) $idem->decodedResponseBody()['data']['id']);

        $restoredJe = JournalEntry::query()->forShop($shopA->id)->findOrFail($newJournalId);
        $this->assertSame((int) $itemA->id, (int) $restoredJe->source_id);
        $this->assertSame($newInvoiceId, (int) ($restoredJe->metadata['invoice_id'] ?? 0));
        $this->assertSame(2, JournalLine::query()->forShop($shopA->id)->where('journal_entry_id', $newJournalId)->count());
    }

    public function test_checkpointed_mid_restore_crash_resume_idempotent_rerun_checksum_and_prod_guards(): void
    {
        $fxA = $this->createBranchedSyncShopFixture('RES-A');
        $shopA = $fxA['shop'];
        $branchA1 = $fxA['branch1'];
        $ownerA = $fxA['owner'];
        $cashierA = $fxA['cashier'];
        $headersA = ['X-Branch-Id' => (string) $branchA1->id];

        $this->createDirectAvailableGoldItem($shopA, $branchA1, 'CR-1', 1_200_000);
        $this->actingAs($cashierA)->postJson('/api/v1/sales', [
            'item_codes' => ['CR-1'],
            'operation_number' => 'OP-CR-1',
        ], array_merge($headersA, ['Idempotency-Key' => 'cr-sale-1']))->assertStatus(201);

        $backupSvc = app(ShopBackupService::class);
        $manifest = $backupSvc->createBackup($shopA->id, 'crash-resume-snap', $ownerA);

        $restoreSvc = app(ShopRestoreService::class);

        // 1. Production safety guard blocks restore without explicit CLI config & flag!
        $this->app['env'] = 'production';
        config()->set('recovery.restore.allow_production_cli_restore', false);
        try {
            $restoreSvc->restore($shopA->id, 'crash-resume-snap', $shopA->code, 'prod-blocked', $ownerA, false);
            $this->fail('Expected RESTORE_BLOCKED_IN_PRODUCTION.');
        } catch (RecoveryException $e) {
            $this->assertSame('RESTORE_BLOCKED_IN_PRODUCTION', $e->errorCode);
            $this->assertSame(403, $e->statusCode);
        }
        $this->app['env'] = $this->originalEnv;

        // 2. Wrong confirmation shop code rejected!
        try {
            $restoreSvc->restore($shopA->id, 'crash-resume-snap', 'WRONG-CODE', 'wrong-confirm', $ownerA);
            $this->fail('Expected RESTORE_BLOCKED_IN_PRODUCTION on mismatched confirmation code.');
        } catch (RecoveryException $e) {
            $this->assertSame('RESTORE_BLOCKED_IN_PRODUCTION', $e->errorCode);
        }

        // 3. No destructive HTTP restore endpoint exists anywhere in registered routes (DR-Q2)!
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $this->assertStringNotContainsString(
                'restore',
                strtolower($route->uri()),
                'Destructive restore must NEVER be exposed over HTTP.'
            );
        }

        // 4. Mid-restore crash after `invoices` commits -> checkpoint saved -> resume completes with 0 duplicates!
        $crashed = false;
        try {
            $restoreSvc->restore(
                shopId: $shopA->id,
                snapshotId: 'crash-resume-snap',
                confirmShopCode: $shopA->code,
                restoreKey: 'resumable-key-1',
                actor: $ownerA,
                stepHook: static function (string $phase, string $table) use (&$crashed): void {
                    if (! $crashed && $phase === 'after_restore_table' && $table === 'invoices') {
                        $crashed = true;
                        throw new RuntimeException('Simulated mid-restore OS crash after invoices table');
                    }
                }
            );
            $this->fail('Expected simulated mid-restore crash.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Simulated mid-restore OS crash', $e->getMessage());
        }

        $failedRun = RecoveryRun::query()->where('shop_id', $shopA->id)->where('run_key', 'restore:resumable-key-1')->firstOrFail();
        $this->assertSame(RecoveryRunStatus::FAILED, $failedRun->status);
        $this->assertNull($failedRun->active_slot);

        // Resume with exact same restoreKey -> completes cleanly!
        $resumed = $restoreSvc->restore(
            shopId: $shopA->id,
            snapshotId: 'crash-resume-snap',
            confirmShopCode: $shopA->code,
            restoreKey: 'resumable-key-1',
            actor: $ownerA,
        );
        $this->assertTrue($resumed['resumed']);
        $this->assertFalse($resumed['replayed']);
        $this->assertSame(1, Invoice::query()->forShop($shopA->id)->count());
        $this->assertSame(1, InvoiceItem::query()->forShop($shopA->id)->count());
        $this->assertSame(1, TreasuryMovement::query()->forShop($shopA->id)->count());

        // Re-running completed restore with same restoreKey is strictly idempotent!
        $replayed = $restoreSvc->restore(
            shopId: $shopA->id,
            snapshotId: 'crash-resume-snap',
            confirmShopCode: $shopA->code,
            restoreKey: 'resumable-key-1',
            actor: $ownerA,
        );
        $this->assertTrue($replayed['replayed']);
        $this->assertSame(1, Invoice::query()->forShop($shopA->id)->count());
        $this->assertSame(1, TreasuryMovement::query()->forShop($shopA->id)->count());

        // 5. Tampering snapshot.json triggers 409 BACKUP_CHECKSUM_MISMATCH!
        file_put_contents($manifest->snapshotPath, ' ', FILE_APPEND);
        try {
            $restoreSvc->restore($shopA->id, 'crash-resume-snap', $shopA->code, 'tampered-key', $ownerA);
            $this->fail('Expected BACKUP_CHECKSUM_MISMATCH on tampered snapshot.');
        } catch (RecoveryException $e) {
            $this->assertSame('BACKUP_CHECKSUM_MISMATCH', $e->errorCode);
            $this->assertSame(409, $e->statusCode);
        }
    }

    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir.DIRECTORY_SEPARATOR.$entry;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } elseif (is_file($path)) {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
