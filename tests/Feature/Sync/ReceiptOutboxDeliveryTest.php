<?php

namespace Tests\Feature\Sync;

use App\Enums\ReceiptDeliveryStatus;
use App\Models\ReceiptDelivery;
use App\Services\Audit\AuditLogger;
use App\Services\Receipts\FakeExternalReceiptClient;
use App\Services\Receipts\ReceiptDeliveryWorkerService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Tests\Support\CreatesSyncFixtures;
use Tests\Support\TruncatesDatabaseTables;
use Tests\TestCase;

class ReceiptOutboxDeliveryTest extends TestCase
{
    use CreatesSyncFixtures;
    use DatabaseTruncation;
    use TruncatesDatabaseTables;

    private FakeExternalReceiptClient $fakeClient;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        config()->set('receipts.retry_base_backoff_seconds', 0);
        config()->set('receipts.max_attempts', 3);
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
     * T-SYNC-03: ACK loss after external persistence + restart + lease expiry + retry with identical idempotency key
     * retains strictly 1 external receipt per invoice and transitions DB to DELIVERED.
     * Also tests transient backoff -> FAILED_PERMANENT -> Owner manual retry reusing exact same idempotency_key -> DELIVERED,
     * and 409 guards on DELIVERED and active SENDING leases.
     */
    public function test_t_sync_03_ack_loss_restart_dedup_permanent_failure_and_owner_manual_retry(): void
    {
        $fx = $this->createBranchedSyncShopFixture('SYNC-T03');
        $shop = $fx['shop'];
        $branch1 = $fx['branch1'];
        $owner = $fx['owner'];
        $cashier = $fx['cashier'];
        $headers = ['X-Branch-Id' => (string) $branch1->id];

        $this->createDirectAvailableGoldItem($shop, $branch1, 'RCPT-1', 1_200_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'RCPT-2', 1_500_000);

        $sale1 = $this->actingAs($cashier)->postJson('/api/v1/sales', ['item_codes' => ['RCPT-1']], array_merge($headers, [
            'Idempotency-Key' => 'sale-rcpt-1',
        ]));
        $sale1->assertStatus(201);

        /** @var ReceiptDelivery $delivery1 */
        $delivery1 = ReceiptDelivery::query()->forShop($shop->id)->where('invoice_id', (int) $sale1->json('data.id'))->firstOrFail();
        $originalKey1 = $delivery1->idempotency_key;

        // Arm ACK drop AFTER external SQLite commit for delivery #1!
        $this->fakeClient->armFault(FakeExternalReceiptClient::FAULT_DROP_ACK_AFTER_PERSIST, $originalKey1, 1);

        // Worker #1 runs 1 job -> external service PERSISTS receipt #1, then connection drops before DB confirmation!
        $run1 = app(ReceiptDeliveryWorkerService::class)->processBatch(shopId: $shop->id, maxJobs: 1);
        $this->assertSame(1, $run1['claimed']);
        $this->assertSame(1, $run1['retried']);
        $this->assertSame(0, $run1['delivered']);

        // External service ALREADY holds strictly 1 receipt row for key #1!
        $this->assertSame(1, $this->fakeClient->countReceiptsForShop($shop->id));
        $extRecordBeforeRestart = $this->fakeClient->findByIdempotencyKey($shop->id, $originalKey1);
        $this->assertNotNull($extRecordBeforeRestart);
        $this->assertSame(1, $extRecordBeforeRestart->receivedCount);
        $this->assertSame(ReceiptDeliveryStatus::PENDING, $delivery1->fresh()->status);

        // Simulate worker crash leaving row in SENDING with expired lease, then fresh restart of ReceiptDeliveryWorkerService!
        $delivery1->update([
            'status' => ReceiptDeliveryStatus::SENDING,
            'lease_token' => 'crashed-worker-token',
            'leased_until' => now()->subSeconds(5),
        ]);

        // Re-instantiate fresh worker & client pointing to the SAME isolated SQLite store (simulating full restart!).
        $freshWorker = new ReceiptDeliveryWorkerService(
            new FakeExternalReceiptClient($this->fakeClient->getDatabasePath()),
            app(AuditLogger::class),
        );
        $run2 = $freshWorker->processBatch(shopId: $shop->id);
        $this->assertSame(1, $run2['delivered']);

        $delivery1->refresh();
        $this->assertSame(ReceiptDeliveryStatus::DELIVERED, $delivery1->status);
        $this->assertSame($originalKey1, $delivery1->idempotency_key);
        $this->assertSame($extRecordBeforeRestart->externalReceiptRef, $delivery1->external_receipt_ref);
        $this->assertNotNull($delivery1->delivered_at);

        // External store STILL has strictly 1 receipt row for Invoice #1 (deduplicated, received_count = 2)!
        $this->assertSame(1, $this->fakeClient->countReceiptsForShop($shop->id));
        $extRecordAfter = $this->fakeClient->findByIdempotencyKey($shop->id, $originalKey1);
        $this->assertNotNull($extRecordAfter);
        $this->assertSame(2, $extRecordAfter->receivedCount);

        // Manual retry on already-DELIVERED receipt -> 409 RECEIPT_ALREADY_DELIVERED!
        $this->actingAs($owner)
            ->postJson("/api/v1/receipts/deliveries/{$delivery1->id}/retry")
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'RECEIPT_ALREADY_DELIVERED');

