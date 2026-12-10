<?php

namespace Tests\Support;

use App\Contracts\Receipts\ExternalReceiptClient;
use App\Contracts\Recovery\DurableOperationStore;
use App\Enums\BusinessPeriodStatus;
use App\Enums\OperatingScope;
use App\Enums\OwnershipType;
use App\Enums\RoleName;
use App\Enums\ShopStatus;
use App\Models\Branch;
use App\Models\BranchUser;
use App\Models\BusinessPeriod;
use App\Models\GoldItem;
use App\Models\Merchant;
use App\Models\Shop;
use App\Models\ShopSetting;
use App\Models\Treasury;
use App\Models\User;
use App\Services\Inventory\ConsignmentService;
use App\Services\Inventory\ScrapGoldService;
use App\Services\Inventory\WorkshopService;
use App\Services\Receipts\FakeExternalReceiptClient;
use App\Services\Recovery\SqliteDurableOperationStore;
use App\Support\Recovery\TenantTableTopology;
use App\Support\Tenancy\OperatingContext;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;

trait CreatesRecoveryFixtures
{
    protected string $recoveryTestTmpDir = '';

    protected string $durableSqlitePath = '';

    protected string $receiptSqlitePath = '';

    protected string $backupsRootPath = '';

    protected function setUpRecoveryIsolation(): void
    {
        $this->recoveryTestTmpDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gsms_p5_'.Str::lower(Str::random(12));
        mkdir($this->recoveryTestTmpDir, 0775, true);

        $this->durableSqlitePath = $this->recoveryTestTmpDir.DIRECTORY_SEPARATOR.'durable_operations.sqlite';
        $this->receiptSqlitePath = $this->recoveryTestTmpDir.DIRECTORY_SEPARATOR.'external_receipts.sqlite';
        $this->backupsRootPath = $this->recoveryTestTmpDir.DIRECTORY_SEPARATOR.'backups';
        mkdir($this->backupsRootPath, 0775, true);

        config([
            'recovery.durable.capture_enabled' => true,
            'recovery.durable.sqlite_path' => $this->durableSqlitePath,
            'recovery.durable.hmac_key' => null,
            'recovery.backups.path' => $this->backupsRootPath,
            'recovery.lease_seconds' => 60,
            'receipts.driver' => 'fake',
            'receipts.fake.database_path' => $this->receiptSqlitePath,
            'receipts.retry_base_backoff_seconds' => 0,
        ]);

        $this->app->bind(DurableOperationStore::class, fn (): DurableOperationStore => new SqliteDurableOperationStore($this->durableSqlitePath));
        $this->app->bind(ExternalReceiptClient::class, fn (): ExternalReceiptClient => new FakeExternalReceiptClient($this->receiptSqlitePath));

        app(DurableOperationStore::class)->initialize();
    }

    protected function tearDownRecoveryIsolation(): void
    {
        try {
            if ($this->recoveryTestTmpDir !== '' && is_dir($this->recoveryTestTmpDir)) {
                $this->deleteDirectoryRecursive($this->recoveryTestTmpDir);
            }
        } finally {
            $this->resetRecoveryClock();
        }
    }

    /**
     * Deterministically freeze Laravel/Carbon (both Carbon and CarbonImmutable) to a local shop date/time.
     */
    protected function freezeRecoveryClock(string $localDateTime, string $timezone = 'Africa/Cairo'): CarbonImmutable
    {
        $frozen = CarbonImmutable::parse($localDateTime, $timezone);
        Carbon::setTestNow($frozen);

        return $frozen;
    }

    /**
     * Restore the active Laravel/Carbon clock after frozen-time tests to prevent cross-test leakage.
     */
    protected function resetRecoveryClock(): void
    {
        Carbon::setTestNow();
    }

    /**
     * Build an explicit-offset ISO-8601 client timestamp guaranteed to fall strictly on the fixture's
     * open business_date in the shop's timezone and never exceed the active/frozen clock.
     *
     * @param  array<string, mixed>  $fixture
     */
    protected function sameBusinessDayClientTimestamp(array $fixture, int $minusSeconds = 60): string
    {
        /** @var Shop $shop */
        $shop = $fixture['shop'];
        $timezone = (string) ($shop->timezone ?: 'Africa/Cairo');

        /** @var BusinessPeriod $period */
        $period = $fixture['period'];
        $businessDate = $period->business_date->toDateString();

        return $this->businessDateIsoTimestamp($businessDate, $minusSeconds, $timezone);
    }

