<?php

namespace Tests\Feature\Sync;

use App\Enums\RoleName;
use App\Models\Invoice;
use App\Models\SyncOperation;
use App\Models\Treasury;
use App\Services\Sync\SyncDeviceDrainService;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Tests\Support\CreatesSyncFixtures;
use Tests\Support\TruncatesDatabaseTables;
use Tests\TestCase;

class OfflineSyncPeriodAndTreasuryResolutionTest extends TestCase
{
    use CreatesSyncFixtures;
    use DatabaseTruncation;
    use TruncatesDatabaseTables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        config()->set('sync.inline_drain_enabled', true);
        config()->set('sync.retry_base_backoff_seconds', 0);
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
     * T-SYNC-13 (Q5):
     * - Day 1 offline sale arriving after Day 1 closed & Day 2 open -> AWAITING_RESOLUTION (closed_period),
     *   NEVER silently posted into Day 2, Day 1 daily_closings checksum remains intact, workers skip, Device B unblocked.
     * - resolve-treasury rejects with 409 SYNC_RESOLUTION_TYPE_MISMATCH.
     * - Owner/Accountant resolve-period (post_to_current_open_period) preserves original invoices.sold_at, advances cursor,
     *   drains queued seq 2, and replays idempotently; resolve-period (reject) rejects without posting.
     * - Unopened future Day 3 -> RETRY_WAIT (TARGET_BUSINESS_PERIOD_NOT_OPEN) -> auto-drains once Day 3 opens!
     */
    public function test_t_sync_13_closed_period_hold_manual_resolution_and_future_period_auto_retry(): void
    {
        $fx = $this->createBranchedSyncShopFixture('SYNC-T13', 'Africa/Cairo');
        $shop = $fx['shop'];
        $branch1 = $fx['branch1'];
        $owner = $fx['owner'];
        $accountant = $fx['accountant'];
        $cashier = $fx['cashier'];
        $headers = ['X-Branch-Id' => (string) $branch1->id];

        $day1 = now($shop->timezone)->subDays(3)->toDateString();
        $day2 = now($shop->timezone)->subDays(2)->toDateString();
        $day3 = now($shop->timezone)->subDay()->toDateString();

        // Open Day 1, close Day 1, open Day 2.
        $p1Resp = $this->actingAs($owner)->postJson('/api/v1/periods', ['business_date' => $day1], ['Idempotency-Key' => 'open-d1']);
        $p1Resp->assertStatus(201);
        $period1Id = (int) $p1Resp->json('data.id');

        $this->actingAs($owner)->postJson("/api/v1/periods/{$period1Id}/close", ['notes' => 'Day 1 close'], ['Idempotency-Key' => 'close-d1'])
            ->assertStatus(200);

        $p2Resp = $this->actingAs($owner)->postJson('/api/v1/periods', ['business_date' => $day2], ['Idempotency-Key' => 'open-d2']);
        $p2Resp->assertStatus(201);
        $period2Id = (int) $p2Resp->json('data.id');

        $this->createDirectAvailableGoldItem($shop, $branch1, 'CP-1', 1_000_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'CP-2', 1_100_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'CP-3', 1_200_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'CP-B1', 1_300_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'CP-D3', 1_400_000);

        $deviceA = $this->registerPosDeviceViaApi($owner, $branch1->id, 'POS-A', 'Device A');
        $this->registerPosDeviceViaApi($owner, $branch1->id, 'POS-B', 'Device B');

        $day1SaleTs = "{$day1}T18:15:00+02:00";
        $day2SaleTs = "{$day2}T10:30:00+02:00";
        $day3SaleTs = "{$day3}T09:00:00+02:00";

        // Queue Device A seq 2 (Day 2 valid sale) behind missing seq 1.
        $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-A',
            'sequence_number' => 2,
            'client_created_at' => $day2SaleTs,
            'payload' => ['item_codes' => ['CP-2']],
        ], $headers)->assertStatus(202)->assertJsonPath('data.status', 'waiting');

        // Submit Device A seq 1 (captured on CLOSED Day 1) -> MUST enter awaiting_resolution, NEVER silently post into Day 2!
        $seq1 = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-A',
            'sequence_number' => 1,
            'client_created_at' => $day1SaleTs,
            'payload' => ['item_codes' => ['CP-1']],
        ], $headers);
        $seq1->assertStatus(202)
            ->assertJsonPath('data.status', 'awaiting_resolution')
            ->assertJsonPath('data.resolution_type', 'closed_period')
            ->assertJsonPath('data.error_code', 'ORIGINAL_BUSINESS_PERIOD_CLOSED')
            ->assertJsonPath('data.intended_business_date', $day1)
            ->assertJsonPath('data.blocked_business_period_id', $period1Id)
            ->assertJsonPath('data.device_last_processed_sequence', 0);

        $op1Id = (int) $seq1->json('data.id');

        // Background worker skips awaiting_resolution ops (zero infinite retry spin, zero silent posting)!
        $workerStats = app(SyncDeviceDrainService::class)->drainPendingDevices(shopId: $shop->id);
        $this->assertSame(0, $workerStats['operations_processed']);
        $this->assertSame(0, Invoice::query()->forShop($shop->id)->count());

        // Device B continues completely unblocked for Day 2!
        $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-B',
            'sequence_number' => 1,
            'client_created_at' => $day2SaleTs,
            'payload' => ['item_codes' => ['CP-B1']],
        ], $headers)->assertStatus(200)->assertJsonPath('data.status', 'succeeded');

        // Calling resolve-treasury on a closed_period op -> 409 SYNC_RESOLUTION_TYPE_MISMATCH!
        $this->actingAs($accountant)->postJson("/api/v1/sync/operations/{$op1Id}/resolve-treasury", [
            'action' => 'reject',
            'reason' => 'Wrong resolution endpoint',
        ], ['Idempotency-Key' => 'wrong-res-type-1'])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'SYNC_RESOLUTION_TYPE_MISMATCH');

        // Cashier denied resolve-period (403); Accountant resolves post_to_current_open_period (200)!
        $this->actingAs($cashier)->postJson("/api/v1/sync/operations/{$op1Id}/resolve-period", [
            'action' => 'post_to_current_open_period',
            'reason' => 'Unauthorized cashier',
        ], ['Idempotency-Key' => 'cashier-res-1'])->assertStatus(403);

        $resolve1 = $this->actingAs($accountant)->postJson("/api/v1/sync/operations/{$op1Id}/resolve-period", [
            'action' => 'post_to_current_open_period',
            'reason' => 'Verified physical Day 1 receipt; approved late posting into Day 2.',
        ], ['Idempotency-Key' => 'resolve-period-op1']);
        $resolve1->assertStatus(200)
            ->assertHeader('X-Idempotency-Replayed', 'false')
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.posted_business_period_id', $period2Id)
            ->assertJsonPath('data.resolution_action', 'post_to_current_open_period')
            ->assertJsonPath('data.resolved_by_user_id', $accountant->id);

        // Idempotent replay of resolve-period creates zero duplicates!
        $this->actingAs($accountant)->postJson("/api/v1/sync/operations/{$op1Id}/resolve-period", [
            'action' => 'post_to_current_open_period',
            'reason' => 'Verified physical Day 1 receipt; approved late posting into Day 2.',
        ], ['Idempotency-Key' => 'resolve-period-op1'])
            ->assertStatus(200)
            ->assertHeader('X-Idempotency-Replayed', 'true');

        // Verify original Day 1 timestamp preserved on invoice.sold_at AND queued seq 2 drained automatically!
        $inv1 = Invoice::query()->findOrFail((int) $resolve1->json('data.result_invoice_id'));
        $this->assertSame($period2Id, (int) $inv1->business_period_id);
        $this->assertSame(
            CarbonImmutable::parse($day1SaleTs)->utc()->toIso8601String(),
            $inv1->sold_at->utc()->toIso8601String()
        ); // exact original Day 1 18:15+02 -> 16:15Z (F-P4-06: dynamic, date-independent!)
        $this->assertSame(2, (int) $deviceA->fresh()->last_processed_sequence);

        // Day 1 immutable closing statement checksum remains 100% verified and untouched!
        $this->actingAs($owner)->getJson("/api/v1/periods/{$period1Id}/statement")
            ->assertStatus(200)
            ->assertJsonPath('data.integrity_verified', true)
            ->assertJsonPath('data.summary.invoices_count', 0);

        // Second closed-period op resolved explicitly via `reject` -> zero invoice, advances cursor!
        $seq3 = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-A',
            'sequence_number' => 3,
            'client_created_at' => $day1SaleTs,
            'payload' => ['item_codes' => ['CP-3']],
        ], $headers);
        $seq3->assertStatus(202)->assertJsonPath('data.status', 'awaiting_resolution');
        $op3Id = (int) $seq3->json('data.id');

        $this->actingAs($owner)->postJson("/api/v1/sync/operations/{$op3Id}/resolve-period", [
            'action' => 'reject',
            'reason' => 'Duplicate manual entry already booked on Day 1.',
        ], ['Idempotency-Key' => 'resolve-period-op3-reject'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.error_code', 'REJECTED_CLOSED_PERIOD');
        $this->assertSame(3, (int) $deviceA->fresh()->last_processed_sequence);

        // Future unopened Day 3 op -> enters RETRY_WAIT (TARGET_BUSINESS_PERIOD_NOT_OPEN) -> open Day 3 -> auto-drains!
        $seq4 = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-A',
            'sequence_number' => 4,
            'client_created_at' => $day3SaleTs,
            'payload' => ['item_codes' => ['CP-D3']],
        ], $headers);
        $seq4->assertStatus(202)
            ->assertJsonPath('data.status', 'retry_wait')
            ->assertJsonPath('data.error_code', 'TARGET_BUSINESS_PERIOD_NOT_OPEN');

        // Close Day 2 & open Day 3 -> worker auto-drains seq 4 into Day 3!
        $this->actingAs($owner)->postJson("/api/v1/periods/{$period2Id}/close", ['notes' => 'Day 2 close'], ['Idempotency-Key' => 'close-d2'])->assertStatus(200);
        $p3Resp = $this->actingAs($owner)->postJson('/api/v1/periods', ['business_date' => $day3], ['Idempotency-Key' => 'open-d3']);
        $p3Resp->assertStatus(201);
        $period3Id = (int) $p3Resp->json('data.id');

        $stats3 = app(SyncDeviceDrainService::class)->drainPendingDevices(shopId: $shop->id);
        $this->assertSame(1, $stats3['succeeded']);
        $this->assertSame($period3Id, (int) SyncOperation::query()->findOrFail((int) $seq4->json('data.id'))->posted_business_period_id);
    }

    /**
     * T-SYNC-15 (R-Q2):
     * Soft-deleted / permanently retired treasury enters AWAITING_RESOLUTION (treasury_retired / TREASURY_RETIRED),
     * NOT retry_wait, uses separate resolve-treasury endpoint, blocks cross-branch treasuries, redacts central treasury
     * balance for branch-restricted viewers on InvoiceResource, refuses silent closed-period crossing, and handles branchless reject.
     */
    public function test_t_sync_15_retired_treasury_separate_resolution_and_accounting_isolation(): void
    {
        $fx = $this->createBranchedSyncShopFixture('SYNC-T15', 'Africa/Cairo');
        $shop = $fx['shop'];
        $branch1 = $fx['branch1'];
        $branch2 = $fx['branch2'];
        $owner = $fx['owner'];
        $cashier = $fx['cashier'];
        $branchRestrictedAccountant = $this->createSyncUser($shop, RoleName::ACCOUNTANT, 'ACC-B1', false, [$branch1], $branch1);
        $headers1 = ['X-Branch-Id' => (string) $branch1->id];

        $today = now($shop->timezone)->toDateString();
        $p1Resp = $this->actingAs($owner)->postJson('/api/v1/periods', ['business_date' => $today], ['Idempotency-Key' => 't15-open-d1']);
        $p1Resp->assertStatus(201);
        $period1Id = (int) $p1Resp->json('data.id');

        // Provision Branch 1 treasury (then permanently soft-delete it), Branch 2 treasury, and Shop Central treasury (branch_id = null).
        $retiredTreasuryB1 = Treasury::query()->create([
            'shop_id' => $shop->id,
            'branch_id' => $branch1->id,
            'code' => 'TRS-BR1',
            'name' => 'Branch 1 Retired Treasury',
            'currency_code' => 'EGP',
            'balance_piasters' => 500_000,
            'is_active' => true,
        ]);
        $retiredTreasuryB1->delete(); // soft-deleted = permanently retired!

        $treasuryB2 = Treasury::query()->create([
            'shop_id' => $shop->id,
            'branch_id' => $branch2->id,
            'code' => 'TRS-BR2',
            'name' => 'Branch 2 Active Treasury',
            'currency_code' => 'EGP',
            'balance_piasters' => 9_000_000,
            'is_active' => true,
        ]);

        $centralTreasury = Treasury::query()->create([
            'shop_id' => $shop->id,
            'branch_id' => null,
            'code' => 'TRS-CENTRAL',
            'name' => 'Shop Central Treasury',
            'currency_code' => 'EGP',
            'balance_piasters' => 50_000_000,
            'is_active' => true,
        ]);

        $this->createDirectAvailableGoldItem($shop, $branch1, 'TR-1', 1_000_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'TR-2', 1_100_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'TR-3', 1_200_000);
        $this->createDirectAvailableGoldItem($shop, $branch2, 'TR-B2', 1_500_000);

        $deviceA = $this->registerPosDeviceViaApi($owner, $branch1->id, 'POS-TR1', 'Branch 1 POS');
        $this->registerPosDeviceViaApi($owner, $branch2->id, 'POS-TR2', 'Branch 2 POS');

        // Submit op #1 on Branch 1 -> hits soft-deleted treasury -> AWAITING_RESOLUTION (treasury_retired / TREASURY_RETIRED)!
        $op1Resp = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-TR1',
            'sequence_number' => 1,
            'client_created_at' => $this->recentIsoTimestamp(120, $shop->timezone),
            'payload' => ['item_codes' => ['TR-1']],
        ], $headers1);
        $op1Resp->assertStatus(202)
            ->assertJsonPath('data.status', 'awaiting_resolution')
            ->assertJsonPath('data.resolution_type', 'treasury_retired')
            ->assertJsonPath('data.error_code', 'TREASURY_RETIRED')
            ->assertJsonPath('data.blocked_treasury_id', $retiredTreasuryB1->id)
            ->assertJsonPath('data.device_last_processed_sequence', 0);

        $op1Id = (int) $op1Resp->json('data.id');

        // Background worker skips awaiting_resolution; Branch 2 device continues unblocked!
        $this->assertSame(0, app(SyncDeviceDrainService::class)->drainPendingDevices(shopId: $shop->id)['operations_processed']);
        $this->actingAs($owner)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-TR2',
            'sequence_number' => 1,
            'client_created_at' => $this->recentIsoTimestamp(100, $shop->timezone),
            'payload' => ['item_codes' => ['TR-B2']],
        ], ['X-Branch-Id' => (string) $branch2->id])->assertStatus(200)->assertJsonPath('data.status', 'succeeded');

        // 1. Calling resolve-period on TREASURY_RETIRED op -> 409 SYNC_RESOLUTION_TYPE_MISMATCH!
        $this->actingAs($owner)->postJson("/api/v1/sync/operations/{$op1Id}/resolve-period", [
            'action' => 'post_to_current_open_period',
            'reason' => 'Must not assume period resolution fixes retired treasury',
        ], ['Idempotency-Key' => 'wrong-period-call'])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'SYNC_RESOLUTION_TYPE_MISMATCH');

        // 2. Selecting another branch's treasury (Branch 2) -> 422 CROSS_BRANCH_TREASURY_NOT_ALLOWED!
        $this->actingAs($owner)->postJson("/api/v1/sync/operations/{$op1Id}/resolve-treasury", [
            'action' => 'post_with_treasury',
            'target_treasury_id' => $treasuryB2->id,
            'reason' => 'Invalid cross-branch treasury attempt',
        ], ['Idempotency-Key' => 'cross-branch-trs'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'CROSS_BRANCH_TREASURY_NOT_ALLOWED');

        // 3. Selecting the retired soft-deleted treasury itself -> 422 TARGET_TREASURY_UNAVAILABLE!
        $this->actingAs($owner)->postJson("/api/v1/sync/operations/{$op1Id}/resolve-treasury", [
            'action' => 'post_with_treasury',
            'target_treasury_id' => $retiredTreasuryB1->id,
            'reason' => 'Cannot pick soft-deleted treasury',
        ], ['Idempotency-Key' => 'retired-trs-self'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'TARGET_TREASURY_UNAVAILABLE');

        // 4. Branch-restricted accountant selecting shop central treasury -> 403 CENTRAL_TREASURY_ACCESS_REQUIRED!
        $this->actingAs($branchRestrictedAccountant)->postJson("/api/v1/sync/operations/{$op1Id}/resolve-treasury", [
            'action' => 'post_with_treasury',
            'target_treasury_id' => $centralTreasury->id,
            'reason' => 'Branch restricted accountant lacks central access',
        ], ['Idempotency-Key' => 'restricted-central-trs'])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'CENTRAL_TREASURY_ACCESS_REQUIRED');

        // 5. Owner (all_branches_access + treasury.manage) resolves post_with_treasury to shop central treasury -> 200!
        $resolved1 = $this->actingAs($owner)->postJson("/api/v1/sync/operations/{$op1Id}/resolve-treasury", [
            'action' => 'post_with_treasury',
            'target_treasury_id' => $centralTreasury->id,
            'reason' => 'Owner approved central treasury routing for Branch 1 offline sale.',
        ], ['Idempotency-Key' => 'owner-central-trs-1']);
        $resolved1->assertStatus(200)
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.selected_treasury_id', $centralTreasury->id)
            ->assertJsonPath('data.resolved_by_user_id', $owner->id)
            ->assertJsonPath('data.resolution_action', 'post_with_treasury');

        $inv1Id = (int) $resolved1->json('data.result_invoice_id');
        $this->assertSame(51_000_000, (int) $centralTreasury->fresh()->balance_piasters);
        $this->assertSame(1, (int) $deviceA->fresh()->last_processed_sequence);

        // Verify branch-restricted Cashier viewing GET /v1/sales/{invoice} gets REDACTED central treasury balances!
        $cashierInvoiceView = $this->actingAs($cashier)->getJson("/api/v1/sales/{$inv1Id}", $headers1);
        $cashierInvoiceView->assertStatus(200)
            ->assertJsonPath('data.treasury.balance_piasters', null)
            ->assertJsonPath('data.treasury.is_balance_redacted', true)
            ->assertJsonPath('data.treasury_movements.0.balance_before_piasters', null)
            ->assertJsonPath('data.treasury_movements.0.balance_after_piasters', null);

        // Owner sees full unredacted central treasury balance!
        $this->actingAs($owner)->getJson("/api/v1/sales/{$inv1Id}")
            ->assertStatus(200)
            ->assertJsonPath('data.treasury.balance_piasters', 51_000_000);

        // 6. Resolve op #2 via explicit `reject` -> REJECTED_TREASURY_RETIRED, zero invoice, advances cursor!
        $op2Resp = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-TR1',
            'sequence_number' => 2,
            'client_created_at' => $this->recentIsoTimestamp(90, $shop->timezone),
            'payload' => ['item_codes' => ['TR-2']],
        ], $headers1);
        $op2Resp->assertStatus(202)->assertJsonPath('data.status', 'awaiting_resolution');
        $op2Id = (int) $op2Resp->json('data.id');

        $this->actingAs($owner)->postJson("/api/v1/sync/operations/{$op2Id}/resolve-treasury", [
            'action' => 'reject',
            'reason' => 'Refunded in cash directly after treasury retirement.',
        ], ['Idempotency-Key' => 'owner-trs-reject-2'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.error_code', 'REJECTED_TREASURY_RETIRED')
            ->assertJsonPath('data.selected_treasury_id', null);
        $this->assertSame(2, (int) $deviceA->fresh()->last_processed_sequence);

        // 7. Compound edge case: op #3 held for TREASURY_RETIRED, THEN Day 1 closes -> post_with_treasury refuses 409 ORIGINAL_BUSINESS_PERIOD_CLOSED!
        $op3Resp = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-TR1',
            'sequence_number' => 3,
            'client_created_at' => $this->recentIsoTimestamp(80, $shop->timezone),
            'payload' => ['item_codes' => ['TR-3']],
        ], $headers1);
        $op3Resp->assertStatus(202)->assertJsonPath('data.resolution_type', 'treasury_retired');
        $op3Id = (int) $op3Resp->json('data.id');

        $this->actingAs($owner)->postJson("/api/v1/periods/{$period1Id}/close", ['notes' => 'Close Day 1'], ['Idempotency-Key' => 't15-close-d1'])
            ->assertStatus(200);

        $this->actingAs($owner)->postJson("/api/v1/sync/operations/{$op3Id}/resolve-treasury", [
            'action' => 'post_with_treasury',
            'target_treasury_id' => $centralTreasury->id,
            'reason' => 'Must not silently cross closed period',
        ], ['Idempotency-Key' => 'compound-period-trs'])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'ORIGINAL_BUSINESS_PERIOD_CLOSED');

        // 8. Branchless shop with soft-deleted sole treasury enters TREASURY_RETIRED and resolves via reject!
        $bl = $this->createBranchlessSyncShopFixture('SYNC-BLTR');
        $blTreasury = Treasury::query()->create([
            'shop_id' => $bl['shop']->id,
            'branch_id' => null,
            'code' => 'TRS-MAIN',
            'name' => 'Main Treasury',
            'currency_code' => 'EGP',
            'balance_piasters' => 0,
            'is_active' => true,
        ]);
        $blTreasury->delete();
        $this->createDirectAvailableGoldItem($bl['shop'], null, 'BLT-1', 1_000_000);
        $this->registerPosDeviceViaApi($bl['owner'], null, 'POS-BLT', 'Branchless POS');

        $blOp = $this->actingAs($bl['cashier'])->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-BLT',
            'sequence_number' => 1,
            'client_created_at' => $this->recentIsoTimestamp(60),
            'payload' => ['item_codes' => ['BLT-1']],
        ]);
        $blOp->assertStatus(202)
            ->assertJsonPath('data.status', 'awaiting_resolution')
            ->assertJsonPath('data.resolution_type', 'treasury_retired');

        $this->actingAs($bl['owner'])->postJson('/api/v1/sync/operations/'.(int) $blOp->json('data.id').'/resolve-treasury', [
            'action' => 'reject',
            'reason' => 'No active treasury slot available in branchless shop.',
        ], ['Idempotency-Key' => 'bl-trs-reject'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'rejected');
    }
}
