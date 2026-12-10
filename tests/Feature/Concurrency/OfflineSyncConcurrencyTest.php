<?php

namespace Tests\Feature\Concurrency;

use App\Enums\GoldItemStatus;
use App\Enums\InventoryMovementType;
use App\Enums\ReceiptDeliveryStatus;
use App\Enums\SyncOperationStatus;
use App\Models\AuditLog;
use App\Models\GoldItem;
use App\Models\IdempotencyKey;
use App\Models\InventoryMovement;
use App\Models\Invoice;
use App\Models\PosDevice;
use App\Models\ReceiptDelivery;
use App\Models\SyncOperation;
use App\Models\Treasury;
use App\Models\TreasuryMovement;
use App\Services\Receipts\FakeExternalReceiptClient;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Str;
use Tests\Support\CreatesSyncFixtures;
use Tests\Support\RunsConcurrentWorkers;
use Tests\Support\TruncatesDatabaseTables;
use Tests\TestCase;

class OfflineSyncConcurrencyTest extends TestCase
{
    use CreatesSyncFixtures;
    use DatabaseTruncation;
    use RunsConcurrentWorkers;
    use TruncatesDatabaseTables;

    private FakeExternalReceiptClient $fakeClient;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        config()->set('sync.retry_base_backoff_seconds', 0);
        config()->set('receipts.retry_base_backoff_seconds', 0);
        $this->fakeClient = $this->initIsolatedFakeReceiptStore();
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupIsolatedFakeReceiptStore();
            $this->truncateAllTables();
        } finally {
            parent::tearDown();
        }
    }

    /**
     * T-SYNC-05 (CONC-SYNC-01):
     * Two independent OS sync worker processes race behind a barrier to drain out-of-order Device A & B queues
     * (plus inline drain vs background worker mutual exclusion on the same device).
     */
    public function test_t_sync_05_two_concurrent_sync_workers_and_inline_worker_mutual_exclusion(): void
    {
        $fx = $this->createBranchedSyncShopFixture('CONC-05');
        $shop = $fx['shop'];
        $branch1 = $fx['branch1'];
        $owner = $fx['owner'];
        $cashier = $fx['cashier'];
        $headers = ['X-Branch-Id' => (string) $branch1->id];

        $this->createDirectAvailableGoldItem($shop, $branch1, 'P1', 1_200_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'P2', 1_800_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'P3', 2_500_000);

        $deviceA = $this->registerPosDeviceViaApi($owner, $branch1->id, 'POS-A', 'Device A');
        $deviceB = $this->registerPosDeviceViaApi($owner, $branch1->id, 'POS-B', 'Device B');

        // Disable inline drain so all out-of-order operations sit queued in InnoDB for the 2 competing OS workers!
        config()->set('sync.inline_drain_enabled', false);

        foreach ([
            ['POS-A', 3, 'P2'],
            ['POS-A', 2, 'P1'],
            ['POS-B', 1, 'P3'],
            ['POS-A', 1, 'P1'],
            ['POS-B', 2, 'P2'],
        ] as [$devCode, $seq, $itemCode]) {
            $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
                'device_code' => $devCode,
                'sequence_number' => $seq,
                'client_created_at' => $this->recentIsoTimestamp(120 + $seq),
                'payload' => ['item_codes' => [$itemCode]],
            ], $headers)->assertStatus(202)->assertJsonPath('data.status', 'waiting');
        }

        // Launch TWO independent OS PHP worker processes simultaneously behind a barrier!
        $barrierDir = storage_path('framework/testing/barrier_sync05_'.Str::uuid());
        mkdir($barrierDir, 0777, true);
        $ready1 = $barrierDir.'/r1';
        $ready2 = $barrierDir.'/r2';
        $go = $barrierDir.'/go';
        $workerScript = base_path('tests/Support/concurrent_sync_worker.php');

        $payload = base64_encode(json_encode([
            'shop_id' => $shop->id,
            'max_jobs' => 50,
            'lease_seconds' => 15,
            'fake_receipt_sqlite_path' => $this->fakeClient->getDatabasePath(),
        ], JSON_THROW_ON_ERROR));

        try {
            $outputs = $this->runBarrierWorkers(
                [
                    [$workerScript, 'sync_drain', $payload, $ready1, $go],
                    [$workerScript, 'sync_drain', $payload, $ready2, $go],
                ],
                [$ready1, $ready2],
                $go
            );
        } finally {
            $this->removeBarrierDir($barrierDir);
        }

        $this->assertTrue($outputs[0]['ok']);
        $this->assertTrue($outputs[1]['ok']);
        $this->assertNotSame($outputs[0]['pid'], $outputs[1]['pid']);

        // Strictly 3 invoices, 3 receipt jobs, 2 rejections, zero duplicates!
        $this->assertSame(3, Invoice::query()->forShop($shop->id)->count());
        $this->assertSame(3, ReceiptDelivery::query()->forShop($shop->id)->count());
        $this->assertSame(3, TreasuryMovement::query()->forShop($shop->id)->count());
        $this->assertSame(3, InventoryMovement::query()->forShop($shop->id)->where('movement_type', InventoryMovementType::SALE)->count());
        $this->assertSame(2, SyncOperation::query()->forShop($shop->id)->where('status', SyncOperationStatus::REJECTED)->count());
        $this->assertSame(3, (int) $deviceA->fresh()->last_processed_sequence);
        $this->assertSame(2, (int) $deviceB->fresh()->last_processed_sequence);
        $this->assertSame(5_500_000, (int) Treasury::query()->forShop($shop->id)->where('branch_id', $branch1->id)->value('balance_piasters'));

        // Part 2: Simultaneous inline drain (sync_ingest_single seq 4) vs background sync_drain on the exact same device!
        $this->createDirectAvailableGoldItem($shop, $branch1, 'P4-MUTEX', 1_400_000);
        $barrierDirMutex = storage_path('framework/testing/barrier_sync05_mutex_'.Str::uuid());
        mkdir($barrierDirMutex, 0777, true);
        $ingestPayload = base64_encode(json_encode([
            'actor_id' => $cashier->id,
            'branch_id' => $branch1->id,
            'allow_inline_drain' => true,
            'fake_receipt_sqlite_path' => $this->fakeClient->getDatabasePath(),
            'operation' => [
                'device_code' => 'POS-A',
                'sequence_number' => 4,
                'client_created_at' => $this->recentIsoTimestamp(60),
                'payload' => ['item_codes' => ['P4-MUTEX']],
            ],
        ], JSON_THROW_ON_ERROR));

        try {
            $mutexOut = $this->runBarrierWorkers(
                [
                    [$workerScript, 'sync_ingest_single', $ingestPayload, $barrierDirMutex.'/r1', $barrierDirMutex.'/go'],
                    [$workerScript, 'sync_drain', $payload, $barrierDirMutex.'/r2', $barrierDirMutex.'/go'],
                ],
                [$barrierDirMutex.'/r1', $barrierDirMutex.'/r2'],
                $barrierDirMutex.'/go'
            );
        } finally {
            $this->removeBarrierDir($barrierDirMutex);
        }

        $this->assertTrue($mutexOut[0]['ok']);
        $this->assertTrue($mutexOut[1]['ok']);
        $this->assertNotSame($mutexOut[0]['pid'], $mutexOut[1]['pid']);

        // Ensure seq 4 commits strictly once even if worker acquired lease right before ingest committed.
        $this->artisan('sync:work', ['--once' => true, '--shop' => $shop->id])->assertExitCode(0);
        $this->assertSame(4, (int) $deviceA->fresh()->last_processed_sequence);
        $this->assertSame(4, Invoice::query()->forShop($shop->id)->count());
        $this->assertSame(4, ReceiptDelivery::query()->forShop($shop->id)->count());
    }

    /**
     * T-SYNC-07 (CONC-SYNC-02):
     * Simultaneous duplicate sequence submission across 2 OS processes -> strictly 1 executes, 1 replays;
     * simultaneous conflicting payload submission -> strictly 1 wins, 1 returns 409 SYNC_SEQUENCE_CONFLICT.
     */
    public function test_t_sync_07_simultaneous_duplicate_and_conflicting_sequence_submissions(): void
    {
        $fx = $this->createBranchedSyncShopFixture('CONC-07');
        $shop = $fx['shop'];
        $branch1 = $fx['branch1'];
        $owner = $fx['owner'];
        $cashier = $fx['cashier'];

        $this->createDirectAvailableGoldItem($shop, $branch1, 'DUP-1', 1_000_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'CNF-1', 1_100_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'CNF-2', 1_200_000);
        $this->registerPosDeviceViaApi($owner, $branch1->id, 'POS-A', 'Device A');

        $workerScript = base_path('tests/Support/concurrent_sync_worker.php');
        $ts1 = $this->recentIsoTimestamp(120);

        // Race 1: Simultaneous identical (POS-A, seq 1, DUP-1) submissions!
        $barrierDir1 = storage_path('framework/testing/barrier_sync07a_'.Str::uuid());
        mkdir($barrierDir1, 0777, true);
        $dupPayload = base64_encode(json_encode([
            'actor_id' => $cashier->id,
            'branch_id' => $branch1->id,
            'allow_inline_drain' => true,
            'fake_receipt_sqlite_path' => $this->fakeClient->getDatabasePath(),
            'operation' => [
                'device_code' => 'POS-A',
                'sequence_number' => 1,
                'client_created_at' => $ts1,
                'payload' => ['item_codes' => ['DUP-1']],
            ],
        ], JSON_THROW_ON_ERROR));

        try {
            $dupOutputs = $this->runBarrierWorkers(
                [
                    [$workerScript, 'sync_ingest_single', $dupPayload, $barrierDir1.'/r1', $barrierDir1.'/go'],
                    [$workerScript, 'sync_ingest_single', $dupPayload, $barrierDir1.'/r2', $barrierDir1.'/go'],
                ],
                [$barrierDir1.'/r1', $barrierDir1.'/r2'],
                $barrierDir1.'/go'
            );
        } finally {
            $this->removeBarrierDir($barrierDir1);
        }

        $this->assertTrue($dupOutputs[0]['ok']);
        $this->assertTrue($dupOutputs[1]['ok']);
        $this->assertNotSame($dupOutputs[0]['pid'], $dupOutputs[1]['pid']);
        $replayedFlags = [$dupOutputs[0]['replayed'], $dupOutputs[1]['replayed']];
        sort($replayedFlags);
        $this->assertSame([false, true], $replayedFlags);
        $this->assertSame(1, Invoice::query()->forShop($shop->id)->count());
        $this->assertSame(1, ReceiptDelivery::query()->forShop($shop->id)->count());

        // Race 2: Simultaneous conflicting payloads for (POS-A, seq 2): CNF-1 vs CNF-2!
        $barrierDir2 = storage_path('framework/testing/barrier_sync07b_'.Str::uuid());
        mkdir($barrierDir2, 0777, true);
        $ts2 = $this->recentIsoTimestamp(110);

        $pA = base64_encode(json_encode([
            'actor_id' => $cashier->id,
            'branch_id' => $branch1->id,
            'allow_inline_drain' => true,
            'fake_receipt_sqlite_path' => $this->fakeClient->getDatabasePath(),
            'operation' => [
                'device_code' => 'POS-A',
                'sequence_number' => 2,
                'client_created_at' => $ts2,
                'payload' => ['item_codes' => ['CNF-1']],
            ],
        ], JSON_THROW_ON_ERROR));

        $pB = base64_encode(json_encode([
            'actor_id' => $cashier->id,
            'branch_id' => $branch1->id,
            'allow_inline_drain' => true,
            'fake_receipt_sqlite_path' => $this->fakeClient->getDatabasePath(),
            'operation' => [
                'device_code' => 'POS-A',
                'sequence_number' => 2,
                'client_created_at' => $ts2,
                'payload' => ['item_codes' => ['CNF-2']],
            ],
        ], JSON_THROW_ON_ERROR));

        try {
            $cnfOutputs = $this->runBarrierWorkers(
                [
                    [$workerScript, 'sync_ingest_single', $pA, $barrierDir2.'/r1', $barrierDir2.'/go'],
                    [$workerScript, 'sync_ingest_single', $pB, $barrierDir2.'/r2', $barrierDir2.'/go'],
                ],
                [$barrierDir2.'/r1', $barrierDir2.'/r2'],
                $barrierDir2.'/go'
            );
        } finally {
            $this->removeBarrierDir($barrierDir2);
        }

        $oks = array_values(array_filter($cnfOutputs, static fn (array $r): bool => $r['ok'] === true));
        $conflicts = array_values(array_filter($cnfOutputs, static fn (array $r): bool => $r['ok'] === false && ($r['error_code'] ?? '') === 'SYNC_SEQUENCE_CONFLICT'));
        $this->assertCount(1, $oks);
        $this->assertCount(1, $conflicts);
        $this->assertSame(409, $conflicts[0]['status']);
        $this->assertSame(2, Invoice::query()->forShop($shop->id)->count());
    }

    /**
     * T-SYNC-09:
     * 1. Device A & Device B racing across 2 OS processes to sell the exact same GoldItem P1 -> strictly 1 succeeds, 1 rejects.
     * 2. Dual concurrent OS receipt delivery workers + zombie receipt worker lease fencing + ACK loss across restart
     *    -> strictly 1 external receipt per invoice in isolated SQLite WAL store, zero stale status regression!
     */
    public function test_t_sync_09_concurrent_devices_on_same_item_and_dual_receipt_workers_with_zombie_fencing(): void
    {
        $fx = $this->createBranchedSyncShopFixture('CONC-09');
        $shop = $fx['shop'];
        $branch1 = $fx['branch1'];
        $owner = $fx['owner'];
        $cashier = $fx['cashier'];

        $this->createDirectAvailableGoldItem($shop, $branch1, 'HOT-ITEM', 3_000_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'EXTRA-1', 1_000_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'EXTRA-2', 1_500_000);

        $deviceA = $this->registerPosDeviceViaApi($owner, $branch1->id, 'POS-A', 'Device A');
        $deviceB = $this->registerPosDeviceViaApi($owner, $branch1->id, 'POS-B', 'Device B');

        $workerScript = base_path('tests/Support/concurrent_sync_worker.php');
        $barrierDir = storage_path('framework/testing/barrier_sync09a_'.Str::uuid());
        mkdir($barrierDir, 0777, true);

        $pA = base64_encode(json_encode([
            'actor_id' => $cashier->id,
            'branch_id' => $branch1->id,
            'allow_inline_drain' => true,
            'fake_receipt_sqlite_path' => $this->fakeClient->getDatabasePath(),
            'operation' => [
                'device_code' => 'POS-A',
                'sequence_number' => 1,
                'client_created_at' => $this->recentIsoTimestamp(120),
                'payload' => ['item_codes' => ['HOT-ITEM']],
            ],
        ], JSON_THROW_ON_ERROR));

        $pB = base64_encode(json_encode([
            'actor_id' => $cashier->id,
            'branch_id' => $branch1->id,
            'allow_inline_drain' => true,
            'fake_receipt_sqlite_path' => $this->fakeClient->getDatabasePath(),
            'operation' => [
                'device_code' => 'POS-B',
                'sequence_number' => 1,
                'client_created_at' => $this->recentIsoTimestamp(115),
                'payload' => ['item_codes' => ['HOT-ITEM']],
            ],
        ], JSON_THROW_ON_ERROR));

        try {
            $race = $this->runBarrierWorkers(
                [
                    [$workerScript, 'sync_ingest_single', $pA, $barrierDir.'/r1', $barrierDir.'/go'],
                    [$workerScript, 'sync_ingest_single', $pB, $barrierDir.'/r2', $barrierDir.'/go'],
                ],
                [$barrierDir.'/r1', $barrierDir.'/r2'],
                $barrierDir.'/go'
            );
        } finally {
            $this->removeBarrierDir($barrierDir);
        }

        $statuses = [$race[0]['status'], $race[1]['status']];
        sort($statuses);
        $this->assertSame(['rejected', 'succeeded'], $statuses);
        $this->assertSame(1, Invoice::query()->forShop($shop->id)->count());
        $this->assertSame(1, (int) $deviceA->fresh()->last_processed_sequence);
        $this->assertSame(1, (int) $deviceB->fresh()->last_processed_sequence);

        // Create 2 more invoices (total 3 pending receipts) and arm drop_ack_after_persist on delivery #1!
        $headers = ['X-Branch-Id' => (string) $branch1->id];
        $this->actingAs($cashier)->postJson('/api/v1/sales', ['item_codes' => ['EXTRA-1']], array_merge($headers, ['Idempotency-Key' => 'c09-e1']))->assertStatus(201);
        $this->actingAs($cashier)->postJson('/api/v1/sales', ['item_codes' => ['EXTRA-2']], array_merge($headers, ['Idempotency-Key' => 'c09-e2']))->assertStatus(201);

        $deliveries = ReceiptDelivery::query()->forShop($shop->id)->orderBy('id')->get();
        $this->assertCount(3, $deliveries);
        $this->fakeClient->armFault(FakeExternalReceiptClient::FAULT_DROP_ACK_AFTER_PERSIST, $deliveries[0]->idempotency_key, 1);

        // Launch 2 concurrent OS receipt worker processes!
        $barrierDir2 = storage_path('framework/testing/barrier_sync09b_'.Str::uuid());
        mkdir($barrierDir2, 0777, true);
        $rcptPayload = base64_encode(json_encode([
            'shop_id' => $shop->id,
            'max_jobs' => 20,
            'lease_seconds' => 15,
            'fake_receipt_sqlite_path' => $this->fakeClient->getDatabasePath(),
        ], JSON_THROW_ON_ERROR));

        try {
            $rcptRuns = $this->runBarrierWorkers(
                [
                    [$workerScript, 'receipt_work', $rcptPayload, $barrierDir2.'/r1', $barrierDir2.'/go'],
                    [$workerScript, 'receipt_work', $rcptPayload, $barrierDir2.'/r2', $barrierDir2.'/go'],
                ],
                [$barrierDir2.'/r1', $barrierDir2.'/r2'],
                $barrierDir2.'/go'
            );
        } finally {
            $this->removeBarrierDir($barrierDir2);
        }

        $this->assertTrue($rcptRuns[0]['ok']);
        $this->assertTrue($rcptRuns[1]['ok']);
        $this->assertNotSame($rcptRuns[0]['pid'], $rcptRuns[1]['pid']);

        // Run one fresh post-restart OS worker pass in case delivery #1's lost-ACK retry landed after both batches exited.
        $barrierDir3 = storage_path('framework/testing/barrier_sync09c_'.Str::uuid());
        mkdir($barrierDir3, 0777, true);
        try {
            $this->runBarrierWorkers(
                [[$workerScript, 'receipt_work', $rcptPayload, $barrierDir3.'/r1', $barrierDir3.'/go']],
                [$barrierDir3.'/r1'],
                $barrierDir3.'/go'
            );
        } finally {
            $this->removeBarrierDir($barrierDir3);
        }

        // All 3 receipts DELIVERED, and external SQLite WAL store holds strictly 3 receipts (1 per invoice)!
        $this->assertSame(3, ReceiptDelivery::query()->forShop($shop->id)->where('status', ReceiptDeliveryStatus::DELIVERED)->count());
        $this->assertSame(3, $this->fakeClient->countReceiptsForShop($shop->id));

        // Part 3: Zombie Receipt Worker Lease-Token Fencing Race!
        $this->createDirectAvailableGoldItem($shop, $branch1, 'ZOMBIE-RCPT', 1_750_000);
        $zSale = $this->actingAs($cashier)->postJson('/api/v1/sales', ['item_codes' => ['ZOMBIE-RCPT']], array_merge($headers, ['Idempotency-Key' => 'c09-zombie-rcpt']));
        $zSale->assertStatus(201);
        $zDelivery = ReceiptDelivery::query()->forShop($shop->id)->where('invoice_id', (int) $zSale->json('data.id'))->firstOrFail();

        $zDir = storage_path('framework/testing/barrier_sync09_zrcpt_'.Str::uuid());
        mkdir($zDir, 0777, true);
        $zClaimed = $zDir.'/claimed';
        $zResume = $zDir.'/resume';
        $zReady = $zDir.'/ready';
        $zGo = $zDir.'/go';

        $zPayload = base64_encode(json_encode([
            'shop_id' => $shop->id,
            'lease_seconds' => 1,
            'claimed_signal_file' => $zClaimed,
            'resume_file' => $zResume,
            'fake_receipt_sqlite_path' => $this->fakeClient->getDatabasePath(),
        ], JSON_THROW_ON_ERROR));

        $zCmd = implode(' ', array_map('escapeshellarg', [PHP_BINARY, $workerScript, 'receipt_zombie_worker', $zPayload, $zReady, $zGo]));
        $zProc = proc_open($zCmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $zPipes, base_path());
        $this->assertIsResource($zProc);
        fclose($zPipes[0]);

        try {
            $dl = microtime(true) + 15.0;
            while (! file_exists($zReady)) {
                $this->assertLessThan($dl, microtime(true));
                usleep(5000);
            }
            file_put_contents($zGo, 'GO');

            $dl2 = microtime(true) + 15.0;
            while (! file_exists($zClaimed)) {
                $this->assertLessThan($dl2, microtime(true));
                usleep(5000);
            }

            // Expire Zombie Worker #1's lease directly in DB (bypassing stale Eloquent dirty-check) so Worker #2 reclaims cleanly!
            ReceiptDelivery::query()->whereKey($zDelivery->id)->update(['leased_until' => now()->subSeconds(10)]);

            $zDir2 = storage_path('framework/testing/barrier_sync09_zrcpt2_'.Str::uuid());
            mkdir($zDir2, 0777, true);
            try {
                $w2Rcpt = $this->runBarrierWorkers(
                    [[$workerScript, 'receipt_work', $rcptPayload, $zDir2.'/r1', $zDir2.'/go']],
                    [$zDir2.'/r1'],
                    $zDir2.'/go'
                );
            } finally {
                $this->removeBarrierDir($zDir2);
            }
            $this->assertSame(1, $w2Rcpt[0]['stats']['delivered']);

            // Arm a transient fault for Zombie Worker #1's late external attempt so we prove it CANNOT regress DELIVERED -> PENDING!
            $this->fakeClient->armFault(FakeExternalReceiptClient::FAULT_HTTP_503, $zDelivery->idempotency_key, 1);
            file_put_contents($zResume, 'RESUME');

            $zOut = stream_get_contents($zPipes[1]);
            $zErr = stream_get_contents($zPipes[2]);
            fclose($zPipes[1]);
            fclose($zPipes[2]);
            $this->assertSame(0, proc_close($zProc), "Zombie receipt worker failed: {$zOut} | {$zErr}");

            $zDecoded = json_decode((string) $zOut, true);
            $this->assertTrue($zDecoded['ok']);
            $this->assertSame('fenced_out', $zDecoded['result']['outcome']);
        } finally {
            $this->removeBarrierDir($zDir);
        }

        // Delivery remains DELIVERED (zero regression!) and external SQLite WAL store holds strictly 4 receipts (1 per invoice)!
        $this->assertSame(ReceiptDeliveryStatus::DELIVERED, $zDelivery->fresh()->status);
        $this->assertSame(4, $this->fakeClient->countReceiptsForShop($shop->id));
    }

    /**
     * T-SYNC-16: Real multi-process OS crash recovery & zombie-worker fencing proofs (Section 7.3):
     * 1. Pre-commit crash (Worker #1 dies right after Claim TX #1 commits status='processing', before TX #2 runs)
     *    -> lease expires -> Worker #2 reclaims (`sync.operation.lease_recovered`) & commits strictly 1 invoice!
     * 2. Post-commit stale lease (seq 1 already committed TX #2 succeeded + result_invoice_id + cursor=1 with stale device lock)
     *    -> lease expires -> Worker #2 advances directly to seq 2 without resetting or re-executing seq 1!
     * 3. Zombie worker fencing race (Worker #1 stalls past lease_seconds=1, Worker #2 reclaims & commits seq 3,
     *    Zombie Worker #1 wakes up -> fenced out with ZERO duplicate postings and ZERO status regression)!
     */
    public function test_t_sync_16_processing_crash_recovery_post_commit_stale_lease_and_zombie_worker_fencing(): void
    {
        $fx = $this->createBranchedSyncShopFixture('CONC-16');
        $shop = $fx['shop'];
        $branch1 = $fx['branch1'];
        $owner = $fx['owner'];
        $cashier = $fx['cashier'];
        $headers = ['X-Branch-Id' => (string) $branch1->id];

        $this->createDirectAvailableGoldItem($shop, $branch1, 'CR-1', 1_000_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'CR-2', 1_100_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'CR-3', 1_200_000);

        $deviceA = $this->registerPosDeviceViaApi($owner, $branch1->id, 'POS-CRASH', 'Crash Recovery Device');
        config()->set('sync.inline_drain_enabled', false);

        foreach ([
            [1, 'CR-1'],
            [2, 'CR-2'],
            [3, 'CR-3'],
        ] as [$seq, $code]) {
            $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
                'device_code' => 'POS-CRASH',
                'sequence_number' => $seq,
                'client_created_at' => $this->recentIsoTimestamp(150 - $seq),
                'payload' => ['item_codes' => [$code]],
            ], $headers)->assertStatus(202)->assertJsonPath('data.status', 'waiting');
        }

        $workerScript = base_path('tests/Support/concurrent_sync_worker.php');

        // --- PART 1: Pre-commit crash right after Claim TX #1 marks seq 1 'processing' ---
        $dir1 = storage_path('framework/testing/barrier_sync16_p1_'.Str::uuid());
        mkdir($dir1, 0777, true);
        $crashPayload = base64_encode(json_encode([
            'shop_id' => $shop->id,
            'device_id' => $deviceA->id,
            'direct_device_drain' => true,
            'max_jobs' => 1,
            'lease_seconds' => 1,
            'claimed_signal_file' => $dir1.'/claimed',
            'fake_receipt_sqlite_path' => $this->fakeClient->getDatabasePath(),
        ], JSON_THROW_ON_ERROR));

        try {
            $crashRes = $this->runBarrierWorkers(
                [[$workerScript, 'sync_crash_after_claim', $crashPayload, $dir1.'/r1', $dir1.'/go']],
                [$dir1.'/r1'],
                $dir1.'/go'
            );
        } finally {
            $this->removeBarrierDir($dir1);
        }

        $this->assertTrue($crashRes[0]['crashed_after_claim']);

        // Confirm DB state left by hard crash: seq 1 is 'processing', result_invoice_id IS NULL, 0 invoices, stale device lease!
        $op1 = SyncOperation::query()->forShop($shop->id)->where('device_id', $deviceA->id)->where('sequence_number', 1)->firstOrFail();
        $this->assertSame(SyncOperationStatus::PROCESSING, $op1->status);
        $this->assertNull($op1->result_invoice_id);
        $this->assertNotNull($op1->processing_lease_token);
        $this->assertSame(0, Invoice::query()->forShop($shop->id)->count());

        // Expire the crashed lease directly in DB and run fresh Worker #2 (max_jobs = 1 so it recovers strictly seq 1 first).
        PosDevice::query()->whereKey($deviceA->id)->update(['processing_lock_until' => now()->subSeconds(10)]);

        $dir1b = storage_path('framework/testing/barrier_sync16_p1b_'.Str::uuid());
        mkdir($dir1b, 0777, true);
        $recoverPayload1 = base64_encode(json_encode([
            'shop_id' => $shop->id,
            'device_id' => $deviceA->id,
            'max_jobs' => 1,
            'lease_seconds' => 15,
            'fake_receipt_sqlite_path' => $this->fakeClient->getDatabasePath(),
        ], JSON_THROW_ON_ERROR));

        try {
            $rec1 = $this->runBarrierWorkers(
                [[$workerScript, 'sync_drain', $recoverPayload1, $dir1b.'/r1', $dir1b.'/go']],
                [$dir1b.'/r1'],
                $dir1b.'/go'
            );
        } finally {
            $this->removeBarrierDir($dir1b);
        }

        $this->assertTrue($rec1[0]['ok']);
        $this->assertSame(1, $rec1[0]['result']['succeeded']);
        $op1->refresh();
        $this->assertSame(SyncOperationStatus::SUCCEEDED, $op1->status);
        $this->assertNotNull($op1->result_invoice_id);
        $this->assertSame(1, (int) $deviceA->fresh()->last_processed_sequence);
        $this->assertSame(1, Invoice::query()->forShop($shop->id)->count());
        $this->assertSame(1, AuditLog::query()->where('shop_id', $shop->id)->where('action', 'sync.operation.lease_recovered')->count());

        // --- PART 2: Post-commit crash leaving stale processing_lock_owner AFTER seq 1 already committed! ---
        $originalInv1Id = (int) $op1->result_invoice_id;
        PosDevice::query()->whereKey($deviceA->id)->update([
            'processing_lock_owner' => 'stale-post-commit-worker',
            'processing_lock_until' => now()->subSeconds(10),
        ]);

        // Run fresh Worker #2 (max_jobs = 1) -> MUST advance directly to seq 2 and NEVER reset or re-execute seq 1!
        $dir2 = storage_path('framework/testing/barrier_sync16_p2_'.Str::uuid());
        mkdir($dir2, 0777, true);
        try {
            $rec2 = $this->runBarrierWorkers(
                [[$workerScript, 'sync_drain', $recoverPayload1, $dir2.'/r1', $dir2.'/go']],
                [$dir2.'/r1'],
                $dir2.'/go'
            );
        } finally {
            $this->removeBarrierDir($dir2);
        }

        $this->assertTrue($rec2[0]['ok']);
        $this->assertSame($originalInv1Id, (int) $op1->fresh()->result_invoice_id);
        $this->assertSame(2, (int) $deviceA->fresh()->last_processed_sequence);
        $this->assertSame(2, Invoice::query()->forShop($shop->id)->count());

        // --- PART 3: Zombie Worker Fencing Race on seq 3! ---
        $dir3 = storage_path('framework/testing/barrier_sync16_p3_'.Str::uuid());
        mkdir($dir3, 0777, true);
        $claimedSignal = $dir3.'/zombie_claimed';
        $resumeFile = $dir3.'/zombie_resume';
        $readyZombie = $dir3.'/r_zombie';
        $goZombie = $dir3.'/go_zombie';

        $zombiePayload = base64_encode(json_encode([
            'shop_id' => $shop->id,
            'device_id' => $deviceA->id,
            'direct_device_drain' => true,
            'max_jobs' => 1,
            'lease_seconds' => 1,
            'claimed_signal_file' => $claimedSignal,
            'resume_file' => $resumeFile,
            'fake_receipt_sqlite_path' => $this->fakeClient->getDatabasePath(),
        ], JSON_THROW_ON_ERROR));

        // Spawn Zombie Worker #1 manually so we can coordinate Worker #2 during its stall!
        $cmd = implode(' ', array_map('escapeshellarg', [PHP_BINARY, $workerScript, 'sync_zombie_worker', $zombiePayload, $readyZombie, $goZombie]));
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
        $this->assertIsResource($proc);
        fclose($pipes[0]);

        try {
            $dl = microtime(true) + 15.0;
            while (! file_exists($readyZombie)) {
                $this->assertLessThan($dl, microtime(true), 'Timed out waiting for zombie worker ready.');
                usleep(5000);
            }
            file_put_contents($goZombie, 'GO');

            // Wait until Zombie Worker #1 commits Claim TX #1 (status='processing', token-1) and stalls before TX #2!
            $dl2 = microtime(true) + 15.0;
            while (! file_exists($claimedSignal)) {
                $this->assertLessThan($dl2, microtime(true), 'Timed out waiting for zombie worker claim signal.');
                usleep(5000);
            }

            // Force lease expiration directly in DB (never via stale Eloquent model) so Worker #2 reclaims seq 3!
            PosDevice::query()->whereKey($deviceA->id)->update(['processing_lock_until' => now()->subSeconds(10)]);

            $dir3b = storage_path('framework/testing/barrier_sync16_p3b_'.Str::uuid());
            mkdir($dir3b, 0777, true);
            try {
                $w2Out = $this->runBarrierWorkers(
                    [[$workerScript, 'sync_drain', $recoverPayload1, $dir3b.'/r1', $dir3b.'/go']],
                    [$dir3b.'/r1'],
                    $dir3b.'/go'
                );
            } finally {
                $this->removeBarrierDir($dir3b);
            }

            $this->assertTrue($w2Out[0]['ok']);
            $this->assertSame(1, $w2Out[0]['result']['succeeded']);

            // Now wake up Zombie Worker #1 so it attempts to run Execution TX #2 with stale token-1!
            file_put_contents($resumeFile, 'RESUME');

            $zStdout = stream_get_contents($pipes[1]);
            $zStderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $zExit = proc_close($proc);
            $this->assertSame(0, $zExit, "Zombie worker failed: {$zStdout} | {$zStderr}");

            $zDecoded = json_decode((string) $zStdout, true);
            $this->assertIsArray($zDecoded);
            $this->assertTrue($zDecoded['ok']);
            $this->assertNotSame($zDecoded['pid'], $w2Out[0]['pid']);
            // Zombie worker MUST have drained 0 sequences (fenced out cleanly!)
            $this->assertSame([], $zDecoded['result']['drained_sequences']);
        } finally {
            $this->removeBarrierDir($dir3);
        }

        // Verify exact final state: strictly 3 invoices, 3 receipt jobs, 3 treasury movements, cursor = 3, seq 3 still SUCCEEDED!
        $op3 = SyncOperation::query()->forShop($shop->id)->where('device_id', $deviceA->id)->where('sequence_number', 3)->firstOrFail();
        $this->assertSame(SyncOperationStatus::SUCCEEDED, $op3->status);
        $this->assertSame(3, (int) $deviceA->fresh()->last_processed_sequence);
        $this->assertSame(3, Invoice::query()->forShop($shop->id)->count());
        $this->assertSame(3, ReceiptDelivery::query()->forShop($shop->id)->count());
        $this->assertSame(3, TreasuryMovement::query()->forShop($shop->id)->count());
        $this->assertSame(3_300_000, (int) Treasury::query()->forShop($shop->id)->where('branch_id', $branch1->id)->value('balance_piasters'));
    }

    /**
     * F-P4-02 Multi-Process InnoDB Concurrency Proof:
     * 1. Simultaneous conflicting POST /v1/sync/batches requests sharing the same Idempotency-Key ->
     *    strictly 1 wins (200 OK), 1 fails (409 IDEMPOTENCY_CONFLICT), ZERO ghost sync_operations/invoices from loser!
     * 2. Active in-flight reservation ('processing') -> conflicting payload gets 409 IDEMPOTENCY_CONFLICT,
     *    identical payload gets deterministic 409 IDEMPOTENCY_IN_PROGRESS; once completed, replay returns 200 replayed=true!
     * 3. Hard crash after batch reservation commits -> conflicting payload still blocked (409),
     *    after lease expiry retry recovers cleanly with strictly 1 invoice and 0 duplicates!
     */
    public function test_f_p4_02_concurrent_batch_idempotency_key_conflict_in_progress_and_crash_recovery(): void
    {
        $fx = $this->createBranchedSyncShopFixture('CONC-P402');
        $shop = $fx['shop'];
        $branch1 = $fx['branch1'];
        $owner = $fx['owner'];
        $cashier = $fx['cashier'];

        $item1 = $this->createDirectAvailableGoldItem($shop, $branch1, 'B-RACE-1', 1_000_000);
        $item2 = $this->createDirectAvailableGoldItem($shop, $branch1, 'B-RACE-2', 1_200_000);
        $item3 = $this->createDirectAvailableGoldItem($shop, $branch1, 'B-RACE-3', 1_400_000);
        $item4 = $this->createDirectAvailableGoldItem($shop, $branch1, 'B-RACE-4', 1_600_000);

        $device = $this->registerPosDeviceViaApi($owner, $branch1->id, 'POS-BATCH-RACE', 'Batch Race Device');
        $workerScript = base_path('tests/Support/concurrent_sync_worker.php');

        // --- PART 1: Two OS processes simultaneously race with SAME Idempotency-Key & DIFFERENT batch payloads! ---
        $dir1 = storage_path('framework/testing/barrier_fp402_conflict_'.Str::uuid());
        mkdir($dir1, 0777, true);
        $ts1 = $this->recentIsoTimestamp(180);
        $ts2 = $this->recentIsoTimestamp(170);

        $batchPayloadA = base64_encode(json_encode([
            'actor_id' => $cashier->id,
            'branch_id' => $branch1->id,
            'allow_inline_drain' => true,
            'batch_idempotency_key' => 'fp402-conflict-key',
            'fake_receipt_sqlite_path' => $this->fakeClient->getDatabasePath(),
            'batch' => [
                'device_code' => 'POS-BATCH-RACE',
                'operations' => [
                    ['sequence_number' => 1, 'client_created_at' => $ts1, 'payload' => ['item_codes' => ['B-RACE-1']]],
                ],
            ],
        ], JSON_THROW_ON_ERROR));

        $batchPayloadB = base64_encode(json_encode([
            'actor_id' => $cashier->id,
            'branch_id' => $branch1->id,
            'allow_inline_drain' => true,
            'batch_idempotency_key' => 'fp402-conflict-key',
            'fake_receipt_sqlite_path' => $this->fakeClient->getDatabasePath(),
            'batch' => [
                'device_code' => 'POS-BATCH-RACE',
                'operations' => [
                    ['sequence_number' => 2, 'client_created_at' => $ts2, 'payload' => ['item_codes' => ['B-RACE-2']]],
                ],
            ],
        ], JSON_THROW_ON_ERROR));

        try {
            $conflictOut = $this->runBarrierWorkers(
                [
                    [$workerScript, 'sync_ingest_batch', $batchPayloadA, $dir1.'/r1', $dir1.'/go'],
                    [$workerScript, 'sync_ingest_batch', $batchPayloadB, $dir1.'/r2', $dir1.'/go'],
                ],
                [$dir1.'/r1', $dir1.'/r2'],
                $dir1.'/go'
            );
        } finally {
            $this->removeBarrierDir($dir1);
        }

        $this->assertNotSame($conflictOut[0]['pid'], $conflictOut[1]['pid']);
        $winners = array_values(array_filter($conflictOut, static fn (array $r): bool => $r['ok'] === true));
        $losers = array_values(array_filter($conflictOut, static fn (array $r): bool => $r['ok'] === false && ($r['error_code'] ?? '') === 'IDEMPOTENCY_CONFLICT'));
        $this->assertCount(1, $winners);
        $this->assertCount(1, $losers);
        $this->assertSame(409, $losers[0]['status']);

        // CRITICAL INVARIANT: Strictly ONE sync_operation exists (ZERO ghost ops from the 409 rejected batch)!
        $this->assertSame(1, SyncOperation::query()->forShop($shop->id)->where('device_id', $device->id)->count());

        // Drain if seq 2 won first (which would wait on missing seq 1) vs seq 1 won first (which succeeded).
        $winningSeq = (int) $winners[0]['results'][0]['sequence_number'];
        if ($winningSeq === 1) {
            $this->assertSame(1, Invoice::query()->forShop($shop->id)->count());
            $this->assertSame(GoldItemStatus::SOLD, $item1->fresh()->status);
            $this->assertSame(GoldItemStatus::AVAILABLE, $item2->fresh()->status);
            $nextFreeSeq = 2;
            $nextItemCode = 'B-RACE-2';
            $crashItemCode = 'B-RACE-3';
        } else {
            // Seq 2 won reservation -> seq 1 was NEVER persisted (item1 still AVAILABLE, 0 invoices yet until seq 1 arrives).
            $this->assertSame(0, Invoice::query()->forShop($shop->id)->count());
            $this->assertSame(GoldItemStatus::AVAILABLE, $item1->fresh()->status);
            $this->assertSame(GoldItemStatus::AVAILABLE, $item2->fresh()->status);
            // Submit seq 1 cleanly now so cursor advances through 2 before Parts 2 & 3.
            $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
                'device_code' => 'POS-BATCH-RACE',
                'sequence_number' => 1,
                'client_created_at' => $ts1,
                'payload' => ['item_codes' => ['B-RACE-1']],
            ], ['X-Branch-Id' => (string) $branch1->id])->assertStatus(200);
            $nextFreeSeq = 3;
            $nextItemCode = 'B-RACE-3';
            $crashItemCode = 'B-RACE-4';
        }

        $invoicesBeforePart2 = Invoice::query()->forShop($shop->id)->count();

        // --- PART 2: Active in-flight reservation ('processing') blocks BOTH conflicting (409 IDEMPOTENCY_CONFLICT)
        //             AND concurrent identical replay (409 IDEMPOTENCY_IN_PROGRESS), then completes & replays cleanly! ---
        $dir2 = storage_path('framework/testing/barrier_fp402_inflight_'.Str::uuid());
        mkdir($dir2, 0777, true);
        $reservedSig = $dir2.'/reserved';
        $resumeFile = $dir2.'/resume';
        $rReady = $dir2.'/ready';
        $rGo = $dir2.'/go';
        $tsInFlight = $this->recentIsoTimestamp(120);

        $holdPayload = base64_encode(json_encode([
            'actor_id' => $cashier->id,
            'branch_id' => $branch1->id,
            'allow_inline_drain' => true,
            'batch_idempotency_key' => 'fp402-inflight-key',
            'reserved_signal_file' => $reservedSig,
            'resume_file' => $resumeFile,
            'fake_receipt_sqlite_path' => $this->fakeClient->getDatabasePath(),
            'batch' => [
                'device_code' => 'POS-BATCH-RACE',
                'operations' => [
                    ['sequence_number' => $nextFreeSeq, 'client_created_at' => $tsInFlight, 'payload' => ['item_codes' => [$nextItemCode]]],
                ],
            ],
        ], JSON_THROW_ON_ERROR));

        $holdCmd = implode(' ', array_map('escapeshellarg', [PHP_BINARY, $workerScript, 'sync_ingest_batch_hold_after_reserve', $holdPayload, $rReady, $rGo]));
        $holdProc = proc_open($holdCmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $holdPipes, base_path());
        $this->assertIsResource($holdProc);
        fclose($holdPipes[0]);

        try {
            $dl = microtime(true) + 15.0;
            while (! file_exists($rReady)) {
                $this->assertLessThan($dl, microtime(true));
                usleep(5000);
            }
            file_put_contents($rGo, 'GO');

            $dl2 = microtime(true) + 15.0;
            while (! file_exists($reservedSig)) {
                $this->assertLessThan($dl2, microtime(true));
                usleep(5000);
            }

            // While Process 1 holds the 'processing' reservation:
            // (a) Conflicting payload with same key -> 409 IDEMPOTENCY_CONFLICT (zero ops written!).
            $this->actingAs($cashier)->postJson('/api/v1/sync/batches', [
                'device_code' => 'POS-BATCH-RACE',
                'operations' => [
                    ['sequence_number' => $nextFreeSeq + 5, 'client_created_at' => $tsInFlight, 'payload' => ['item_codes' => [$crashItemCode]]],
                ],
            ], ['X-Branch-Id' => (string) $branch1->id, 'Idempotency-Key' => 'fp402-inflight-key'])
                ->assertStatus(409)
                ->assertJsonPath('error_code', 'IDEMPOTENCY_CONFLICT');

            // (b) Identical payload with same key -> deterministic 409 IDEMPOTENCY_IN_PROGRESS!
            $this->actingAs($cashier)->postJson('/api/v1/sync/batches', [
                'device_code' => 'POS-BATCH-RACE',
                'operations' => [
                    ['sequence_number' => $nextFreeSeq, 'client_created_at' => $tsInFlight, 'payload' => ['item_codes' => [$nextItemCode]]],
                ],
            ], ['X-Branch-Id' => (string) $branch1->id, 'Idempotency-Key' => 'fp402-inflight-key'])
                ->assertStatus(409)
                ->assertJsonPath('error_code', 'IDEMPOTENCY_IN_PROGRESS');

            // Resume Process 1 -> persists op, transitions reservation to 'completed', drains!
            file_put_contents($resumeFile, 'RESUME');
            $hOut = stream_get_contents($holdPipes[1]);
            $hErr = stream_get_contents($holdPipes[2]);
            fclose($holdPipes[1]);
            fclose($holdPipes[2]);
            $this->assertSame(0, proc_close($holdProc), "Hold batch worker failed: {$hOut} | {$hErr}");
            $hDecoded = json_decode((string) $hOut, true);
            $this->assertTrue($hDecoded['ok']);
            $this->assertFalse($hDecoded['batch_replayed']);
            $this->assertSame(1, $hDecoded['summary']['succeeded']);
        } finally {
            $this->removeBarrierDir($dir2);
        }

        // Now replaying the completed batch returns 200 OK + X-Idempotency-Replayed: true with zero new invoices!
        $this->actingAs($cashier)->postJson('/api/v1/sync/batches', [
            'device_code' => 'POS-BATCH-RACE',
            'operations' => [
                ['sequence_number' => $nextFreeSeq, 'client_created_at' => $tsInFlight, 'payload' => ['item_codes' => [$nextItemCode]]],
            ],
        ], ['X-Branch-Id' => (string) $branch1->id, 'Idempotency-Key' => 'fp402-inflight-key'])
            ->assertStatus(200)
            ->assertHeader('X-Idempotency-Replayed', 'true')
            ->assertJsonPath('data.summary.succeeded', 1);

        $this->assertSame($invoicesBeforePart2 + 1, Invoice::query()->forShop($shop->id)->count());

        // --- PART 3: Hard OS crash right after Reservation TX commits ('processing', 0 ops persisted) ->
        //             conflicting payload still 409, expired reservation recovers cleanly on retry! ---
        $crashSeq = $nextFreeSeq + 1;
        $tsCrash = $this->recentIsoTimestamp(90);
        $dir3 = storage_path('framework/testing/barrier_fp402_crash_'.Str::uuid());
        mkdir($dir3, 0777, true);
        $crashPayload = base64_encode(json_encode([
            'actor_id' => $cashier->id,
            'branch_id' => $branch1->id,
            'allow_inline_drain' => true,
            'batch_idempotency_key' => 'fp402-crash-key',
            'reserved_signal_file' => $dir3.'/reserved',
            'fake_receipt_sqlite_path' => $this->fakeClient->getDatabasePath(),
            'batch' => [
                'device_code' => 'POS-BATCH-RACE',
                'operations' => [
                    ['sequence_number' => $crashSeq, 'client_created_at' => $tsCrash, 'payload' => ['item_codes' => [$crashItemCode]]],
                ],
            ],
        ], JSON_THROW_ON_ERROR));

        try {
            $crashOut = $this->runBarrierWorkers(
                [[$workerScript, 'sync_ingest_batch_crash_after_reserve', $crashPayload, $dir3.'/r1', $dir3.'/go']],
                [$dir3.'/r1'],
                $dir3.'/go'
            );
        } finally {
            $this->removeBarrierDir($dir3);
        }

        $this->assertTrue($crashOut[0]['crashed_after_reserve']);

        // Confirm reservation is stuck in 'processing' with 0 persisted ops for $crashSeq!
        $stuckKey = IdempotencyKey::query()->where('shop_id', $shop->id)->where('idempotency_key', 'fp402-crash-key')->firstOrFail();
        $this->assertSame('processing', $stuckKey->status);
        $this->assertSame(0, SyncOperation::query()->forShop($shop->id)->where('device_id', $device->id)->where('sequence_number', $crashSeq)->count());

        // Expire the crashed reservation's lease_until in DB!
        $meta = $stuckKey->decodedResponseBody();
        $meta['lease_until'] = now()->subSeconds(10)->toIso8601String();
        $stuckKey->update(['response_body' => json_encode($meta, JSON_THROW_ON_ERROR)]);

        // Even after lease expiry, a CONFLICTING payload STILL gets 409 IDEMPOTENCY_CONFLICT!
        $this->actingAs($cashier)->postJson('/api/v1/sync/batches', [
            'device_code' => 'POS-BATCH-RACE',
            'operations' => [
                ['sequence_number' => $crashSeq + 1, 'client_created_at' => $tsCrash, 'payload' => ['item_codes' => [$crashItemCode]]],
            ],
        ], ['X-Branch-Id' => (string) $branch1->id, 'Idempotency-Key' => 'fp402-crash-key'])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'IDEMPOTENCY_CONFLICT');

        // Retrying with the SAME key & SAME payload reclaims the expired reservation, commits strictly 1 invoice, and marks completed!
        $recovered = $this->actingAs($cashier)->postJson('/api/v1/sync/batches', [
            'device_code' => 'POS-BATCH-RACE',
            'operations' => [
                ['sequence_number' => $crashSeq, 'client_created_at' => $tsCrash, 'payload' => ['item_codes' => [$crashItemCode]]],
            ],
        ], ['X-Branch-Id' => (string) $branch1->id, 'Idempotency-Key' => 'fp402-crash-key']);
        $recovered->assertStatus(200)
            ->assertHeader('X-Idempotency-Replayed', 'false')
            ->assertJsonPath('data.summary.succeeded', 1);

        $this->assertSame('completed', $stuckKey->fresh()->status);
        $this->assertSame($invoicesBeforePart2 + 2, Invoice::query()->forShop($shop->id)->count());
    }
}
