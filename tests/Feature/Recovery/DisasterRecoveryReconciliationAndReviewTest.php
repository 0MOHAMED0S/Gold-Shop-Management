<?php

namespace Tests\Feature\Recovery;

use App\Contracts\Receipts\ExternalReceiptClient;
use App\Enums\BusinessPeriodStatus;
use App\Enums\GoldItemStatus;
use App\Enums\RecoveryDiscrepancyCategory;
use App\Enums\RecoveryDiscrepancyStatus;
use App\Enums\RecoveryDiscrepancyType;
use App\Enums\RecoveryRunStatus;
use App\Enums\RecoveryVerdict;
use App\Enums\RoleName;
use App\Exceptions\ReceiptDeliveryException;
use App\Models\AuditLog;
use App\Models\BranchUser;
use App\Models\BusinessPeriod;
use App\Models\DailyClosing;
use App\Models\GoldItem;
use App\Models\InventoryMovement;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\ReceiptDelivery;
use App\Models\RecoveryDiscrepancy;
use App\Models\RecoveryDiscrepancyReview;
use App\Models\Treasury;
use App\Models\TreasuryMovement;
use App\Models\User;
use App\Services\Receipts\FakeExternalReceiptClient;
use App\Services\Receipts\ReceiptDeliveryWorkerService;
use App\Services\Recovery\CrossSourceReconciler;
use App\Services\Recovery\DurableStoreMaintenanceService;
use App\Services\Recovery\ShopBackupService;
use App\Services\Recovery\ShopRecoveryService;
use App\Services\Recovery\ShopRestoreService;
use App\Support\Receipts\ExternalReceiptRecord;
use App\Support\Receipts\ExternalReceiptResponse;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PDO;
use Tests\Support\CreatesRecoveryFixtures;
use Tests\Support\TruncatesDatabaseTables;
use Tests\TestCase;

