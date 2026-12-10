<?php

declare(strict_types=1);

use App\Contracts\Receipts\ExternalReceiptClient;
use App\Contracts\Recovery\DurableOperationStore;
use App\Contracts\Recovery\RecoveryExecutionHook;
use App\Exceptions\DomainException;
use App\Models\RecoveryRun;
use App\Models\User;
use App\Services\Receipts\FakeExternalReceiptClient;
use App\Services\Recovery\DurableOperationReplayService;
use App\Services\Recovery\ShopRecoveryService;
use App\Services\Recovery\ShopRestoreService;
use App\Services\Recovery\SqliteDurableOperationStore;
use App\Services\Sales\SaleService;
use App\Services\Tenancy\OperatingContextResolver;
use App\Support\Recovery\DurableOperationRecord;
use App\Support\Recovery\IdRemapRegistry;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\BufferedOutput;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$action = $argv[1];
$payload = json_decode(base64_decode($argv[2], true) ?: '{}', true);
$readyFile = $argv[3];
$goFile = $argv[4];

config([
    'database.default' => 'mysql',
    'database.connections.mysql.database' => env('TEST_DB_DATABASE', 'goldshopmanagementsystem_test'),
    'recovery.durable.capture_enabled' => true,
    'recovery.durable.sqlite_path' => (string) ($payload['durable_sqlite_path'] ?? storage_path('app/recovery-durable/test.sqlite')),
    'recovery.backups.path' => (string) ($payload['backups_path'] ?? storage_path('app/recovery-backups')),
    'recovery.lease_seconds' => (int) ($payload['lease_seconds'] ?? 60),
    'receipts.driver' => 'fake',
    'receipts.fake.database_path' => (string) ($payload['receipt_sqlite_path'] ?? storage_path('app/external-receipt-service/test.sqlite')),
    'receipts.retry_base_backoff_seconds' => 0,
]);
DB::purge('mysql');

app()->bind(
    DurableOperationStore::class,
    static fn (): DurableOperationStore => new SqliteDurableOperationStore((string) config('recovery.durable.sqlite_path'))
);
app()->bind(
    ExternalReceiptClient::class,
    static fn (): ExternalReceiptClient => new FakeExternalReceiptClient((string) config('receipts.fake.database_path'))
);

// Pre-warm independent OS InnoDB connection before barrier.
DB::select('SELECT 1');

file_put_contents($readyFile, (string) getmypid());
$deadline = microtime(true) + 30.0;
while (! file_exists($goFile)) {
    if (microtime(true) > $deadline) {
        fwrite(STDERR, "Barrier timeout\n");
        exit(2);
    }
    usleep(1000);
}

$startedAt = microtime(true);