        // Part 2: Permanent 422 failure -> FAILED_PERMANENT -> Owner manual retry (same key!) -> DELIVERED!
        $sale2 = $this->actingAs($cashier)->postJson('/api/v1/sales', ['item_codes' => ['RCPT-2']], array_merge($headers, [
            'Idempotency-Key' => 'sale-rcpt-2',
        ]));
        $sale2->assertStatus(201);
        $delivery2 = ReceiptDelivery::query()->forShop($shop->id)->where('invoice_id', (int) $sale2->json('data.id'))->firstOrFail();
        $originalKey2 = $delivery2->idempotency_key;

        $this->fakeClient->armFault(FakeExternalReceiptClient::FAULT_PERMANENT_422, $originalKey2, 1);
        $run3 = app(ReceiptDeliveryWorkerService::class)->processBatch(shopId: $shop->id);
        $this->assertSame(1, $run3['failed_permanent']);
        $this->assertSame(ReceiptDeliveryStatus::FAILED_PERMANENT, $delivery2->fresh()->status);

        // Cashier denied receipts.retry (403); Owner allowed (200) and key remains identical!
        $this->actingAs($cashier)
            ->postJson("/api/v1/receipts/deliveries/{$delivery2->id}/retry")
            ->assertStatus(403);

        $retryResp = $this->actingAs($owner)
            ->postJson("/api/v1/receipts/deliveries/{$delivery2->id}/retry");
        $retryResp->assertStatus(200)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.idempotency_key', $originalKey2);

        // Active non-expired SENDING lease blocks manual retry -> 409 RECEIPT_DELIVERY_IN_PROGRESS!
        $delivery2->update([
            'status' => ReceiptDeliveryStatus::SENDING,
            'lease_token' => 'active-lease-tok',
            'leased_until' => now()->addSeconds(60),
        ]);
        $this->actingAs($owner)
            ->postJson("/api/v1/receipts/deliveries/{$delivery2->id}/retry")
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'RECEIPT_DELIVERY_IN_PROGRESS');

        // Clear simulated active lease and run receipts:work command -> delivers cleanly!
        $delivery2->update(['status' => ReceiptDeliveryStatus::PENDING, 'lease_token' => null, 'leased_until' => null]);
        $this->artisan('receipts:work', ['--once' => true, '--shop' => $shop->id])->assertExitCode(0);

        $this->assertSame(ReceiptDeliveryStatus::DELIVERED, $delivery2->fresh()->status);
        $this->assertSame(2, $this->fakeClient->countReceiptsForShop($shop->id));
    }
}