    /**
     * Generate an ISO-8601 timestamp with explicit offset strictly inside $businessDate ($timezone)
     * and never exceeding the active/frozen clock.
     */
    protected function businessDateIsoTimestamp(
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

    protected function deleteDirectoryRecursive(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir.DIRECTORY_SEPARATOR.$item;
            if (is_dir($path)) {
                $this->deleteDirectoryRecursive($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    protected function seedRolesAndPermissionsOnce(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
    }

    /**
     * Build a Type A (branched) or Type B (branchless) shop with realistic users, treasury, open period,
     * merchant, and balanced shop-owned + consigned gold items sharing identical business codes (`P1`, `P2`, `C1`).
     *
     * @return array<string, mixed>
     */
    protected function createRecoveryShopFixture(
        string $code,
        string $name,
        bool $hasBranches,
        ?string $businessDate = null,
        string $timezone = 'Africa/Cairo',
    ): array {
        $resolvedBusinessDate = $businessDate ?? CarbonImmutable::now($timezone)->toDateString();
        $slug = strtolower(str_replace('_', '-', $code)).'-'.Str::lower(Str::random(4));

        /** @var Shop $shop */
        $shop = Shop::query()->create([
            'code' => strtoupper($code),
            'name' => $name,
            'slug' => $slug,
            'has_branches' => $hasBranches,
            'status' => ShopStatus::ACTIVE,
            'currency_code' => 'EGP',
            'timezone' => $timezone,
        ]);

        ShopSetting::query()->create([
            'shop_id' => $shop->id,
            'default_karat' => 21,
            'allowed_wastage_mg' => 100,
            'wastage_limit_mode' => 'fixed_mg',
            'require_owner_approval_above_wastage' => true,
            'allow_sale_on_closed_day' => false,
            'auto_open_next_period_on_close' => false,
            'receipt_delivery_enabled' => true,
        ]);

        $branch1 = null;
        $branch2 = null;
        if ($hasBranches) {
            $branch1 = Branch::query()->create([
                'shop_id' => $shop->id,
                'code' => 'BR-MAIN',
                'name' => $name.' Main Branch',
                'is_main' => true,
                'is_active' => true,
            ]);
            $branch2 = Branch::query()->create([
                'shop_id' => $shop->id,
                'code' => 'BR-SECOND',
                'name' => $name.' Second Branch',
                'is_main' => false,
                'is_active' => true,
            ]);
        }

        $owner = User::query()->create([
            'shop_id' => $shop->id,
            'employee_code' => 'OWN-'.strtoupper($code),
            'name' => $name.' Owner',
            'email' => strtolower($code).'.owner.'.Str::lower(Str::random(5)).'@example.test',
            'password' => bcrypt('Password123!'),
            'is_platform_admin' => false,
            'is_active' => true,
            'all_branches_access' => true,
        ]);
        $owner->assignRole(RoleName::OWNER->value);
        $shop->update(['owner_user_id' => $owner->id]);

        $cashier = User::query()->create([
            'shop_id' => $shop->id,
            'employee_code' => 'CSH-'.strtoupper($code),
            'name' => $name.' Cashier',
            'email' => strtolower($code).'.cashier.'.Str::lower(Str::random(5)).'@example.test',
            'password' => bcrypt('Password123!'),
            'is_platform_admin' => false,
            'is_active' => true,
            'all_branches_access' => ! $hasBranches,
        ]);
        $cashier->assignRole(RoleName::CASHIER->value);

        $accountant = User::query()->create([
            'shop_id' => $shop->id,
            'employee_code' => 'ACC-'.strtoupper($code),
            'name' => $name.' Accountant',
            'email' => strtolower($code).'.accountant.'.Str::lower(Str::random(5)).'@example.test',
            'password' => bcrypt('Password123!'),
            'is_platform_admin' => false,
            'is_active' => true,
            'all_branches_access' => true,
        ]);
        $accountant->assignRole(RoleName::ACCOUNTANT->value);

        $manager = User::query()->create([
            'shop_id' => $shop->id,
            'employee_code' => 'MGR-'.strtoupper($code),
            'name' => $name.' Manager',
            'email' => strtolower($code).'.manager.'.Str::lower(Str::random(5)).'@example.test',
            'password' => bcrypt('Password123!'),
            'is_platform_admin' => false,
            'is_active' => true,
            'all_branches_access' => ! $hasBranches,
        ]);
        $manager->assignRole(RoleName::MANAGER->value);

        if ($hasBranches && $branch1 !== null) {
            foreach ([$cashier, $manager] as $branchUser) {
                BranchUser::query()->create([
                    'shop_id' => $shop->id,
                    'branch_id' => $branch1->id,
                    'user_id' => $branchUser->id,
                    'is_default' => true,
                    'is_active' => true,
                    'assigned_by' => $owner->id,
                ]);
            }
        }

        $treasury = Treasury::query()->create([
            'shop_id' => $shop->id,
            'branch_id' => $branch1?->id,
            'code' => $hasBranches ? 'TRS-BR1' : 'TRS-SHOP',
            'name' => $name.' Primary Treasury',
            'currency_code' => 'EGP',
            'balance_piasters' => 0,
            'is_active' => true,
        ]);

        $treasury2 = null;
        if ($hasBranches && $branch2 !== null) {
            $treasury2 = Treasury::query()->create([
                'shop_id' => $shop->id,
                'branch_id' => $branch2->id,
                'code' => 'TRS-BR2',
                'name' => $name.' Branch 2 Treasury',
                'currency_code' => 'EGP',
                'balance_piasters' => 0,
                'is_active' => true,
            ]);
        }

        $period = BusinessPeriod::query()->create([
            'shop_id' => $shop->id,
            'period_number' => 1,
            'business_date' => $resolvedBusinessDate,
            'status' => BusinessPeriodStatus::OPEN,
            'opened_by' => $owner->id,
            'opened_at' => CarbonImmutable::parse($resolvedBusinessDate.' 00:00:00', $timezone)->utc(),
        ]);

        $merchant = Merchant::query()->create([
            'shop_id' => $shop->id,
            'code' => 'MERCH-01',
            'name' => $name.' Gold Supplier',
            'is_active' => true,
            'created_by' => $owner->id,
        ]);

        $itemP1 = $this->seedBalancedGoldItem(
            shop: $shop,
            branch: $branch1,
            actor: $owner,
            code: 'P1',
            name: '21K Classic Ring P1',
            karat: 21,
            weightMg: 5000,
            pricePiasters: 1850000,
            ownership: OwnershipType::SHOP_OWNED,
            merchant: null,
        );

        $itemP2 = $this->seedBalancedGoldItem(
            shop: $shop,
            branch: $branch1,
            actor: $owner,
            code: 'P2',
            name: '21K Gold Bracelet P2',
            karat: 21,
            weightMg: 8000,
            pricePiasters: 2960000,
            ownership: OwnershipType::SHOP_OWNED,
            merchant: null,
        );

        $itemC1 = $this->seedBalancedGoldItem(
            shop: $shop,
            branch: $branch1,
            actor: $owner,
            code: 'C1',
            name: '21K Consigned Necklace C1',
            karat: 21,
            weightMg: 12000,
            pricePiasters: 4500000,
            ownership: OwnershipType::CONSIGNMENT,
            merchant: $merchant,
        );

        return [
            'shop' => $shop->fresh('settings'),
            'branch1' => $branch1,
            'branch2' => $branch2,
            'owner' => $owner,
            'cashier' => $cashier,
            'accountant' => $accountant,
            'manager' => $manager,
            'treasury' => $treasury,
            'treasury2' => $treasury2,
            'period' => $period,
            'business_date' => $resolvedBusinessDate,
            'merchant' => $merchant,
            'items' => [
                'P1' => $itemP1,
                'P2' => $itemP2,
                'C1' => $itemC1,
            ],
        ];
    }

    /**
     * Seed a GoldItem via the real Phase 1 inventory lifecycle services (Scrap -> Workshop -> Finished Item
     * or ConsignmentReceipt -> Consigned Item) so InventoryReconciliationService verifies 100% conservation.
     */
    protected function seedBalancedGoldItem(
        Shop $shop,
        ?Branch $branch,
        User $actor,
        string $code,
        string $name,
        int $karat,
        int $weightMg,
        int $pricePiasters,
        OwnershipType $ownership,
        ?Merchant $merchant,
    ): GoldItem {
        $context = new OperatingContext(
            shopId: (int) $shop->id,
            shop: $shop->fresh('settings'),
            hasBranches: (bool) $shop->has_branches,
            scope: $branch !== null ? OperatingScope::BRANCH : OperatingScope::SHOP,
            branchId: $branch?->id,
            branch: $branch,
        );

        $suffix = strtoupper(Str::random(4));

        if ($ownership === OwnershipType::CONSIGNMENT) {
            /** @var ConsignmentService $consignmentService */
            $consignmentService = app(ConsignmentService::class);
            $consignmentService->receiveConsignment($context, [
                'receipt_number' => 'CR-'.strtoupper($code).'-'.$suffix,
                'merchant_id' => $merchant?->id,
                'merchant_code' => $merchant?->code ?? 'MERCH-01',
                'merchant_name' => $merchant?->name ?? 'Default Merchant',
                'items' => [[
                    'code' => strtoupper($code),
                    'name' => $name,
                    'karat' => $karat,
                    'weight_mg' => $weightMg,
                    'price_piasters' => $pricePiasters,
                ]],
            ], $actor);

            return GoldItem::query()
                ->where('shop_id', $shop->id)
                ->where('code', strtoupper($code))
                ->firstOrFail();
        }

        /** @var ScrapGoldService $scrapService */
        $scrapService = app(ScrapGoldService::class);
        $lot = $scrapService->receiveScrap($context, [
            'lot_code' => 'LOT-'.strtoupper($code).'-'.$suffix,
            'karat' => $karat,
            'weight_mg' => $weightMg,
        ], $actor);

        /** @var WorkshopService $workshopService */
        $workshopService = app(WorkshopService::class);
        $order = $workshopService->dispatchToWorkshop($context, $lot, [
            'order_number' => 'WO-'.strtoupper($code).'-'.$suffix,
            'workshop_name' => 'Master Gold Workshop',
            'sent_weight_mg' => $weightMg,
        ], $actor);

        $workshopService->receiveFromWorkshop($context, $order, [
            'receipt_number' => 'WR-'.strtoupper($code).'-'.$suffix,
            'items' => [[
                'code' => strtoupper($code),
                'name' => $name,
                'karat' => $karat,
                'weight_mg' => $weightMg,
                'price_piasters' => $pricePiasters,
            ]],
        ], $actor);

        return GoldItem::query()
            ->where('shop_id', $shop->id)
            ->where('code', strtoupper($code))
            ->firstOrFail();
    }

    protected function createPlatformAdminUser(): User
    {
        $admin = User::query()->create([
            'shop_id' => null,
            'employee_code' => null,
            'name' => 'Platform Super Admin',
            'email' => 'super.admin.'.Str::lower(Str::random(6)).'@example.test',
            'password' => bcrypt('Password123!'),
            'is_platform_admin' => true,
            'is_active' => true,
            'all_branches_access' => false,
        ]);
        $admin->assignRole(RoleName::SUPER_ADMIN->value);

        return $admin;
    }

    /**
     * Capture a deterministic full-tenant snapshot hash across ALL 34 domain tables + shops row
     * for proving Shop B is 100% bit-for-bit untouched by Shop A restore/recovery.
     *
     * @return array<string, mixed>
     */
    protected function captureTenantStateDigest(int $shopId): array
    {
        $state = [
            'shop' => (array) DB::table('shops')->where('id', $shopId)->first(),
            'tables' => [],
        ];

        foreach (TenantTableTopology::restoreOrder() as $table) {
            $state['tables'][$table] = DB::table($table)
                ->where('shop_id', $shopId)
                ->orderBy('id')
                ->get()
                ->map(static fn ($row): array => (array) $row)
                ->all();
        }

        return [
            'sha256' => hash('sha256', json_encode($state, JSON_THROW_ON_ERROR)),
            'counts' => array_map('count', $state['tables']),
            'state' => $state,
        ];
    }

    /**
     * Test-only helper: delete a single operation from the separate SQLite WAL durable store
     * to simulate the authoritative Ticket 05 missing-source scenario (T-REC-05).
     */
    protected function deleteDurableOperationForTest(int $shopId, string $operationNumber): int
    {
        $pdo = new PDO('sqlite:'.$this->durableSqlitePath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $stmt = $pdo->prepare('DELETE FROM durable_cashier_operations WHERE shop_id = :shop_id AND operation_number = :op');
        $stmt->execute([
            ':shop_id' => $shopId,
            ':op' => strtoupper(trim($operationNumber)),
        ]);

        return $stmt->rowCount();
    }
}