try {
    if ($action === 'shop_b_continuous_sales') {
        $waitForSignalFile = isset($payload['wait_for_signal_file']) ? (string) $payload['wait_for_signal_file'] : null;
        if ($waitForSignalFile !== null && $waitForSignalFile !== '') {
            $waitDeadline = microtime(true) + 20.0;
            while (! file_exists($waitForSignalFile)) {
                if (microtime(true) > $waitDeadline) {
                    throw new RuntimeException("Timed out waiting for overlap signal file: {$waitForSignalFile}");
                }
                usleep(2000);
            }
        }

        /** @var User $actor */
        $actor = User::query()->findOrFail((int) $payload['actor_id']);
        /** @var OperatingContextResolver $resolver */
        $resolver = app(OperatingContextResolver::class);
        $context = $resolver->resolve($actor, isset($payload['branch_id']) ? (int) $payload['branch_id'] : null);

        /** @var SaleService $saleService */
        $saleService = app(SaleService::class);
        $sales = (array) ($payload['sales'] ?? []);
        $results = [];

        foreach ($sales as $saleData) {
            $invoice = $saleService->createSale($context, (array) $saleData, $actor);
            $results[] = [
                'invoice_id' => (int) $invoice->id,
                'invoice_number' => (string) $invoice->invoice_number,
                'operation_number' => (string) $invoice->operation_number,
                'total_piasters' => (int) $invoice->total_piasters,
            ];
        }

        if (! empty($payload['done_signal_file'])) {
            file_put_contents((string) $payload['done_signal_file'], (string) microtime(true));
        }

        echo json_encode([
            'pid' => getmypid(),
            'action' => $action,
            'status' => 'ok',
            'sales_committed' => count($results),
            'invoices' => $results,
            'elapsed_ms' => round((microtime(true) - $startedAt) * 1000, 2),
        ], JSON_THROW_ON_ERROR);
        exit(0);
    }

    if ($action === 'shop_a_restore_with_overlap') {
        /** @var ShopRestoreService $restoreService */
        $restoreService = app(ShopRestoreService::class);
        $signalFile = isset($payload['signal_mid_file']) ? (string) $payload['signal_mid_file'] : null;
        $waitDoneFile = isset($payload['wait_done_file']) ? (string) $payload['wait_done_file'] : null;
        $signaled = false;

        $result = $restoreService->restore(
            shopId: (int) $payload['shop_id'],
            snapshotId: (string) $payload['snapshot_id'],
            confirmShopCode: (string) $payload['confirm_shop_code'],
            restoreKey: isset($payload['restore_key']) ? (string) $payload['restore_key'] : null,
            stepHook: static function (string $phase, string $table) use ($signalFile, $waitDoneFile, &$signaled): void {
                if (! $signaled && $phase === 'after_cleanup_table' && $table === 'invoices') {
                    $signaled = true;
                    if ($signalFile !== null && $signalFile !== '') {
                        file_put_contents($signalFile, (string) microtime(true));
                    }
                    if ($waitDoneFile !== null && $waitDoneFile !== '') {
                        $dl = microtime(true) + 20.0;
                        while (! file_exists($waitDoneFile) && microtime(true) < $dl) {
                            usleep(2000);
                        }
                    }
                }
            },
        );

        echo json_encode([
            'pid' => getmypid(),
            'action' => $action,
            'status' => 'ok',
            'signaled_overlap' => $signaled,
            'result' => $result,
            'elapsed_ms' => round((microtime(true) - $startedAt) * 1000, 2),
        ], JSON_THROW_ON_ERROR);
        exit(0);
    }

    if ($action === 'shop_a_recovery_trigger') {
        /** @var ShopRecoveryService $recoveryService */
        $recoveryService = app(ShopRecoveryService::class);
        $signalMidFile = isset($payload['signal_mid_file']) ? (string) $payload['signal_mid_file'] : null;
        $waitDoneFile = isset($payload['wait_done_file']) ? (string) $payload['wait_done_file'] : null;
        $holdMs = (int) ($payload['hold_mid_ms'] ?? 0);

        $hook = new class($signalMidFile, $waitDoneFile, $holdMs) implements RecoveryExecutionHook
        {
            private bool $signaled = false;

            public function __construct(
                private readonly ?string $signalMidFile,
                private readonly ?string $waitDoneFile,
                private readonly int $holdMs,
            ) {}

            public function beforeReplayOperation(RecoveryRun $run, DurableOperationRecord $operation): void {}

            public function afterReplayOperation(RecoveryRun $run, DurableOperationRecord $operation): void
            {
                if (! $this->signaled) {
                    $this->signaled = true;
                    if ($this->signalMidFile !== null && $this->signalMidFile !== '') {
                        file_put_contents($this->signalMidFile, (string) microtime(true));
                    }
                    if ($this->holdMs > 0) {
                        usleep($this->holdMs * 1000);
                    }
                    if ($this->waitDoneFile !== null && $this->waitDoneFile !== '') {
                        $dl = microtime(true) + 20.0;
                        while (! file_exists($this->waitDoneFile) && microtime(true) < $dl) {
                            usleep(2000);
                        }
                    }
                }
            }

            public function afterReceiptReconciliationBeforePendingDelivery(RecoveryRun $run): void {}

            public function beforeClosePeriod(RecoveryRun $run, int $periodNumber): void {}
        };

        $run = $recoveryService->execute(
            shopId: (int) $payload['shop_id'],
            backupSnapshotId: isset($payload['backup_snapshot_id']) ? (string) $payload['backup_snapshot_id'] : null,
            runKey: isset($payload['run_key']) ? (string) $payload['run_key'] : null,
            hook: $hook,
        );

        echo json_encode([
            'pid' => getmypid(),
            'action' => $action,
            'status' => 'ok',
            'recovery_run_id' => (int) $run->id,
            'run_status' => $run->status->value,
            'verdict' => $run->verdict->value,
            'elapsed_ms' => round((microtime(true) - $startedAt) * 1000, 2),
        ], JSON_THROW_ON_ERROR);
        exit(0);
    }

    if ($action === 'concurrent_operation_number_sale') {
        /** @var User $actor */
        $actor = User::query()->findOrFail((int) $payload['actor_id']);
        /** @var OperatingContextResolver $resolver */
        $resolver = app(OperatingContextResolver::class);
        $context = $resolver->resolve($actor, isset($payload['branch_id']) ? (int) $payload['branch_id'] : null);
        /** @var SaleService $saleService */
        $saleService = app(SaleService::class);

        $invoice = $saleService->createSale($context, (array) $payload['sale'], $actor);

        echo json_encode([
            'pid' => getmypid(),
            'action' => $action,
            'status' => 'ok',
            'shop_id' => (int) $invoice->shop_id,
            'invoice_id' => (int) $invoice->id,
            'invoice_number' => (string) $invoice->invoice_number,
            'operation_number' => (string) $invoice->operation_number,
            'elapsed_ms' => round((microtime(true) - $startedAt) * 1000, 2),
        ], JSON_THROW_ON_ERROR);
        exit(0);
    }

    if ($action === 'f_p5_04_restore_stale_worker') {
        /** @var ShopRestoreService $restoreService */
        $restoreService = app(ShopRestoreService::class);
        $pausedSignalFile = (string) $payload['paused_signal_file'];
        $waitTakeoverDoneFile = (string) $payload['wait_takeover_done_file'];
        $pauseAfterTable = (string) ($payload['pause_after_table'] ?? 'gold_items');
        $paused = false;

        $result = $restoreService->restore(
            shopId: (int) $payload['shop_id'],
            snapshotId: (string) $payload['snapshot_id'],
            confirmShopCode: (string) $payload['confirm_shop_code'],
            restoreKey: (string) $payload['restore_key'],
            stepHook: static function (string $phase, string $table) use ($pausedSignalFile, $waitTakeoverDoneFile, $pauseAfterTable, &$paused): void {
                if (! $paused && $phase === 'after_restore_table' && $table === $pauseAfterTable) {
                    $paused = true;
                    file_put_contents($pausedSignalFile, (string) microtime(true));

                    $dl = microtime(true) + 25.0;
                    while (! file_exists($waitTakeoverDoneFile) && microtime(true) < $dl) {
                        usleep(10000);
                    }
                }
            },
        );

        echo json_encode([
            'pid' => getmypid(),
            'action' => $action,
            'status' => 'ok',
            'paused' => $paused,
            'result' => $result,
            'elapsed_ms' => round((microtime(true) - $startedAt) * 1000, 2),
        ], JSON_THROW_ON_ERROR);
        exit(0);
    }

    if ($action === 'f_p5_04_restore_takeover_worker') {
        $pausedSignalFile = (string) $payload['wait_paused_signal_file'];
        $doneSignalFile = (string) $payload['done_signal_file'];
        $shopId = (int) $payload['shop_id'];
        $restoreKey = (string) $payload['restore_key'];
        $runKey = 'restore:'.$restoreKey;

        $dl = microtime(true) + 25.0;
        while (! file_exists($pausedSignalFile) && microtime(true) < $dl) {
            usleep(5000);
        }
        if (! file_exists($pausedSignalFile)) {
            throw new RuntimeException('Timed out waiting for worker 1 restore pause signal.');
        }

        /** @var ShopRestoreService $restoreService */
        $restoreService = app(ShopRestoreService::class);

        // Attempt 1 while Worker 1 lease is still unexpired -> MUST fail with 409 RECOVERY_ALREADY_IN_PROGRESS.
        $activeAttempt = ['status' => 'unexpected_success'];
        try {
            $restoreService->restore(
                shopId: $shopId,
                snapshotId: (string) $payload['snapshot_id'],
                confirmShopCode: (string) $payload['confirm_shop_code'],
                restoreKey: $restoreKey,
            );
        } catch (DomainException $e) {
            $activeAttempt = [
                'status' => 'domain_exception',
                'error_code' => $e->errorCode,
                'http_status' => $e->statusCode,
            ];
        }

        // Wait deterministically until Worker 1's real wall-clock lease expires.
        $origLeaseToken = null;
        $expireDeadline = microtime(true) + 15.0;
        while (microtime(true) < $expireDeadline) {
            $runRow = RecoveryRun::query()
                ->where('shop_id', $shopId)
                ->where('run_key', $runKey)
                ->first();
            if ($runRow !== null) {
                $origLeaseToken ??= $runRow->lease_token;
                if ($runRow->leased_until !== null && now()->gt($runRow->leased_until)) {
                    usleep(150000);
                    break;
                }
            }
            usleep(50000);
        }

        // Attempt 2 after real lease expiry -> MUST reclaim with new lease_token and complete cleanly!
        $takeoverLeaseToken = null;
        $result = $restoreService->restore(
            shopId: $shopId,
            snapshotId: (string) $payload['snapshot_id'],
            confirmShopCode: (string) $payload['confirm_shop_code'],
            restoreKey: $restoreKey,
            stepHook: static function (string $phase, string $table, RecoveryRun $activeRun) use (&$takeoverLeaseToken): void {
                if ($takeoverLeaseToken === null && $activeRun->lease_token !== null) {
                    $takeoverLeaseToken = (string) $activeRun->lease_token;
                }
            },
        );

        file_put_contents($doneSignalFile, (string) microtime(true));

        echo json_encode([
            'pid' => getmypid(),
            'action' => $action,
            'status' => 'ok',
            'active_attempt' => $activeAttempt,
            'original_lease_token' => $origLeaseToken,
            'takeover_lease_token' => $takeoverLeaseToken,
            'result' => $result,
            'elapsed_ms' => round((microtime(true) - $startedAt) * 1000, 2),
        ], JSON_THROW_ON_ERROR);
        exit(0);
    }

    if ($action === 'f_p5_04_close_period_stale_worker') {
        $shopId = (int) $payload['shop_id'];
        $runId = (int) $payload['recovery_run_id'];
        $leaseToken = (string) $payload['lease_token'];
        $actorId = (int) $payload['actor_id'];
        $pausedSignalFile = (string) $payload['paused_signal_file'];
        $waitTakeoverDoneFile = (string) $payload['wait_takeover_done_file'];

        /** @var RecoveryRun $run */
        $run = RecoveryRun::query()->where('shop_id', $shopId)->findOrFail($runId);
        /** @var User $actor */
        $actor = User::query()->findOrFail($actorId);
        /** @var DurableOperationStore $store */
        $store = app(DurableOperationStore::class);
        /** @var DurableOperationReplayService $replayService */
        $replayService = app(DurableOperationReplayService::class);

        $ops = $store->listOperationsForShop($shopId);
        $closings = $store->listDailyClosingsForShop($shopId);
        $idMap = IdRemapRegistry::fromCheckpoint($run->decodedCheckpoint());

        // Step 1: Replay sale operation right after barrier so leased_until is freshly set to now() + lease_seconds.
        foreach ($ops as $entry) {
            $replayService->replayOperation(
                run: $run->fresh(),
                leaseToken: $leaseToken,
                operation: $entry['record'],
                idMap: $idMap,
                recoveryActor: $actor,
            );
        }

        // Step 2: Enter replayDailyClosing() (pre-flight lease check & semantic parity check pass),
        // then pause RIGHT BEFORE BusinessPeriodService::closePeriod() until Worker 2 reclaims & completes!
        $result = $replayService->replayDailyClosing(
            run: $run->fresh(),
            leaseToken: $leaseToken,
            closingRecord: $closings[0]['record'],
            idMap: $idMap,
            hasBlockingDiscrepancies: false,
            recoveryActor: $actor,
            beforeClosePeriodHook: static function () use ($pausedSignalFile, $waitTakeoverDoneFile): void {
                file_put_contents($pausedSignalFile, (string) microtime(true));

                $dl = microtime(true) + 25.0;
                while (! file_exists($waitTakeoverDoneFile) && microtime(true) < $dl) {
                    usleep(10000);
                }
            },
        );

        echo json_encode([
            'pid' => getmypid(),
            'action' => $action,
            'status' => 'ok',
            'result' => $result,
            'elapsed_ms' => round((microtime(true) - $startedAt) * 1000, 2),
        ], JSON_THROW_ON_ERROR);
        exit(0);
    }

    if ($action === 'f_p5_04_close_period_takeover_worker') {
        $shopId = (int) $payload['shop_id'];
        $runId = (int) $payload['recovery_run_id'];
        $actorId = (int) $payload['actor_id'];
        $pausedSignalFile = (string) $payload['wait_paused_signal_file'];
        $doneSignalFile = (string) $payload['done_signal_file'];

        $dl = microtime(true) + 25.0;
        while (! file_exists($pausedSignalFile) && microtime(true) < $dl) {
            usleep(5000);
        }
        if (! file_exists($pausedSignalFile)) {
            throw new RuntimeException('Timed out waiting for worker 1 beforeClosePeriod pause signal.');
        }

        /** @var RecoveryRun $run */
        $run = RecoveryRun::query()->where('shop_id', $shopId)->findOrFail($runId);
        /** @var User $actor */
        $actor = User::query()->findOrFail($actorId);
        /** @var ShopRecoveryService $recoveryService */
        $recoveryService = app(ShopRecoveryService::class);

        // Attempt 1 while Worker 1 lease is still unexpired -> MUST fail with 409 RECOVERY_ALREADY_IN_PROGRESS.
        $activeAttempt = ['status' => 'unexpected_success'];
        try {
            $recoveryService->resume($run->fresh(), $actor);
        } catch (DomainException $e) {
            $activeAttempt = [
                'status' => 'domain_exception',
                'error_code' => $e->errorCode,
                'http_status' => $e->statusCode,
            ];
        }

        // Wait deterministically until Worker 1's real wall-clock lease expires.
        $expireDeadline = microtime(true) + 15.0;
        while (microtime(true) < $expireDeadline) {
            $freshRun = RecoveryRun::query()->where('shop_id', $shopId)->findOrFail($runId);
            if ($freshRun->leased_until !== null && now()->gt($freshRun->leased_until)) {
                usleep(150000);
                break;
            }
            usleep(50000);
        }

        // Attempt 2 after real lease expiry -> MUST reclaim lease, close period, and complete cleanly!
        $completedRun = $recoveryService->resume($run->fresh(), $actor);
        file_put_contents($doneSignalFile, (string) microtime(true));

        echo json_encode([
            'pid' => getmypid(),
            'action' => $action,
            'status' => 'ok',
            'active_attempt' => $activeAttempt,
            'run_status' => $completedRun->status->value,
            'verdict' => $completedRun->verdict->value,
            'elapsed_ms' => round((microtime(true) - $startedAt) * 1000, 2),
        ], JSON_THROW_ON_ERROR);
        exit(0);
    }

    if ($action === 'backfill_cli') {
        $waitForFile = isset($payload['wait_for_signal_file']) ? (string) $payload['wait_for_signal_file'] : '';
        if ($waitForFile !== '') {
            $waitDeadline = microtime(true) + 20.0;
            while (! file_exists($waitForFile)) {
                if (microtime(true) > $waitDeadline) {
                    throw new RuntimeException("Timed out waiting for signal file: {$waitForFile}");
                }
                usleep(2000);
            }
        }

        $hmacKey = isset($payload['hmac_key']) && is_string($payload['hmac_key']) && $payload['hmac_key'] !== ''
            ? $payload['hmac_key']
            : null;
        if ($hmacKey !== null) {
            config(['recovery.durable.hmac_key' => $hmacKey]);
            app()->bind(
                DurableOperationStore::class,
                static fn (): DurableOperationStore => new SqliteDurableOperationStore(
                    (string) config('recovery.durable.sqlite_path'),
                    null,
                    $hmacKey
                )
            );
        }

        $args = is_array($payload['artisan_args'] ?? null) ? $payload['artisan_args'] : [];
        $buf = new BufferedOutput;
        $exitCode = Artisan::call('recovery:backfill', $args, $buf);
        $rawOut = trim($buf->fetch());
        $decoded = json_decode($rawOut, true);

        echo json_encode([
            'pid' => getmypid(),
            'action' => $action,
            'status' => 'ok',
            'exit_code' => $exitCode,
            'report' => is_array($decoded) ? $decoded : null,
            'raw_output' => is_array($decoded) ? null : $rawOut,
            'elapsed_ms' => round((microtime(true) - $startedAt) * 1000, 2),
        ], JSON_THROW_ON_ERROR);
        exit(0);
    }

    if ($action === 'hold_backfill_advisory_lock') {
        $lockName = (string) $payload['lock_name'];
        $lockedSignalFile = (string) $payload['locked_signal_file'];
        $releaseSignalFile = (string) $payload['release_signal_file'];

        $row = DB::selectOne('SELECT GET_LOCK(?, 5) AS acquired', [$lockName]);
        $acquired = (int) ($row?->acquired ?? 0) === 1;
        if (! $acquired) {
            throw new RuntimeException("Failed to acquire advisory lock '{$lockName}'.");
        }

        try {
            file_put_contents($lockedSignalFile, (string) getmypid());
            $releaseDeadline = microtime(true) + 25.0;
            while (! file_exists($releaseSignalFile)) {
                if (microtime(true) > $releaseDeadline) {
                    break;
                }
                usleep(5000);
            }
        } finally {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName]);
        }

        echo json_encode([
            'pid' => getmypid(),
            'action' => $action,
            'status' => 'ok',
            'lock_name' => $lockName,
            'acquired' => $acquired,
            'elapsed_ms' => round((microtime(true) - $startedAt) * 1000, 2),
        ], JSON_THROW_ON_ERROR);
        exit(0);
    }

    throw new InvalidArgumentException("Unknown recovery worker action: {$action}");
} catch (DomainException $e) {
    echo json_encode([
        'pid' => getmypid(),
        'action' => $action,
        'status' => 'domain_exception',
        'error_code' => $e->errorCode,
        'http_status' => $e->statusCode,
        'message' => $e->getMessage(),
        'elapsed_ms' => round((microtime(true) - $startedAt) * 1000, 2),
    ], JSON_THROW_ON_ERROR);
    exit(0);
} catch (QueryException $e) {
    echo json_encode([
        'pid' => getmypid(),
        'action' => $action,
        'status' => 'query_exception',
        'sql_state' => $e->getCode(),
        'message' => $e->getMessage(),
        'elapsed_ms' => round((microtime(true) - $startedAt) * 1000, 2),
    ], JSON_THROW_ON_ERROR);
    exit(0);
} catch (Throwable $e) {
    echo json_encode([
        'pid' => getmypid(),
        'action' => $action,
        'status' => 'error',
        'exception' => $e::class,
        'message' => $e->getMessage(),
        'elapsed_ms' => round((microtime(true) - $startedAt) * 1000, 2),
    ], JSON_THROW_ON_ERROR);
    exit(0);
}
