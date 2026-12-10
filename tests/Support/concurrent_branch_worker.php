<?php

use App\Models\Shop;
use App\Models\User;
use App\Services\Branch\BranchService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$shopId = (int) $argv[1];
$userId = (int) $argv[2];
$code = $argv[3];
$readyFile = $argv[4];
$goFile = $argv[5];

config([
    'database.default' => 'mysql',
    'database.connections.mysql.database' => env('TEST_DB_DATABASE', 'goldshopmanagementsystem_test'),
]);
DB::purge('mysql');

$shop = Shop::findOrFail($shopId);
$actor = User::findOrFail($userId);
$service = app(BranchService::class);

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
    $branch = $service->createBranch($shop, [
        'code' => $code,
        'name' => 'Concurrent Branch '.$code,
    ], $actor);
    echo json_encode(['ok' => true, 'branch_id' => $branch->id]);
    exit(0);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => $e::class]);
    exit(0);
}