class DisasterRecoveryReconciliationAndReviewTest extends TestCase
{
    use CreatesRecoveryFixtures;
    use TruncatesDatabaseTables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->truncateAllTables();
        $this->seedRolesAndPermissionsOnce();
        $this->setUpRecoveryIsolation();
    }

    protected function tearDown(): void
    {
        $this->tearDownRecoveryIsolation();
        parent::tearDown();
    }

    /**
     * T-REC-05: Missing durable cashier log entry + existing external receipt -> MANUAL_REVIEW_REQUIRED
     * with ZERO fabricated invoices, journals, treasury movements, inventory changes, or forged closing!
     */
    public function test_t_rec_05_missing_durable_log_and_orphaned_external_receipt_flags_manual_review_without_fabrication(): void
    {
        $shopA = $this->createRecoveryShopFixture('SHOP_MISS', 'Missing Source Shop A', hasBranches: true);
        $manifest = app(ShopBackupService::class)->createBackup((int) $shopA['shop']->id, 'snap_miss_pre');

        /** @var FakeExternalReceiptClient $fakeExternal */
        $fakeExternal = app(ExternalReceiptClient::class);
        /** @var ReceiptDeliveryWorkerService $worker */
        $worker = app(ReceiptDeliveryWorkerService::class);

        // Sale #1 (P1, OP-501) delivered externally (lost ACK) + Sale #2 (P2, OP-502) queued + Day 1 closed.
        Sanctum::actingAs($shopA['cashier']);
        $this->withHeaders(['Idempotency-Key' => 'idem-miss-1', 'X-Branch-Id' => (string) $shopA['branch1']->id])
            ->postJson('/api/v1/sales', ['item_codes' => ['P1'], 'payment_method' => 'cash', 'invoice_number' => 'INV-M1', 'operation_number' => 'OP-M1'])
            ->assertCreated();
        $rcptKey1 = ReceiptDelivery::buildIdempotencyKey((int) $shopA['shop']->id, 'INV-M1');
        $fakeExternal->armFault(FakeExternalReceiptClient::FAULT_DROP_ACK_AFTER_PERSIST, $rcptKey1, 1);
        $worker->processBatch(shopId: (int) $shopA['shop']->id, maxJobs: 1);

        $this->withHeaders(['Idempotency-Key' => 'idem-miss-2', 'X-Branch-Id' => (string) $shopA['branch1']->id])
            ->postJson('/api/v1/sales', ['item_codes' => ['P2'], 'payment_method' => 'cash', 'invoice_number' => 'INV-M2', 'operation_number' => 'OP-M2'])
            ->assertCreated();

        Sanctum::actingAs($shopA['owner']);
        $this->postJson('/api/v1/periods/close', [], ['Idempotency-Key' => 'idem-close-rev-1'])->assertOk();

        // Remove Sale #1 (OP-M1) from Shop A's separate SQLite durable store while leaving its external receipt intact!
        $deleted = $this->deleteDurableOperationForTest((int) $shopA['shop']->id, 'OP-M1');
        $this->assertSame(1, $deleted);

        // Restore Shop A to pre-sales backup and execute recovery.
        app(ShopRestoreService::class)->restore((int) $shopA['shop']->id, $manifest->snapshotId, (string) $shopA['shop']->code);

        $run = app(ShopRecoveryService::class)->execute(
            shopId: (int) $shopA['shop']->id,
            backupSnapshotId: $manifest->snapshotId,
            runKey: 'rec_missing_source',
            actor: $shopA['owner'],
        );

        // Must complete with discrepancies — NEVER matched / completed cleanly!
        $this->assertSame(RecoveryRunStatus::COMPLETED_WITH_DISCREPANCIES, $run->status);
        $this->assertSame(RecoveryVerdict::DISCREPANCIES_DETECTED, $run->verdict);

        // ZERO FABRICATION: Only Sale #2 (OP-M2) recovered; P1 stays AVAILABLE, zero invoice/treasury/journal for OP-M1!
        $this->assertSame(1, Invoice::query()->where('shop_id', $shopA['shop']->id)->count());
        $this->assertFalse(Invoice::query()->where('shop_id', $shopA['shop']->id)->where('operation_number', 'OP-M1')->exists());
        $this->assertTrue(Invoice::query()->where('shop_id', $shopA['shop']->id)->where('operation_number', 'OP-M2')->exists());
        $this->assertSame(1, TreasuryMovement::query()->where('shop_id', $shopA['shop']->id)->count());
        $this->assertSame(2960000, (int) Treasury::query()->findOrFail($shopA['treasury']->id)->balance_piasters);
        $this->assertSame(GoldItemStatus::AVAILABLE, GoldItem::query()->where('shop_id', $shopA['shop']->id)->where('code', 'P1')->firstOrFail()->status);
        $this->assertSame(GoldItemStatus::SOLD, GoldItem::query()->where('shop_id', $shopA['shop']->id)->where('code', 'P2')->firstOrFail()->status);

        // Day 1 closing MUST be held OPEN rather than forging a statement missing Sale #1!
        $this->assertSame(BusinessPeriodStatus::OPEN, BusinessPeriod::query()->where('shop_id', $shopA['shop']->id)->where('period_number', 1)->firstOrFail()->status);
        $this->assertSame(0, DailyClosing::query()->where('shop_id', $shopA['shop']->id)->count());

        // Verify structured discrepancies: orphaned_external_receipt (missing) & closing_statement_mismatch (conflicting).
        $discrepancies = RecoveryDiscrepancy::query()->where('recovery_run_id', $run->id)->get();
        $orphan = $discrepancies->firstWhere('discrepancy_type', RecoveryDiscrepancyType::ORPHANED_EXTERNAL_RECEIPT);
        $closingMismatch = $discrepancies->firstWhere('discrepancy_type', RecoveryDiscrepancyType::CLOSING_STATEMENT_MISMATCH);

        $this->assertNotNull($orphan);
        $this->assertSame(RecoveryDiscrepancyCategory::MISSING, $orphan->category);
        $this->assertSame(RecoveryDiscrepancyStatus::MANUAL_REVIEW_REQUIRED, $orphan->status);
        $this->assertSame('OP-M1', $orphan->operation_number);
        $this->assertSame($rcptKey1, $orphan->receipt_idempotency_key);

        $this->assertNotNull($closingMismatch);
        $this->assertSame(RecoveryDiscrepancyCategory::CONFLICTING, $closingMismatch->category);
        $this->assertSame(RecoveryDiscrepancyStatus::MANUAL_REVIEW_REQUIRED, $closingMismatch->status);
    }

    /**
     * T-REC-10: Fail-closed unverifiable verdicts (missing/corrupted SQLite store, tampered row checksum,
     * external receipt HTTP 503 outage + clean resume after recovery) AND all 4 discrepancy categories
     * (missing, duplicated, conflicting, unverifiable).
     */
    public function test_t_rec_10_all_four_categories_corrupt_store_and_external_503_fail_closed(): void
    {
        $shopA = $this->createRecoveryShopFixture('SHOP_UNV', 'Unverifiable Drill Shop A', hasBranches: true);
        $manifest = app(ShopBackupService::class)->createBackup((int) $shopA['shop']->id, 'snap_unv_pre');

        Sanctum::actingAs($shopA['cashier']);
        $this->withHeaders(['Idempotency-Key' => 'idem-unv-1', 'X-Branch-Id' => (string) $shopA['branch1']->id])
            ->postJson('/api/v1/sales', ['item_codes' => ['P1'], 'payment_method' => 'cash', 'invoice_number' => 'INV-U1', 'operation_number' => 'OP-U1'])
            ->assertCreated();
        $rcptKey1 = ReceiptDelivery::buildIdempotencyKey((int) $shopA['shop']->id, 'INV-U1');

        // Back up healthy SQLite durable store independently BEFORE corrupting it (DR-Q1).
        /** @var DurableStoreMaintenanceService $maintenance */
        $maintenance = app(DurableStoreMaintenanceService::class);
        $durableBackup = $maintenance->backup('pre_corrupt_backup');
        $this->assertTrue($maintenance->verifyBackup(dirname($durableBackup['backup_file']))['valid']);

        app(ShopRestoreService::class)->restore((int) $shopA['shop']->id, $manifest->snapshotId, (string) $shopA['shop']->code);

        // (a) Corrupt the SQLite durable store file -> recovery MUST fail closed with verdict=unverifiable, NEVER completed!
        file_put_contents($this->durableSqlitePath, 'THIS IS CORRUPTED GARBAGE BYTES NOT A SQLITE FILE');
        $corruptRun = app(ShopRecoveryService::class)->execute(
            shopId: (int) $shopA['shop']->id,
            backupSnapshotId: $manifest->snapshotId,
            runKey: 'rec_corrupt_sqlite',
            actor: $shopA['owner'],
        );

        $this->assertSame(RecoveryRunStatus::FAILED, $corruptRun->status);
        $this->assertSame(RecoveryVerdict::UNVERIFIABLE, $corruptRun->verdict);
        $this->assertSame('DURABLE_STORE_UNAVAILABLE_OR_CORRUPTED', $corruptRun->failure_code);
        $this->assertTrue(
            RecoveryDiscrepancy::query()
                ->where('recovery_run_id', $corruptRun->id)
                ->where('category', RecoveryDiscrepancyCategory::UNVERIFIABLE->value)
                ->where('discrepancy_type', RecoveryDiscrepancyType::DURABLE_STORE_CORRUPTED->value)
                ->exists()
        );

        // Restore healthy SQLite store from its independent backup -> resume succeeds!
        @unlink($this->durableSqlitePath.'-wal');
        @unlink($this->durableSqlitePath.'-shm');
        copy($durableBackup['backup_file'], $this->durableSqlitePath);

        // (c) Simulate External Receipt Service 503 outage using a toggleable client wrapper!
        $toggleState = (object) ['outage' => true];
        $realFake = new FakeExternalReceiptClient($this->receiptSqlitePath);
        $this->app->bind(ExternalReceiptClient::class, static function () use ($toggleState, $realFake): ExternalReceiptClient {
            return new class($toggleState, $realFake) implements ExternalReceiptClient
            {
                public function __construct(
                    private readonly object $state,
                    private readonly FakeExternalReceiptClient $inner,
                ) {}

                public function deliver(array $receiptPayload, string $idempotencyKey): ExternalReceiptResponse
                {
                    if ($this->state->outage) {
                        throw ReceiptDeliveryException::externalTransientFailure('External receipt service 503 outage.', 503);
                    }

                    return $this->inner->deliver($receiptPayload, $idempotencyKey);
                }

                public function findByIdempotencyKey(int $shopId, string $idempotencyKey): ?ExternalReceiptRecord
                {
                    if ($this->state->outage) {
                        throw ReceiptDeliveryException::externalTransientFailure('External receipt service 503 outage.', 503);
                    }

                    return $this->inner->findByIdempotencyKey($shopId, $idempotencyKey);
                }

                public function listForShop(int $shopId): array
                {
                    if ($this->state->outage) {
                        throw ReceiptDeliveryException::externalTransientFailure('External receipt service 503 outage.', 503);
                    }

                    return $this->inner->listForShop($shopId);
                }
            };
        });

        // Fresh resolution picks up the outage client -> recovery MUST fail closed as UNVERIFIABLE!
        $outageRun = app(ShopRecoveryService::class)->execute(
            shopId: (int) $shopA['shop']->id,
            backupSnapshotId: $manifest->snapshotId,
            runKey: 'rec_ext_503_outage',
            actor: $shopA['owner'],
        );
        $this->assertSame(RecoveryRunStatus::FAILED, $outageRun->status);
        $this->assertSame(RecoveryVerdict::UNVERIFIABLE, $outageRun->verdict);
        $this->assertSame('EXTERNAL_RECEIPT_SERVICE_UNVERIFIABLE', $outageRun->failure_code);
        $this->assertTrue(
            RecoveryDiscrepancy::query()
                ->where('recovery_run_id', $outageRun->id)
                ->where('category', RecoveryDiscrepancyCategory::UNVERIFIABLE->value)
                ->where('discrepancy_type', RecoveryDiscrepancyType::EXTERNAL_RECEIPT_SERVICE_UNVERIFIABLE->value)
                ->exists()
        );

        // External service recovers -> resume converges cleanly to COMPLETED / MATCHED!
        $toggleState->outage = false;
        $resumedAfterOutage = app(ShopRecoveryService::class)->resume($outageRun, $shopA['owner']);
        $this->assertSame(RecoveryRunStatus::COMPLETED, $resumedAfterOutage->status);
        $this->assertSame(RecoveryVerdict::MATCHED, $resumedAfterOutage->verdict);

        // (d) Verify all 4 categories explicitly in CrossSourceReconciler simultaneously:
        //  1) DUPLICATED: increment external received_count -> 2 AND alter external total_piasters (CONFLICTING)
        //  2) MISSING: insert an orphaned external receipt for OP-GHOST-999
        //  3) UNVERIFIABLE: tamper one durable row total_piasters in SQLite without updating SHA-256!
        $extPdo = new PDO('sqlite:'.$this->receiptSqlitePath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $extPdo->prepare('UPDATE external_receipts SET received_count = 2, payload_json = :bad WHERE shop_id = :s AND idempotency_key = :k')
            ->execute([
                ':bad' => json_encode(['shop_id' => (int) $shopA['shop']->id, 'invoice_number' => 'INV-U1', 'operation_number' => 'OP-U1', 'total_piasters' => 9999999]),
                ':s' => (int) $shopA['shop']->id,
                ':k' => $rcptKey1,
            ]);
        $extPdo->prepare('INSERT INTO external_receipts (shop_id, idempotency_key, external_receipt_ref, invoice_number, payload_json, received_count, first_received_at, last_received_at) VALUES (:s, :k, :ref, :inv, :p, 1, :t, :t)')
            ->execute([
                ':s' => (int) $shopA['shop']->id,
                ':k' => 'rcpt:v1:'.$shopA['shop']->id.':INV-GHOST',
                ':ref' => 'EXT-GHOST-01',
                ':inv' => 'INV-GHOST',
                ':p' => json_encode(['shop_id' => (int) $shopA['shop']->id, 'invoice_number' => 'INV-GHOST', 'operation_number' => 'OP-GHOST']),
                ':t' => now()->toIso8601String(),
            ]);
        $extPdo = null;

        $durPdo = new PDO('sqlite:'.$this->durableSqlitePath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $durPdo->prepare('UPDATE durable_cashier_operations SET total_piasters = total_piasters + 1 WHERE shop_id = :s AND operation_number = :op')
            ->execute([':s' => (int) $shopA['shop']->id, ':op' => 'OP-U1']);
        $durPdo = null;

        $fourCategoryReport = app(CrossSourceReconciler::class)->reconcile(
            shopId: (int) $shopA['shop']->id,
            persistDiscrepancies: false,
            recordAudit: true,
        );

        $this->assertFalse($fourCategoryReport->matched);
        $this->assertSame(RecoveryVerdict::UNVERIFIABLE, $fourCategoryReport->verdict, 'Unverifiable finding must dominate verdict (Invariant #6).');
        $this->assertGreaterThanOrEqual(1, $fourCategoryReport->countsByCategory['missing']);
        $this->assertGreaterThanOrEqual(1, $fourCategoryReport->countsByCategory['duplicated']);
        $this->assertGreaterThanOrEqual(1, $fourCategoryReport->countsByCategory['conflicting']);
        $this->assertGreaterThanOrEqual(1, $fourCategoryReport->countsByCategory['unverifiable']);
    }

    /**
     * T-REC-11 (DR-Q5): Auditable Owner-only manual discrepancy review state machine:
     * manual_review_required -> reviewed_acknowledged -> resolved, immutable review & audit history,
     * ZERO financial/inventory writes, strict tenant + branch + role authorization, and 409 on invalid transitions.
     */
    public function test_t_rec_11_dr_q5_auditable_discrepancy_review_with_zero_financial_mutation_and_branch_scoping(): void
    {
        $shopA = $this->createRecoveryShopFixture('SHOP_REV_A', 'Review Shop A', hasBranches: true);
        $shopB = $this->createRecoveryShopFixture('SHOP_REV_B', 'Review Shop B', hasBranches: false);

        // Create a branch-restricted user with Owner role assigned ONLY to Branch 2 (to test cross-branch review denial!).
        $branch2RestrictedOwner = User::query()->create([
            'shop_id' => $shopA['shop']->id,
            'employee_code' => 'OWN-BR2-ONLY',
            'name' => 'Branch 2 Restricted Reviewer',
            'email' => 'br2.reviewer.'.Str::lower(Str::random(5)).'@example.test',
            'password' => bcrypt('Password123!'),
            'is_platform_admin' => false,
            'is_active' => true,
            'all_branches_access' => false,
        ]);
        $branch2RestrictedOwner->assignRole(RoleName::OWNER->value);
        BranchUser::query()->create([
            'shop_id' => $shopA['shop']->id,
            'branch_id' => $shopA['branch2']->id,
            'user_id' => $branch2RestrictedOwner->id,
            'is_default' => true,
            'is_active' => true,
            'assigned_by' => $shopA['owner']->id,
        ]);

        // Produce a genuine missing-source discrepancy on Branch 1 (orphaned_external_receipt) + shop-wide closing mismatch.
        $manifest = app(ShopBackupService::class)->createBackup((int) $shopA['shop']->id, 'snap_rev_pre');
        Sanctum::actingAs($shopA['cashier']);
        $this->postJson('/api/v1/sales', ['item_codes' => ['P1'], 'payment_method' => 'cash', 'invoice_number' => 'INV-REV-1', 'operation_number' => 'OP-REV-1'], [
            'Idempotency-Key' => 'idem-rev-1',
            'X-Branch-Id' => (string) $shopA['branch1']->id,
        ])->assertCreated();
        app(ReceiptDeliveryWorkerService::class)->processBatch(shopId: (int) $shopA['shop']->id, maxJobs: 5);
        Sanctum::actingAs($shopA['owner']);
        $this->postJson('/api/v1/periods/close', [], ['Idempotency-Key' => 'idem-close-rev-1'])->assertOk();

        $this->deleteDurableOperationForTest((int) $shopA['shop']->id, 'OP-REV-1');
        app(ShopRestoreService::class)->restore((int) $shopA['shop']->id, $manifest->snapshotId, (string) $shopA['shop']->code);
        $run = app(ShopRecoveryService::class)->execute((int) $shopA['shop']->id, $manifest->snapshotId, 'rec_rev_run', $shopA['owner']);

        /** @var RecoveryDiscrepancy $branch1Disc */
        $branch1Disc = RecoveryDiscrepancy::query()
            ->where('recovery_run_id', $run->id)
            ->where('discrepancy_type', RecoveryDiscrepancyType::ORPHANED_EXTERNAL_RECEIPT->value)
            ->firstOrFail();
        $this->assertSame((int) $shopA['branch1']->id, (int) $branch1Disc->branch_id);

        /** @var RecoveryDiscrepancy $shopWideDisc */
        $shopWideDisc = RecoveryDiscrepancy::query()
            ->where('recovery_run_id', $run->id)
            ->where('discrepancy_type', RecoveryDiscrepancyType::CLOSING_STATEMENT_MISMATCH->value)
            ->firstOrFail();
        $this->assertNull($shopWideDisc->branch_id);

        // Snapshot financial & inventory table counts before any review action (must remain 100% unchanged!).
        $financialBefore = [
            'invoices' => Invoice::query()->where('shop_id', $shopA['shop']->id)->count(),
            'journal_entries' => JournalEntry::query()->where('shop_id', $shopA['shop']->id)->count(),
            'treasury_movements' => TreasuryMovement::query()->where('shop_id', $shopA['shop']->id)->count(),
            'inventory_movements' => InventoryMovement::query()->where('shop_id', $shopA['shop']->id)->count(),
            'daily_closings' => DailyClosing::query()->where('shop_id', $shopA['shop']->id)->count(),
            'treasury_balance' => (int) Treasury::query()->findOrFail($shopA['treasury']->id)->balance_piasters,
            'p1_status' => GoldItem::query()->where('shop_id', $shopA['shop']->id)->where('code', 'P1')->firstOrFail()->status->value,
        ];

        // 1. Accountant is DENIED (403) on manual review!
        Sanctum::actingAs($shopA['accountant']);
        $this->postJson("/api/v1/recovery/discrepancies/{$branch1Disc->id}/review", [
            'new_status' => 'reviewed_acknowledged',
            'reason' => 'Accountant should not review discrepancies',
        ])->assertForbidden();

        // 2. Branch-2-restricted user is DENIED (403) on Branch 1 discrepancy AND on shop-wide (branch_id=null) discrepancy!
        Sanctum::actingAs($branch2RestrictedOwner);
        $this->getJson("/api/v1/recovery/discrepancies/{$branch1Disc->id}")->assertForbidden();
        $this->postJson("/api/v1/recovery/discrepancies/{$branch1Disc->id}/review", [
            'new_status' => 'reviewed_acknowledged',
            'reason' => 'Unauthorized branch access',
        ])->assertForbidden();
        $this->getJson("/api/v1/recovery/discrepancies/{$shopWideDisc->id}")->assertForbidden();
        $this->getJson('/api/v1/recovery/discrepancies')->assertOk()->assertJsonCount(0, 'data');

        // 3. Cross-tenant Shop B Owner is DENIED (403) on Shop A discrepancy!
        Sanctum::actingAs($shopB['owner']);
        $this->getJson("/api/v1/recovery/discrepancies/{$branch1Disc->id}")->assertForbidden();
        $this->postJson("/api/v1/recovery/discrepancies/{$branch1Disc->id}/review", [
            'new_status' => 'reviewed_acknowledged',
            'reason' => 'Cross-tenant probe',
        ])->assertForbidden();

        // 4. Shop A Owner transitions: manual_review_required -> reviewed_acknowledged -> resolved.
        Sanctum::actingAs($shopA['owner']);
        $ackRes = $this->postJson("/api/v1/recovery/discrepancies/{$branch1Disc->id}/review", [
            'new_status' => 'reviewed_acknowledged',
            'reason' => 'Verified external receipt offline with cashier shift book',
            'notes' => 'Pending physical gold drawer count before final sign-off',
        ])->assertOk();
        $this->assertSame('reviewed_acknowledged', $ackRes->json('data.status'));
        $this->assertCount(1, $ackRes->json('data.reviews'));

        $resRes = $this->postJson("/api/v1/recovery/discrepancies/{$branch1Disc->id}/review", [
            'new_status' => 'resolved',
            'reason' => 'Reconciled offline with cashier and customer receipt copy',
            'notes' => 'Closed investigation without fabricating system invoice',
        ])->assertOk();
        $this->assertSame('resolved', $resRes->json('data.status'));
        $this->assertCount(2, $resRes->json('data.reviews'));
        $this->assertSame('manual_review_required', $resRes->json('data.reviews.0.previous_status'));
        $this->assertSame('reviewed_acknowledged', $resRes->json('data.reviews.0.new_status'));
        $this->assertSame('reviewed_acknowledged', $resRes->json('data.reviews.1.previous_status'));
        $this->assertSame('resolved', $resRes->json('data.reviews.1.new_status'));
        $this->assertSame((int) $shopA['owner']->id, (int) $resRes->json('data.reviews.1.actor_user_id'));

        // 5. Attempting any further transition from 'resolved' -> 409 INVALID_DISCREPANCY_TRANSITION!
        $this->postJson("/api/v1/recovery/discrepancies/{$branch1Disc->id}/review", [
            'new_status' => 'reviewed_acknowledged',
            'reason' => 'Attempting to reopen resolved discrepancy',
        ])->assertStatus(409)->assertJsonPath('error_code', 'INVALID_DISCREPANCY_TRANSITION');

        // 6. Assert immutable review rows + immutable audit logs + ZERO financial/inventory mutations!
        $this->assertSame(2, RecoveryDiscrepancyReview::query()->where('recovery_discrepancy_id', $branch1Disc->id)->count());
        $this->assertSame(
            2,
            AuditLog::query()
                ->where('shop_id', $shopA['shop']->id)
                ->where('action', 'recovery.discrepancy.reviewed')
                ->where('auditable_id', $branch1Disc->id)
                ->count()
        );

        $financialAfter = [
            'invoices' => Invoice::query()->where('shop_id', $shopA['shop']->id)->count(),
            'journal_entries' => JournalEntry::query()->where('shop_id', $shopA['shop']->id)->count(),
            'treasury_movements' => TreasuryMovement::query()->where('shop_id', $shopA['shop']->id)->count(),
            'inventory_movements' => InventoryMovement::query()->where('shop_id', $shopA['shop']->id)->count(),
            'daily_closings' => DailyClosing::query()->where('shop_id', $shopA['shop']->id)->count(),
            'treasury_balance' => (int) Treasury::query()->findOrFail($shopA['treasury']->id)->balance_piasters,
            'p1_status' => GoldItem::query()->where('shop_id', $shopA['shop']->id)->where('code', 'P1')->firstOrFail()->status->value,
        ];
        $this->assertSame($financialBefore, $financialAfter, 'Discrepancy review MUST NOT create or modify any financial or inventory record.');
    }
}
