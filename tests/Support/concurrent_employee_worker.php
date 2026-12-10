<?php

use App\Enums\RoleName;
use App\Models\Branch;
use App\Models\Shop;
use App\Models\User;
use App\Services\Branch\BranchService;
use App\Services\Branch\EmployeeAssignmentService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$mode = $argv[1]; // create_employee | assign_branches | set_main_branch
$shopId = (int) $argv[2];
$actorId = (int) $argv[3];
$targetArg = $argv[4];
$readyFile = $argv[5];
$goFile = $argv[6];

config([
    'database.default' => 'mysql',
    'database.connections.mysql.database' => env('TEST_DB_DATABASE', 'goldshopmanagementsystem_test'),
]);
DB::purge('mysql');

$shop = Shop::findOrFail($shopId);
$actor = User::findOrFail($actorId);

file_put_contents($readyFile, '1');
$deadline = microtime(true) + 10.0;
while (! file_exists($goFile)) {
    if (microtime(true) > $deadline) {
        fwrite(STDERR, "Barrier timeout\n");
        exit(2);
    }
    usleep(1000);
}

try {
    if ($mode === 'create_employee') {
        $service = app(EmployeeAssignmentService::class);
        $emp = $service->createEmployee($shop, [
            'employee_code' => $targetArg,
            'name' => 'Concurrent Employee '.$targetArg,
            'email' => 'conc_'.$shopId.'_'.bin2hex(random_bytes(8)).'@test.local',
            'password' => 'Password123!',
            'roles' => [RoleName::CASHIER->value],
        ], $actor);
        echo json_encode(['ok' => true, 'user_id' => $emp->id]);
        exit(0);
    }

    if ($mode === 'assign_branches') {
        [$targetUserId, $branchId] = array_map('intval', explode(':', $targetArg));
        $targetUser = User::findOrFail($targetUserId);
        $service = app(EmployeeAssignmentService::class);
        $updated = $service->assignBranches($targetUser, [
            ['branch_id' => $branchId, 'is_default' => true, 'is_active' => true],
        ], $actor);
        echo json_encode(['ok' => true, 'branch_ids' => $updated->branches->pluck('id')->all()]);
        exit(0);
    }

    if ($mode === 'set_main_branch') {
        $branch = Branch::findOrFail((int) $targetArg);
        $service = app(BranchService::class);
        $updated = $service->updateBranch($branch, ['is_main' => true], $actor);
        echo json_encode(['ok' => true, 'branch_id' => $updated->id]);
        exit(0);
    }

    throw new InvalidArgumentException("Unknown worker mode: {$mode}");
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => $e::class, 'message' => $e->getMessage()]);
    exit(0);
}
