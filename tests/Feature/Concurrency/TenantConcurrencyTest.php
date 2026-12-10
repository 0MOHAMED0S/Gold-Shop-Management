<?php

namespace Tests\Feature\Concurrency;

use App\Enums\RoleName;
use App\Models\Branch;
use App\Models\Shop;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TenantConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    protected function tearDown(): void
    {
        try {
            DB::statement('SET FOREIGN_KEY_CHECKS=0');
            foreach ([
                'audit_logs',
                'branch_user',
                'personal_access_tokens',
                'model_has_roles',
                'model_has_permissions',
                'role_has_permissions',
                'roles',
                'permissions',
                'branches',
                'shop_settings',
                'users',
                'shops',
            ] as $table) {
                DB::table($table)->truncate();
            }
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
            parent::tearDown();
        }
    }

    public function test_concurrent_duplicate_branch_code_in_same_shop_commits_only_once_while_cross_shop_succeeds(): void
    {
        $shopA = Shop::factory()->branched()->create(['code' => 'CONC-A']);
        $shopB = Shop::factory()->branched()->create(['code' => 'CONC-B']);
        $actorA = User::factory()->forShop($shopA)->allBranches()->create();
        $actorA->assignRole(RoleName::OWNER->value);
        $actorB = User::factory()->forShop($shopB)->allBranches()->create();
        $actorB->assignRole(RoleName::OWNER->value);

        $barrierDir = storage_path('framework/testing/barrier_'.uniqid('', true));
        mkdir($barrierDir, 0777, true);
        $goFile = $barrierDir.'/go';

        $workerScript = base_path('tests/Support/concurrent_branch_worker.php');

        try {
            $resultsSameShop = $this->runBarrierWorkers([
                [$workerScript, (string) $shopA->id, (string) $actorA->id, 'BR-CONC', $barrierDir.'/r1', $goFile],
                [$workerScript, (string) $shopA->id, (string) $actorA->id, 'BR-CONC', $barrierDir.'/r2', $goFile],
            ], [$barrierDir.'/r1', $barrierDir.'/r2'], $goFile);

            $successes = array_filter($resultsSameShop, static fn (array $r): bool => ($r['ok'] ?? false) === true);
            $failures = array_filter($resultsSameShop, static fn (array $r): bool => ($r['ok'] ?? false) === false);

            $this->assertCount(1, $successes, 'Exactly one concurrent worker should win same-shop branch creation.');
            $this->assertCount(1, $failures, 'Second concurrent worker should fail on unique constraint.');
            $this->assertSame(1, Branch::query()->where('shop_id', $shopA->id)->where('code', 'BR-CONC')->count());

            // 2) Cross-shop simultaneous identical branch code 'BR-SHARED' across Shop A & Shop B
            $goFile2 = $barrierDir.'/go2';
            $resultsCrossShop = $this->runBarrierWorkers([
                [$workerScript, (string) $shopA->id, (string) $actorA->id, 'BR-SHARED', $barrierDir.'/r3', $goFile2],
                [$workerScript, (string) $shopB->id, (string) $actorB->id, 'BR-SHARED', $barrierDir.'/r4', $goFile2],
            ], [$barrierDir.'/r3', $barrierDir.'/r4'], $goFile2);

            $crossSuccesses = array_filter($resultsCrossShop, static fn (array $r): bool => ($r['ok'] ?? false) === true);
            $this->assertCount(2, $crossSuccesses, 'Both shops should create BR-SHARED concurrently without interference.');
            $this->assertSame(1, Branch::query()->where('shop_id', $shopA->id)->where('code', 'BR-SHARED')->count());
            $this->assertSame(1, Branch::query()->where('shop_id', $shopB->id)->where('code', 'BR-SHARED')->count());
        } finally {
            foreach (glob($barrierDir.'/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($barrierDir);
        }
    }

    public function test_concurrent_employee_codes_branch_assignments_and_is_main_toggles(): void
    {
        $shopA = Shop::factory()->branched()->create(['code' => 'CONC-EMP-A']);
        $shopB = Shop::factory()->branched()->create(['code' => 'CONC-EMP-B']);

        $actorA = User::factory()->forShop($shopA)->allBranches()->create();
        $actorA->assignRole(RoleName::OWNER->value);
        $actorB = User::factory()->forShop($shopB)->allBranches()->create();
        $actorB->assignRole(RoleName::OWNER->value);

        $branch1 = Branch::factory()->main()->create(['shop_id' => $shopA->id, 'code' => 'BR-1']);
        $branch2 = Branch::factory()->create(['shop_id' => $shopA->id, 'code' => 'BR-2', 'is_main' => false]);
        $targetEmployee = User::factory()->forShop($shopA)->create(['employee_code' => 'EMP-TARGET']);

        $barrierDir = storage_path('framework/testing/barrier_emp_'.uniqid('', true));
        mkdir($barrierDir, 0777, true);
        $workerScript = base_path('tests/Support/concurrent_employee_worker.php');

        try {
            // 1) Duplicate employee_code inside Shop A -> strictly 1 succeeds, 1 fails
            $go1 = $barrierDir.'/go1';
            $dupEmpResults = $this->runBarrierWorkers([
                [$workerScript, 'create_employee', (string) $shopA->id, (string) $actorA->id, 'EMP-CONC', $barrierDir.'/e1', $go1],
                [$workerScript, 'create_employee', (string) $shopA->id, (string) $actorA->id, 'EMP-CONC', $barrierDir.'/e2', $go1],
            ], [$barrierDir.'/e1', $barrierDir.'/e2'], $go1);

            $this->assertCount(1, array_filter($dupEmpResults, static fn (array $r): bool => ($r['ok'] ?? false) === true));
            $this->assertCount(1, array_filter($dupEmpResults, static fn (array $r): bool => ($r['ok'] ?? false) === false));
            $this->assertSame(1, User::query()->where('shop_id', $shopA->id)->where('employee_code', 'EMP-CONC')->count());

            // 2) Cross-shop identical employee_code EMP-SHARED -> both succeed
            $go2 = $barrierDir.'/go2';
            $crossEmpResults = $this->runBarrierWorkers([
                [$workerScript, 'create_employee', (string) $shopA->id, (string) $actorA->id, 'EMP-SHARED', $barrierDir.'/e3', $go2],
                [$workerScript, 'create_employee', (string) $shopB->id, (string) $actorB->id, 'EMP-SHARED', $barrierDir.'/e4', $go2],
            ], [$barrierDir.'/e3', $barrierDir.'/e4'], $go2);

            $this->assertCount(2, array_filter($crossEmpResults, static fn (array $r): bool => ($r['ok'] ?? false) === true), json_encode($crossEmpResults));
            $this->assertSame(1, User::query()->where('shop_id', $shopA->id)->where('employee_code', 'EMP-SHARED')->count());
            $this->assertSame(1, User::query()->where('shop_id', $shopB->id)->where('employee_code', 'EMP-SHARED')->count());

            // 3) Concurrent assignBranches on the same employee -> serialized cleanly with 1 active default pivot
            $go3 = $barrierDir.'/go3';
            $assignResults = $this->runBarrierWorkers([
                [$workerScript, 'assign_branches', (string) $shopA->id, (string) $actorA->id, $targetEmployee->id.':'.$branch1->id, $barrierDir.'/e5', $go3],
                [$workerScript, 'assign_branches', (string) $shopA->id, (string) $actorA->id, $targetEmployee->id.':'.$branch2->id, $barrierDir.'/e6', $go3],
            ], [$barrierDir.'/e5', $barrierDir.'/e6'], $go3);

            $this->assertCount(2, array_filter($assignResults, static fn (array $r): bool => ($r['ok'] ?? false) === true));
            $this->assertSame(1, DB::table('branch_user')->where('user_id', $targetEmployee->id)->count());
            $this->assertSame(1, DB::table('branch_user')->where('user_id', $targetEmployee->id)->where('is_default', true)->count());

            // 4) Concurrent is_main toggles across Branch 1 & Branch 2 -> serialized via Shop row lock, strictly 1 main branch remains
            $go4 = $barrierDir.'/go4';
            $mainResults = $this->runBarrierWorkers([
                [$workerScript, 'set_main_branch', (string) $shopA->id, (string) $actorA->id, (string) $branch1->id, $barrierDir.'/e7', $go4],
                [$workerScript, 'set_main_branch', (string) $shopA->id, (string) $actorA->id, (string) $branch2->id, $barrierDir.'/e8', $go4],
            ], [$barrierDir.'/e7', $barrierDir.'/e8'], $go4);

            $this->assertCount(2, array_filter($mainResults, static fn (array $r): bool => ($r['ok'] ?? false) === true));
            $this->assertSame(1, Branch::query()->where('shop_id', $shopA->id)->where('is_main', true)->count());
        } finally {
            foreach (glob($barrierDir.'/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($barrierDir);
        }
    }

    /**
     * @param  list<list<string>>  $commands
     * @param  list<string>  $readyFiles
     * @return list<array<string, mixed>>
     */
    private function runBarrierWorkers(array $commands, array $readyFiles, string $goFile): array
    {
        $procs = [];
        $pipesList = [];

        foreach ($commands as $args) {
            $cmd = implode(' ', array_map('escapeshellarg', array_merge([PHP_BINARY], $args)));
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $proc = proc_open($cmd, $descriptors, $pipes, base_path());
            $this->assertIsResource($proc);
            fclose($pipes[0]);
            $procs[] = $proc;
            $pipesList[] = $pipes;
        }

        $deadline = microtime(true) + 10.0;
        foreach ($readyFiles as $readyFile) {
            while (! file_exists($readyFile)) {
                if (microtime(true) > $deadline) {
                    $this->fail('Timed out waiting for concurrent worker barrier readiness.');
                }
                usleep(5000);
            }
        }

        file_put_contents($goFile, 'GO');

        $outputs = [];
        foreach ($procs as $i => $proc) {
            $stdout = stream_get_contents($pipesList[$i][1]);
            $stderr = stream_get_contents($pipesList[$i][2]);
            fclose($pipesList[$i][1]);
            fclose($pipesList[$i][2]);
            $exitCode = proc_close($proc);
            $this->assertSame(0, $exitCode, "Worker exited with {$exitCode}. STDERR: {$stderr}");
            $decoded = json_decode((string) $stdout, true);
            $this->assertIsArray($decoded, "Invalid worker JSON output: {$stdout} | STDERR: {$stderr}");
            $outputs[] = $decoded;
        }

        return $outputs;
    }
}
