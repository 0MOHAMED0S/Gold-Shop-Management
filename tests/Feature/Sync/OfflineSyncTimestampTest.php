<?php

namespace Tests\Feature\Sync;

use App\Models\Invoice;
use App\Models\SyncOperation;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Tests\Support\CreatesSyncFixtures;
use Tests\Support\TruncatesDatabaseTables;
use Tests\TestCase;

class OfflineSyncTimestampTest extends TestCase
{
    use CreatesSyncFixtures;
    use DatabaseTruncation;
    use TruncatesDatabaseTables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        config()->set('sync.inline_drain_enabled', true);
        $this->initIsolatedFakeReceiptStore();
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
     * T-SYNC-14 (R-Q1):
     * - Missing, null, malformed, calendar-invalid, and timezone-less client_created_at -> 422 VALIDATION_ERROR (not persisted)
     * - > 5 min in future -> 422 SYNC_CLIENT_TIMESTAMP_IN_FUTURE (not persisted)
     * - +2 min within drift -> accepted
     * - Timezone rollover (UTC 22:30 -> Africa/Cairo UTC+2 next calendar day) derives exact intended_business_date
     * - Original client_created_at preserved on BOTH sync_operations.client_created_at and invoices.sold_at separately from received_at
     * - Replaying same sequence with altered client_created_at -> 409 SYNC_SEQUENCE_CONFLICT
     */
    public function test_t_sync_14_mandatory_client_created_at_validation_timezone_derivation_and_preservation(): void
    {
        $fx = $this->createBranchedSyncShopFixture('SYNC-TS', 'Africa/Cairo');
        $shop = $fx['shop'];
        $branch1 = $fx['branch1'];
        $owner = $fx['owner'];
        $cashier = $fx['cashier'];
        $headers = ['X-Branch-Id' => (string) $branch1->id];

        $this->createDirectAvailableGoldItem($shop, $branch1, 'TS-1', 1_000_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'TS-2', 1_200_000);
        $this->registerPosDeviceViaApi($owner, $branch1->id, 'POS-TS', 'Timestamp POS');

        // 1. Missing client_created_at -> 422 VALIDATION_ERROR (single & batch)
        $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-TS',
            'sequence_number' => 1,
            'payload' => ['item_codes' => ['TS-1']],
        ], $headers)->assertStatus(422)->assertJsonPath('error_code', 'VALIDATION_ERROR');

        $this->actingAs($cashier)->postJson('/api/v1/sync/batches', [
            'device_code' => 'POS-TS',
            'operations' => [
                ['sequence_number' => 1, 'payload' => ['item_codes' => ['TS-1']]],
            ],
        ], $headers)->assertStatus(422)->assertJsonPath('error_code', 'VALIDATION_ERROR');

        // 2. Timezone-less & invalid calendar date -> 422 VALIDATION_ERROR
        $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-TS',
            'sequence_number' => 1,
            'client_created_at' => '2026-12-07T10:00:00',
            'payload' => ['item_codes' => ['TS-1']],
        ], $headers)->assertStatus(422)->assertJsonPath('error_code', 'VALIDATION_ERROR');

        $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-TS',
            'sequence_number' => 1,
            'client_created_at' => '2026-02-31T10:00:00Z',
            'payload' => ['item_codes' => ['TS-1']],
        ], $headers)->assertStatus(422)->assertJsonPath('error_code', 'VALIDATION_ERROR');

        // 3. > 5 minutes in the future -> 422 SYNC_CLIENT_TIMESTAMP_IN_FUTURE (never persisted!)
        $futureTs = CarbonImmutable::now('UTC')->addMinutes(8)->format('Y-m-d\TH:i:s\Z');
        $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-TS',
            'sequence_number' => 1,
            'client_created_at' => $futureTs,
            'payload' => ['item_codes' => ['TS-1']],
        ], $headers)->assertStatus(422)->assertJsonPath('error_code', 'SYNC_CLIENT_TIMESTAMP_IN_FUTURE');

        $this->assertSame(0, SyncOperation::query()->forShop($shop->id)->count());

        // 4. Historical offline timestamp crossing UTC midnight into Africa/Cairo (+02:00) next calendar day!
        // 2026-12-01T22:30:00Z == 2026-12-02T00:30:00+02:00 -> intended_business_date MUST be 2026-12-02!
        $rolloverUtc = '2026-12-01T22:30:00Z';
        $resp1 = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-TS',
            'sequence_number' => 1,
            'client_created_at' => $rolloverUtc,
            'payload' => ['item_codes' => ['TS-1']],
        ], $headers);
        $resp1->assertStatus(200)
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.intended_business_date', '2026-12-02');

        /** @var SyncOperation $op1 */
        $op1 = SyncOperation::query()->findOrFail((int) $resp1->json('data.id'));
        /** @var Invoice $inv1 */
        $inv1 = Invoice::query()->findOrFail((int) $op1->result_invoice_id);

        // Original client timestamp preserved on BOTH sync_operations.client_created_at AND invoices.sold_at!
        $this->assertSame('2026-12-01T22:30:00+00:00', $op1->client_created_at->utc()->toIso8601String());
        $this->assertSame('2026-12-01T22:30:00+00:00', $inv1->sold_at->utc()->toIso8601String());
        $this->assertSame('2026-12-02', $op1->intended_business_date->toDateString());
        // Server received_at is stored separately and strictly later than the historical client_created_at!
        $this->assertTrue($op1->received_at->gt($op1->client_created_at));

        // 5. Replaying seq 1 with altered client_created_at -> 409 SYNC_SEQUENCE_CONFLICT!
        $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-TS',
            'sequence_number' => 1,
            'client_created_at' => '2026-12-01T22:31:00Z',
            'payload' => ['item_codes' => ['TS-1']],
        ], $headers)->assertStatus(409)->assertJsonPath('error_code', 'SYNC_SEQUENCE_CONFLICT');

        // 6. Timestamp +2 minutes within allowed 5-minute clock drift -> accepted!
        $slightFuture = CarbonImmutable::now('UTC')->addMinutes(2)->format('Y-m-d\TH:i:s\Z');
        $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-TS',
            'sequence_number' => 2,
            'client_created_at' => $slightFuture,
            'payload' => ['item_codes' => ['TS-2']],
        ], $headers)->assertStatus(200)->assertJsonPath('data.status', 'succeeded');
    }
}
