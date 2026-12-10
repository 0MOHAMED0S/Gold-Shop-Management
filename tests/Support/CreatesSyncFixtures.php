<?php

namespace Tests\Support;

use App\Enums\GoldItemStatus;
use App\Enums\InventoryLocationType;
use App\Enums\OwnershipType;
use App\Enums\RoleName;
use App\Models\Branch;
use App\Models\BranchUser;
use App\Models\GoldItem;
use App\Models\PosDevice;
use App\Models\Shop;
use App\Models\User;
use App\Services\Receipts\FakeExternalReceiptClient;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

trait CreatesSyncFixtures
{
    protected ?string $fakeReceiptSqlitePath = null;

    protected function initIsolatedFakeReceiptStore(): FakeExternalReceiptClient
    {
        $dir = storage_path('framework/testing/external-receipts');
        if (! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        $this->fakeReceiptSqlitePath = $dir.DIRECTORY_SEPARATOR.'receipts_'.Str::uuid()->toString().'.sqlite';
        config()->set('receipts.driver', 'fake');
        config()->set('receipts.fake.database_path', $this->fakeReceiptSqlitePath);

        $client = new FakeExternalReceiptClient($this->fakeReceiptSqlitePath);
        $client->resetStore();

        return $client;
    }

    protected function cleanupIsolatedFakeReceiptStore(): void
    {
        if ($this->fakeReceiptSqlitePath !== null) {
            foreach ([$this->fakeReceiptSqlitePath, $this->fakeReceiptSqlitePath.'-wal', $this->fakeReceiptSqlitePath.'-shm'] as $file) {
                if (file_exists($file)) {
                    @unlink($file);
                }
            }
            $this->fakeReceiptSqlitePath = null;
        }
    }

    /**
     * @return array{shop: Shop, branch1: Branch, branch2: Branch, owner: User, manager: User, cashier: User, accountant: User}
     */
    protected function createBranchedSyncShopFixture(string $codePrefix = 'SYNC-A', string $timezone = 'Africa/Cairo'): array
    {
        $shop = Shop::factory()->create([
            'code' => $codePrefix,
            'name' => "{$codePrefix} Gold Shop",
            'slug' => strtolower($codePrefix).'-'.Str::lower(Str::random(6)),
            'has_branches' => true,
            'status' => 'active',
            'currency_code' => 'EGP',
            'timezone' => $timezone,
        ]);

        $shop->settings()->create([
            'default_karat' => 21,
            'allowed_wastage_mg' => 200,
            'wastage_limit_mode' => 'fixed_mg',
            'require_owner_approval_above_wastage' => true,
            'allow_sale_on_closed_day' => false,
            'auto_open_next_period_on_close' => false,
            'receipt_delivery_enabled' => true,
        ]);

        $branch1 = Branch::factory()->create([
            'shop_id' => $shop->id,
            'code' => 'BR-01',
            'name' => 'Main Branch',
            'is_main' => true,
            'is_active' => true,
        ]);

        $branch2 = Branch::factory()->create([
            'shop_id' => $shop->id,
            'code' => 'BR-02',
            'name' => 'Secondary Branch',
            'is_main' => false,
            'is_active' => true,
        ]);

        $owner = $this->createSyncUser($shop, RoleName::OWNER, 'OWN', true, [$branch1, $branch2], $branch1);
        $shop->update(['owner_user_id' => $owner->id]);

        $manager = $this->createSyncUser($shop, RoleName::MANAGER, 'MGR', false, [$branch1], $branch1);
        $cashier = $this->createSyncUser($shop, RoleName::CASHIER, 'CSH', false, [$branch1], $branch1);
        $accountant = $this->createSyncUser($shop, RoleName::ACCOUNTANT, 'ACC', true, [$branch1, $branch2], $branch1);

        return [
            'shop' => $shop->fresh('settings'),
            'branch1' => $branch1,
            'branch2' => $branch2,
            'owner' => $owner,
            'manager' => $manager,
            'cashier' => $cashier,
            'accountant' => $accountant,
        ];
    }

    /**
     * @return array{shop: Shop, owner: User, manager: User, cashier: User}
     */
    protected function createBranchlessSyncShopFixture(string $codePrefix = 'SYNC-B', string $timezone = 'Africa/Cairo'): array
    {
        $shop = Shop::factory()->create([
            'code' => $codePrefix,
            'name' => "{$codePrefix} Branchless Gold Shop",
            'slug' => strtolower($codePrefix).'-'.Str::lower(Str::random(6)),
            'has_branches' => false,
            'status' => 'active',
            'currency_code' => 'EGP',
            'timezone' => $timezone,
        ]);

        $shop->settings()->create([
            'default_karat' => 21,
            'allowed_wastage_mg' => 200,
            'wastage_limit_mode' => 'fixed_mg',
            'require_owner_approval_above_wastage' => true,
            'allow_sale_on_closed_day' => false,
            'auto_open_next_period_on_close' => false,
            'receipt_delivery_enabled' => true,
        ]);

        $owner = $this->createSyncUser($shop, RoleName::OWNER, 'OWN', true, [], null);
        $shop->update(['owner_user_id' => $owner->id]);

        $manager = $this->createSyncUser($shop, RoleName::MANAGER, 'MGR', false, [], null);
        $cashier = $this->createSyncUser($shop, RoleName::CASHIER, 'CSH', false, [], null);

        return [
            'shop' => $shop->fresh('settings'),
            'owner' => $owner,
            'manager' => $manager,
            'cashier' => $cashier,
        ];
    }

    /**
     * @param  list<Branch>  $branches
     */
    protected function createSyncUser(
        Shop $shop,
        RoleName $role,
        string $codePrefix,
        bool $allBranches,
        array $branches,
        ?Branch $defaultBranch,
    ): User {
        $suffix = strtoupper(Str::random(4));
        $user = User::factory()->create([
            'shop_id' => $shop->id,
            'employee_code' => "{$codePrefix}-{$suffix}",
            'email' => strtolower("{$shop->code}.{$codePrefix}.{$suffix}@example.test"),
            'is_platform_admin' => false,
            'is_active' => true,
            'all_branches_access' => $allBranches,
        ]);
        $user->assignRole($role->value);

        foreach ($branches as $branch) {
            BranchUser::query()->create([
                'shop_id' => $shop->id,
                'branch_id' => $branch->id,
                'user_id' => $user->id,
                'is_default' => $defaultBranch !== null && $defaultBranch->id === $branch->id,
                'is_active' => true,
            ]);
        }

        return $user->fresh();
    }

    /**
     * Seed balanced gold items via the Phase 1 Scrap -> Workshop pipeline so reconciliation passes cleanly.
     *
     * @param  list<array{code: string, name: string, karat: int, weight_mg: int, price_piasters: int}>  $items
     */
    protected function seedAvailableGoldItemsViaWorkshop(
        User $owner,
        ?int $branchId,
        array $items,
        string $lotCode = 'LOT-SYNC-01',
        string $orderCode = 'WO-SYNC-01',
        string $receiptCode = 'WR-SYNC-01',
    ): void {
        $headers = $branchId !== null ? ['X-Branch-Id' => (string) $branchId] : [];
        $totalWeight = array_sum(array_map(static fn (array $i): int => (int) $i['weight_mg'], $items));

        $lotResp = $this->actingAs($owner)->postJson('/api/v1/inventory/scrap-lots', [
            'lot_code' => $lotCode,
            'karat' => (int) $items[0]['karat'],
            'weight_mg' => $totalWeight,
            'notes' => 'Sync test scrap intake',
        ], array_merge($headers, ['Idempotency-Key' => 'scrap-'.$lotCode.'-'.Str::random(6)]));
        $lotResp->assertStatus(201);
        $lotId = (int) $lotResp->json('data.id');

        $orderResp = $this->actingAs($owner)->postJson("/api/v1/inventory/scrap-lots/{$lotId}/workshop-orders", [
            'order_number' => $orderCode,
            'workshop_name' => 'Sync Test Workshop',
            'sent_weight_mg' => $totalWeight,
        ], array_merge($headers, ['Idempotency-Key' => 'wo-'.$orderCode.'-'.Str::random(6)]));
        $orderResp->assertStatus(201);
        $orderId = (int) $orderResp->json('data.id');

        $receiptResp = $this->actingAs($owner)->postJson("/api/v1/inventory/workshop-orders/{$orderId}/receipts", [
            'receipt_number' => $receiptCode,
            'items' => $items,
        ], array_merge($headers, ['Idempotency-Key' => 'wr-'.$receiptCode.'-'.Str::random(6)]));
        $receiptResp->assertStatus(201);
    }

    protected function createDirectAvailableGoldItem(
        Shop $shop,
        ?Branch $branch,
        string $code,
        int $pricePiasters,
        int $weightMg = 10_000,
        int $karat = 21,
        OwnershipType $ownership = OwnershipType::SHOP_OWNED,
        ?int $merchantId = null,
    ): GoldItem {
        return GoldItem::query()->create([
            'shop_id' => $shop->id,
            'branch_id' => $branch?->id,
            'code' => $code,
            'name' => "Gold Item {$code}",
            'karat' => $karat,
            'weight_mg' => $weightMg,
            'price_piasters' => $pricePiasters,
            'ownership_type' => $ownership,
            'merchant_id' => $merchantId,
            'status' => GoldItemStatus::AVAILABLE,
            'location_type' => $branch !== null ? InventoryLocationType::BRANCH : InventoryLocationType::SHOP,
        ]);
    }

    protected function registerPosDeviceViaApi(User $managerOrOwner, ?int $branchId, string $deviceCode, string $name): PosDevice
    {
        $headers = $branchId !== null ? ['X-Branch-Id' => (string) $branchId] : [];
        $resp = $this->actingAs($managerOrOwner)->postJson('/api/v1/sync/devices', [
            'device_code' => $deviceCode,
            'name' => $name,
        ], $headers);
        $resp->assertStatus(201);

        return PosDevice::query()->findOrFail((int) $resp->json('data.id'));
    }

    /**
     * Freeze Laravel/Carbon (both Carbon and CarbonImmutable) to an explicit local date/time.
     */
    protected function freezeSyncClock(string $localDateTime, string $timezone = 'Africa/Cairo'): CarbonImmutable
    {
        $frozen = CarbonImmutable::parse($localDateTime, $timezone);
        Carbon::setTestNow($frozen);

        return $frozen;
    }

    /**
     * Restore the active Laravel/Carbon clock after frozen-time tests.
     */
    protected function resetSyncClock(): void
    {
        Carbon::setTestNow();
    }

    /**
     * Return an explicit-offset ISO-8601 timestamp strictly $minusSeconds before the active/frozen clock.
     * Note: Subtracting seconds near 00:00 in $timezone intentionally crosses into the prior calendar day;
     * use freezeSyncClock() or sameDayIsoTimestamp() when testing same-business-day operations.
     */
    protected function recentIsoTimestamp(int $minusSeconds = 60, string $timezone = 'Africa/Cairo'): string
    {
        return CarbonImmutable::now($timezone)->subSeconds($minusSeconds)->format('Y-m-d\TH:i:sP');
    }

    /**
     * Return an explicit-offset ISO-8601 timestamp guaranteed to stay on $businessDate in $timezone
     * without crossing midnight backward or exceeding the active/frozen clock.
     */
    protected function sameDayIsoTimestamp(
        string $businessDate,
        int $minusSeconds = 60,
        string $timezone = 'Africa/Cairo',
    ): string {
        $nowInTz = CarbonImmutable::now($timezone);
        $dayStart = CarbonImmutable::parse($businessDate.' 00:00:00', $timezone);

        if ($nowInTz->toDateString() === $businessDate) {
            $candidate = $nowInTz->subSeconds(max(0, $minusSeconds));

            return ($candidate->lt($dayStart) ? $dayStart : $candidate)->format('Y-m-d\TH:i:sP');
        }

        $midDay = CarbonImmutable::parse($businessDate.' 12:00:00', $timezone)->subSeconds(max(0, $minusSeconds));
        $clamped = $midDay->lt($dayStart) ? $dayStart : $midDay;

        if ($clamped->gt($nowInTz) && $nowInTz->gte($dayStart)) {
            $clamped = $nowInTz;
        }

        return $clamped->format('Y-m-d\TH:i:sP');
    }
}
