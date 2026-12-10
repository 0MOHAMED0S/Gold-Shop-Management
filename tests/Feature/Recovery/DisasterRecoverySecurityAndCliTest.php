<?php

namespace Tests\Feature\Recovery;

use App\Enums\PermissionName;
use App\Enums\RecoveryRunStatus;
use App\Enums\RecoveryVerdict;
use App\Enums\RoleName;
use App\Models\Invoice;
use App\Models\RecoveryDiscrepancy;
use App\Models\RecoveryRun;
use App\Models\Shop;
use App\Models\User;
use App\Services\Receipts\ReceiptDeliveryWorkerService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\CreatesRecoveryFixtures;
use Tests\Support\TruncatesDatabaseTables;
use Tests\TestCase;

class DisasterRecoverySecurityAndCliTest extends TestCase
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
     * T-REC-06 (DR-Q2, RECOVERY-010, RECOVERY-013):
     * Strict RBAC matrix (Platform Admin vs Shop Owner vs Accountant vs Manager/Cashier),
     * zero destructive HTTP restore endpoint, and cross-tenant isolation even with identical OP-500 & P1/P2.
     */
    public function test_t_rec_06_dr_q2_rbac_matrix_no_http_restore_and_cross_tenant_op_500_isolation(): void
    {
        $superAdmin = $this->createPlatformAdminUser();
        $shopA = $this->createRecoveryShopFixture('SHOP_SEC_A', 'Security Shop A', hasBranches: true);
        $shopB = $this->createRecoveryShopFixture('SHOP_SEC_B', 'Security Shop B', hasBranches: false);

        // 1. Verify ZERO destructive restore HTTP routes exist anywhere in the router!
        $restoreRoutes = collect(Route::getRoutes()->getRoutes())
            ->filter(static fn ($route): bool => str_contains(strtolower($route->uri()), 'restore'))
            ->all();
        $this->assertSame([], $restoreRoutes, 'Destructive restore MUST remain strictly CLI/service-only and never exposed over HTTP (DR-Q2).');

        // 2. Create identical OP-500 sales in BOTH Shop A and Shop B.
        Sanctum::actingAs($shopA['cashier']);
        $saleARes = $this->postJson('/api/v1/sales', ['item_codes' => ['P1'], 'payment_method' => 'cash', 'invoice_number' => 'INV-500', 'operation_number' => 'OP-500'], [
            'Idempotency-Key' => 'idem-sec-a',
            'X-Branch-Id' => (string) $shopA['branch1']->id,
        ])->assertCreated();
        $invoiceAId = (int) $saleARes->json('data.id');

        Sanctum::actingAs($shopB['cashier']);
        $saleBRes = $this->postJson('/api/v1/sales', ['item_codes' => ['P1'], 'payment_method' => 'cash', 'invoice_number' => 'INV-500', 'operation_number' => 'OP-500'], [
            'Idempotency-Key' => 'idem-sec-b',
        ])->assertCreated();
        $invoiceBId = (int) $saleBRes->json('data.id');

        app(ReceiptDeliveryWorkerService::class)->processBatch(maxJobs: 10);

        // Cross-tenant invoice isolation even with identical operation_number=OP-500!
        Sanctum::actingAs($shopA['owner']);
        $this->getJson('/api/v1/sales?operation_number=OP-500')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $invoiceAId);
        $this->getJson("/api/v1/sales/{$invoiceBId}")->assertForbidden();

        // 3. Platform Admin: permitted on /v1/admin/recovery/* & /v1/admin/shops/{shop}/recovery/*, DENIED (403) on /v1/recovery/*!
        Sanctum::actingAs($superAdmin);
        $this->getJson('/api/v1/admin/recovery/durable-store/verify')
            ->assertOk()
            ->assertJsonPath('data.healthy', true);

        $backupRes = $this->postJson("/api/v1/admin/shops/{$shopA['shop']->id}/recovery/backups", ['snapshot_id' => 'admin_snap_a'])
            ->assertCreated()
            ->assertJsonPath('data.snapshot_id', 'admin_snap_a');
        $this->assertSame((int) $shopA['shop']->id, (int) $backupRes->json('data.shop_id'));

        $this->getJson("/api/v1/admin/shops/{$shopA['shop']->id}/recovery/backups")
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $adminRunRes = $this->postJson("/api/v1/admin/shops/{$shopA['shop']->id}/recovery/runs", ['run_key' => 'admin_run_a'])
            ->assertCreated()
            ->assertJsonPath('data.status', RecoveryRunStatus::COMPLETED->value)
            ->assertJsonPath('data.verdict', RecoveryVerdict::MATCHED->value);
        $runAId = (int) $adminRunRes->json('data.id');

        $this->postJson("/api/v1/admin/shops/{$shopA['shop']->id}/recovery/reconcile")
            ->assertOk()
            ->assertJsonPath('data.matched', true);

        // Cross-shop admin guard: probing Shop A's run under Shop B's URL -> 404!
        $this->getJson("/api/v1/admin/shops/{$shopB['shop']->id}/recovery/runs/{$runAId}")->assertNotFound();

        // Platform Admin denied on tenant /v1/recovery/* routes!
        $this->getJson('/api/v1/recovery/runs')->assertForbidden();
        $this->postJson('/api/v1/recovery/runs')->assertForbidden();
        $this->postJson('/api/v1/recovery/reconcile')->assertForbidden();

        // 4. Shop Owner A: permitted on own /v1/recovery/*, DENIED (403) on /v1/admin/* and on Shop B runs!
        Sanctum::actingAs($shopB['owner']);
        $runBRes = $this->postJson('/api/v1/recovery/runs', ['run_key' => 'owner_run_b'])
            ->assertCreated()
            ->assertJsonPath('data.verdict', RecoveryVerdict::MATCHED->value);
        $runBId = (int) $runBRes->json('data.id');

        Sanctum::actingAs($shopA['owner']);
        $this->getJson('/api/v1/recovery/runs')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/recovery/runs/{$runAId}")->assertOk();
        $this->getJson("/api/v1/recovery/runs/{$runBId}")->assertForbidden();
        $this->postJson("/api/v1/recovery/runs/{$runBId}/resume")->assertForbidden();
        $this->postJson('/api/v1/recovery/runs', ['run_key' => 'owner_run_a'])
            ->assertCreated()
            ->assertJsonPath('data.verdict', RecoveryVerdict::MATCHED->value);
        $this->postJson('/api/v1/recovery/reconcile')
            ->assertOk()
            ->assertJsonPath('data.matched', true);
        // Shop Owner denied on Platform Admin routes!
        $this->postJson("/api/v1/admin/shops/{$shopA['shop']->id}/recovery/backups")->assertForbidden();
        $this->getJson('/api/v1/admin/recovery/durable-store/verify')->assertForbidden();

        // 5. Accountant A: permitted READ-ONLY reconciliation & run monitoring; DENIED (403) on execute & resume!
        Sanctum::actingAs($shopA['accountant']);
        $this->getJson('/api/v1/recovery/runs')->assertOk();
        $this->getJson("/api/v1/recovery/runs/{$runAId}")->assertOk();
        $this->getJson('/api/v1/recovery/discrepancies')->assertOk();
        $this->postJson('/api/v1/recovery/reconcile')
            ->assertOk()
            ->assertJsonPath('data.matched', true);
        $this->postJson('/api/v1/recovery/runs')->assertForbidden();
        $this->postJson("/api/v1/recovery/runs/{$runAId}/resume")->assertForbidden();
        $this->postJson("/api/v1/admin/shops/{$shopA['shop']->id}/recovery/backups")->assertForbidden();

        // 6. Cashier & Manager: DENIED (403) on ALL recovery & admin routes!
        foreach ([$shopA['cashier'], $shopA['manager']] as $deniedUser) {
            Sanctum::actingAs($deniedUser);
            $this->getJson('/api/v1/recovery/runs')->assertForbidden();
            $this->postJson('/api/v1/recovery/runs')->assertForbidden();
            $this->postJson('/api/v1/recovery/reconcile')->assertForbidden();
            $this->getJson('/api/v1/recovery/discrepancies')->assertForbidden();
            $this->getJson("/api/v1/admin/shops/{$shopA['shop']->id}/recovery/runs")->assertForbidden();
        }
    }

    /**
     * End-to-end verification of all 6 Artisan CLI commands (DR-Q1 & DR-Q2):
     * recovery:backup, recovery:durable-store-verify, recovery:durable-store-backup,
     * recovery:restore (including confirmation guard), recovery:run, and recovery:reconcile.
     */
    public function test_all_six_recovery_artisan_cli_commands_work_end_to_end(): void
    {
        $shopA = $this->createRecoveryShopFixture('SHOP_CLI', 'CLI Drill Shop', hasBranches: true);

        // 1. recovery:backup
        $buf1 = new BufferedOutput;
        $backupExit = Artisan::call('recovery:backup', [
            '--shop' => 'SHOP_CLI',
            '--snapshot' => 'cli_snap_pre',
        ], $buf1);
        $backupOut = $buf1->fetch();
        $this->assertSame(0, $backupExit, $backupOut);
        $backupJson = json_decode($backupOut, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('cli_snap_pre', $backupJson['snapshot_id']);

        // Record a live sale post-backup.
        Sanctum::actingAs($shopA['cashier']);
        $this->postJson('/api/v1/sales', ['item_codes' => ['P1'], 'payment_method' => 'cash', 'invoice_number' => 'INV-CLI-1', 'operation_number' => 'OP-CLI-1'], [
            'Idempotency-Key' => 'idem-cli-1',
            'X-Branch-Id' => (string) $shopA['branch1']->id,
        ])->assertCreated();

        // 2. recovery:durable-store-verify
        $buf2 = new BufferedOutput;
        $verifyExit = Artisan::call('recovery:durable-store-verify', ['--shop' => 'SHOP_CLI'], $buf2);
        $verifyOut = $buf2->fetch();
        $this->assertSame(0, $verifyExit, $verifyOut);
        $verifyJson = json_decode($verifyOut, true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($verifyJson['healthy']);
        $this->assertSame(1, $verifyJson['checked_operations']);

        // 3. recovery:durable-store-backup
        $buf3 = new BufferedOutput;
        $dsBackupExit = Artisan::call('recovery:durable-store-backup', ['--backup-id' => 'cli_durable_bak'], $buf3);
        $dsOut = $buf3->fetch();
        $this->assertSame(0, $dsBackupExit, $dsOut);
        $dsBackupJson = json_decode($dsOut, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('cli_durable_bak', $dsBackupJson['backup_id']);

        // 4a. recovery:restore rejects mismatched --confirm-shop-code!
        $badRestoreExit = Artisan::call('recovery:restore', [
            '--shop' => 'SHOP_CLI',
            '--snapshot' => 'cli_snap_pre',
            '--confirm-shop-code' => 'WRONG_CODE',
        ], new BufferedOutput);
        $this->assertSame(1, $badRestoreExit);

        // 4b. recovery:restore succeeds with exact confirmation!
        $buf4 = new BufferedOutput;
        $restoreExit = Artisan::call('recovery:restore', [
            '--shop' => 'SHOP_CLI',
            '--snapshot' => 'cli_snap_pre',
            '--confirm-shop-code' => 'SHOP_CLI',
        ], $buf4);
        $this->assertSame(0, $restoreExit, $buf4->fetch());
        $this->assertSame(0, Invoice::query()->where('shop_id', $shopA['shop']->id)->count());

        // 5. recovery:run executes cross-source recovery cleanly!
        $buf5 = new BufferedOutput;
        $runExit = Artisan::call('recovery:run', [
            '--shop' => 'SHOP_CLI',
            '--snapshot' => 'cli_snap_pre',
            '--run-key' => 'cli_run_1',
        ], $buf5);
        $runOut = $buf5->fetch();
        $this->assertSame(0, $runExit, $runOut);
        $runJson = json_decode($runOut, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('completed', $runJson['status']);
        $this->assertSame('matched', $runJson['verdict']);
        $this->assertSame(1, Invoice::query()->where('shop_id', $shopA['shop']->id)->count());

        // 6. recovery:reconcile passes cleanly in both JSON and text diff modes!
        $buf6 = new BufferedOutput;
        $recJsonExit = Artisan::call('recovery:reconcile', [
            '--shop' => 'SHOP_CLI',
            '--run' => (string) $runJson['recovery_run_id'],
            '--json' => true,
        ], $buf6);
        $recJsonOut = $buf6->fetch();
        $this->assertSame(0, $recJsonExit, $recJsonOut);
        $recJson = json_decode($recJsonOut, true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($recJson['matched']);

        $buf7 = new BufferedOutput;
        $recTextExit = Artisan::call('recovery:reconcile', ['--shop' => 'SHOP_CLI'], $buf7);
        $recTextOut = $buf7->fetch();
        $this->assertSame(0, $recTextExit, $recTextOut);
        $this->assertStringContainsString('verdict=matched', $recTextOut);
        $this->assertTrue(RecoveryRun::query()->where('run_key', 'cli_run_1')->exists());
    }

    /**
     * Step 4 verification: DatabaseSeeder & DevelopmentShopSeeder idempotency, exact Phase 5 RBAC permission
     * matrix across all 7 roles (Accountant strictly recovery.reconcile only), zero seeded recovery rows,
     * and Phase 5 Postman + OpenAPI hygiene checks.
     */
    public function test_seeders_recovery_permissions_and_postman_openapi_hygiene(): void
    {
        // 1. Run DatabaseSeeder twice to verify strict idempotency & zero seeded recovery artifacts.
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(2, Shop::query()->whereIn('code', ['SHOP-A', 'SHOP-B'])->count());
        $this->assertSame(0, RecoveryRun::query()->count(), 'Seeders must never pre-populate production/synthetic recovery runs.');
        $this->assertSame(0, RecoveryDiscrepancy::query()->count(), 'Seeders must never pre-populate synthetic recovery discrepancies.');

        // 2. Verify exact Phase 5 recovery permission distribution across all 7 canonical roles.
        $ownerRole = Role::findByName(RoleName::OWNER->value, 'sanctum');
        $this->assertTrue($ownerRole->hasPermissionTo(PermissionName::RECOVERY_EXECUTE->value));
        $this->assertTrue($ownerRole->hasPermissionTo(PermissionName::RECOVERY_RECONCILE->value));
        $this->assertTrue($ownerRole->hasPermissionTo(PermissionName::RECOVERY_REVIEW_DISCREPANCIES->value));

        $accountantRole = Role::findByName(RoleName::ACCOUNTANT->value, 'sanctum');
        $this->assertTrue($accountantRole->hasPermissionTo(PermissionName::RECOVERY_RECONCILE->value));
        $this->assertFalse($accountantRole->hasPermissionTo(PermissionName::RECOVERY_EXECUTE->value));
        $this->assertFalse($accountantRole->hasPermissionTo(PermissionName::RECOVERY_REVIEW_DISCREPANCIES->value));

        foreach ([
            RoleName::SUPER_ADMIN,
            RoleName::MANAGER,
            RoleName::CASHIER,
            RoleName::WORKSHOP_MANAGER,
            RoleName::WAREHOUSE_KEEPER,
        ] as $nonRecoveryRole) {
            $role = Role::findByName($nonRecoveryRole->value, 'sanctum');
            $this->assertFalse($role->hasPermissionTo(PermissionName::RECOVERY_EXECUTE->value));
            $this->assertFalse($role->hasPermissionTo(PermissionName::RECOVERY_RECONCILE->value));
            $this->assertFalse($role->hasPermissionTo(PermissionName::RECOVERY_REVIEW_DISCREPANCIES->value));
        }

        // Verify seeded Shop A & Shop B accounts resolve permissions accurately.
        $ownerA = User::query()->where('email', 'owner.a@goldshop.local')->firstOrFail();
        $accountantA = User::query()->where('email', 'accountant.a@goldshop.local')->firstOrFail();
        $this->assertTrue($ownerA->can(PermissionName::RECOVERY_EXECUTE->value));
        $this->assertTrue($ownerA->can(PermissionName::RECOVERY_REVIEW_DISCREPANCIES->value));
        $this->assertTrue($accountantA->can(PermissionName::RECOVERY_RECONCILE->value));
        $this->assertFalse($accountantA->can(PermissionName::RECOVERY_EXECUTE->value));
        $this->assertFalse($accountantA->can(PermissionName::RECOVERY_REVIEW_DISCREPANCIES->value));

        // 3. Validate Phase 5 Postman collection & environment JSON, variable hygiene, and zero hardcoded credentials.
        $collectionRaw = (string) file_get_contents(base_path('docs/postman/GoldShop_Phase5_Disaster_Recovery_API.postman_collection.json'));
        $environmentRaw = (string) file_get_contents(base_path('docs/postman/GoldShop_Phase5_Local.postman_environment.json'));

        $this->assertStringNotContainsString('Password123!', $collectionRaw, 'Postman collection must not hardcode passwords.');
        $this->assertStringNotContainsString('Password123!', $environmentRaw, 'Postman environment must not hardcode passwords.');

        $collection = json_decode($collectionRaw, true, 512, JSON_THROW_ON_ERROR);
        $environment = json_decode($environmentRaw, true, 512, JSON_THROW_ON_ERROR);

        $envKeys = array_column($environment['values'] ?? [], 'key');
        $this->assertContains('base_url', $envKeys);
        $this->assertContains('account_password', $envKeys);

        $requestCount = 0;
        $validateItems = function (array $items) use (&$validateItems, &$requestCount, $envKeys): void {
            foreach ($items as $item) {
                if (isset($item['item']) && is_array($item['item'])) {
                    $validateItems($item['item']);

                    continue;
                }

                $requestCount++;
                $rawUrl = (string) ($item['request']['url']['raw'] ?? '');
                $this->assertStringStartsWith('{{base_url}}/', $rawUrl, "Request '{$item['name']}' must use {{base_url}}.");

                $rawBody = $item['request']['body']['raw'] ?? null;
                if (is_string($rawBody) && trim($rawBody) !== '') {
                    json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
                }

                // Every {{variable}} referenced in URL, headers, or body must be defined in the matching environment!
                $serialized = json_encode($item['request'], JSON_THROW_ON_ERROR);
                if (preg_match_all('/\{\{([A-Za-z0-9_]+)\}\}/', $serialized, $matches)) {
                    foreach (array_unique($matches[1]) as $varName) {
                        $this->assertContains($varName, $envKeys, "Undefined Postman variable '{{{$varName}}}' in '{$item['name']}'.");
                    }
                }
            }
        };
        $validateItems($collection['item'] ?? []);
        $this->assertGreaterThanOrEqual(30, $requestCount);

        // 4. Verify OpenAPI JSON & YAML exact structural parity and zero destructive restore paths.
        $openApiJson = json_decode((string) file_get_contents(storage_path('api-docs/api-docs.json')), true, 512, JSON_THROW_ON_ERROR);
        $openApiYaml = Yaml::parseFile(storage_path('api-docs/api-docs.yaml'));
        $this->assertSame($openApiJson, $openApiYaml, 'OpenAPI JSON and YAML must maintain exact structural parity.');

        foreach (array_keys($openApiJson['paths'] ?? []) as $path) {
            $this->assertStringNotContainsString('restore', strtolower($path), "Destructive restore path '{$path}' must never appear in OpenAPI.");
        }
    }
}
