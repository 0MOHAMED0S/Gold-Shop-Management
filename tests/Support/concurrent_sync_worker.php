<?php

declare(strict_types=1);

use App\Contracts\Sync\SyncExecutionHook;
use App\Exceptions\DomainException;
use App\Models\PosDevice;
use App\Models\ReceiptDelivery;
use App\Models\Shop;
use App\Models\SyncOperation;
use App\Models\User;
use App\Services\Receipts\ReceiptDeliveryWorkerService;
use App\Services\Sync\NullSyncExecutionHook;
use App\Services\Sync\SyncDeviceDrainService;
use App\Services\Sync\SyncIngestionService;
use App\Services\Tenancy\OperatingContextResolver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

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
    'sync.retry_base_backoff_seconds' => 0,
    'receipts.driver' => 'fake',
    'receipts.retry_base_backoff_seconds' => 0,
]);

if (! empty($payload['fake_receipt_sqlite_path'])) {
    config()->set('receipts.fake.database_path', (string) $payload['fake_receipt_sqlite_path']);
}

if (array_key_exists('inline_drain_enabled', $payload)) {
    config()->set('sync.inline_drain_enabled', (bool) $payload['inline_drain_enabled']);
}

DB::purge('mysql');
DB::select('SELECT 1');

$actor = isset($payload['actor_id']) ? User::findOrFail((int) $payload['actor_id']) : null;
$context = null;
if ($actor !== null && in_array($action, ['sync_ingest_single', 'sync_ingest_batch', 'sync_ingest_batch_hold_after_reserve', 'sync_ingest_batch_crash_after_reserve'], true)) {
    /** @var OperatingContextResolver $resolver */
    $resolver = app(OperatingContextResolver::class);
    $branchId = isset($payload['branch_id']) ? (int) $payload['branch_id'] : null;
    $context = $resolver->resolve($actor, $branchId);
    Shop::findOrFail($context->shopId);
}

// Configure deterministic crash/zombie hooks BEFORE barrier release.
if ($action === 'sync_crash_after_claim') {
    $signalFile = isset($payload['claimed_signal_file']) ? (string) $payload['claimed_signal_file'] : null;

    app()->bind(SyncExecutionHook::class, static function () use ($signalFile): SyncExecutionHook {
        return new class($signalFile) extends NullSyncExecutionHook
        {
            public function __construct(private readonly ?string $signalFile) {}

            public function afterClaimBeforeExecution(SyncOperation $operation, PosDevice $device, string $leaseToken): void
            {
                if ($this->signalFile !== null) {
                    file_put_contents($this->signalFile, json_encode([
                        'pid' => getmypid(),
                        'operation_id' => $operation->id,
                        'lease_token' => $leaseToken,
                    ]));
                }

                // Simulate hard OS worker crash right after Claim TX #1 commits status='processing' (before TX #2 starts)!
                // Deliberately skip PHP finally/lease release by terminating immediately via _exit/exit-stdout.
                echo json_encode([
                    'ok' => true,
                    'pid' => getmypid(),
                    'action' => 'sync_crash_after_claim',
                    'crashed_after_claim' => true,
                    'operation_id' => $operation->id,
                    'lease_token' => $leaseToken,
                ]);
                // Terminate process abruptly without executing finally release block!
                if (function_exists('posix_kill')) {
                    posix_kill(getmypid(), 9);
                }
                // On Windows, simulate hard crash without lease release by terminating via dedicated exception bypass?
                // Even better: throw a sentinel error or use `die`? Wait: PHP `exit(0)` skips `finally` blocks!
                exit(0);
            }
        };
    });
}

if ($action === 'sync_zombie_worker') {
    $claimedSignalFile = (string) $payload['claimed_signal_file'];
    $resumeFile = (string) $payload['resume_file'];

    app()->bind(SyncExecutionHook::class, static function () use ($claimedSignalFile, $resumeFile): SyncExecutionHook {
        return new class($claimedSignalFile, $resumeFile) extends NullSyncExecutionHook
        {
            public function __construct(
                private readonly string $claimedSignalFile,
                private readonly string $resumeFile,
            ) {}

            public function afterClaimBeforeExecution(SyncOperation $operation, PosDevice $device, string $leaseToken): void
            {
                file_put_contents($this->claimedSignalFile, json_encode([
                    'pid' => getmypid(),
                    'operation_id' => $operation->id,
                    'lease_token' => $leaseToken,
                ]));

                $waitDeadline = microtime(true) + 30.0;
                while (! file_exists($this->resumeFile)) {
                    if (microtime(true) > $waitDeadline) {
                        break;
                    }
                    usleep(10_000);
                }
            }
        };
    });
}

if ($action === 'sync_ingest_batch_hold_after_reserve') {
    $reservedSignalFile = (string) $payload['reserved_signal_file'];
    $resumeFile = (string) $payload['resume_file'];

    app()->bind(SyncExecutionHook::class, static function () use ($reservedSignalFile, $resumeFile): SyncExecutionHook {
        return new class($reservedSignalFile, $resumeFile) extends NullSyncExecutionHook
        {
            public function __construct(
                private readonly string $reservedSignalFile,
                private readonly string $resumeFile,
            ) {}

            public function afterBatchReservationBeforePersist(int $shopId, int $deviceId, string $batchKey, string $leaseToken): void
            {
                file_put_contents($this->reservedSignalFile, json_encode([
                    'pid' => getmypid(),
                    'shop_id' => $shopId,
                    'device_id' => $deviceId,
                    'batch_key' => $batchKey,
                    'lease_token' => $leaseToken,
                ]));

                $waitDeadline = microtime(true) + 30.0;
                while (! file_exists($this->resumeFile)) {
                    if (microtime(true) > $waitDeadline) {
                        break;
                    }
                    usleep(10_000);
                }
            }
        };
    });
}

if ($action === 'sync_ingest_batch_crash_after_reserve') {
    $reservedSignalFile = isset($payload['reserved_signal_file']) ? (string) $payload['reserved_signal_file'] : null;

    app()->bind(SyncExecutionHook::class, static function () use ($reservedSignalFile): SyncExecutionHook {
        return new class($reservedSignalFile) extends NullSyncExecutionHook
        {
            public function __construct(private readonly ?string $reservedSignalFile) {}

            public function afterBatchReservationBeforePersist(int $shopId, int $deviceId, string $batchKey, string $leaseToken): void
            {
                if ($this->reservedSignalFile !== null) {
                    file_put_contents($this->reservedSignalFile, json_encode([
                        'pid' => getmypid(),
                        'batch_key' => $batchKey,
                        'lease_token' => $leaseToken,
                    ]));
                }

                echo json_encode([
                    'ok' => true,
                    'pid' => getmypid(),
                    'action' => 'sync_ingest_batch_crash_after_reserve',
                    'crashed_after_reserve' => true,
                    'batch_key' => $batchKey,
                    'lease_token' => $leaseToken,
                ]);
                exit(0);
            }
        };
    });
}

// Hit ready barrier and wait for GO signal.
file_put_contents($readyFile, '1');
$deadline = microtime(true) + 30.0;
while (! file_exists($goFile)) {
    if (microtime(true) > $deadline) {
        fwrite(STDERR, "Barrier timeout\n");
        exit(2);
    }
    usleep(5000);
}

$pid = getmypid();

try {
    if ($action === 'sync_drain' || $action === 'sync_crash_after_claim' || $action === 'sync_zombie_worker') {
        /** @var SyncDeviceDrainService $drainService */
        $drainService = app(SyncDeviceDrainService::class);
        $shopId = isset($payload['shop_id']) ? (int) $payload['shop_id'] : null;
        $deviceId = isset($payload['device_id']) ? (int) $payload['device_id'] : null;
        $maxJobs = (int) ($payload['max_jobs'] ?? 100);
        $leaseSeconds = isset($payload['lease_seconds']) ? (int) $payload['lease_seconds'] : null;

        if ($deviceId !== null && $shopId !== null && ! empty($payload['direct_device_drain'])) {
            $result = $drainService->drainDevice(
                shopId: $shopId,
                deviceId: $deviceId,
                maxOperations: $maxJobs,
                maxDurationMs: null,
                leaseSeconds: $leaseSeconds,
            );
        } else {
            $result = $drainService->drainPendingDevices(
                shopId: $shopId,
                deviceId: $deviceId,
                maxOperationsTotal: $maxJobs,
                leaseSeconds: $leaseSeconds,
            );
        }

        echo json_encode([
            'ok' => true,
            'pid' => $pid,
            'action' => $action,
            'result' => $result,
        ]);
        exit(0);
    }

    if ($action === 'sync_ingest_single') {
        /** @var SyncIngestionService $ingestionService */
        $ingestionService = app(SyncIngestionService::class);
        $res = $ingestionService->ingestSingle(
            context: $context,
            data: (array) $payload['operation'],
            actor: $actor,
            allowInlineDrain: isset($payload['allow_inline_drain']) ? (bool) $payload['allow_inline_drain'] : null,
        );

        echo json_encode([
            'ok' => true,
            'pid' => $pid,
            'action' => $action,
            'http_status' => $res['http_status'],
            'replayed' => $res['replayed'],
            'operation_id' => $res['operation']->id,
            'status' => $res['operation']->status->value,
            'error_code' => $res['operation']->error_code,
            'result_invoice_id' => $res['operation']->result_invoice_id,
            'device_last_processed_sequence' => $res['device']->last_processed_sequence,
            'drained_sequences' => $res['drained_sequences'],
        ]);
        exit(0);
    }

    if (in_array($action, ['sync_ingest_batch', 'sync_ingest_batch_hold_after_reserve', 'sync_ingest_batch_crash_after_reserve'], true)) {
        /** @var SyncIngestionService $ingestionService */
        $ingestionService = app(SyncIngestionService::class);
        $res = $ingestionService->ingestBatch(
            context: $context,
            data: (array) $payload['batch'],
            actor: $actor,
            batchIdempotencyKey: isset($payload['batch_idempotency_key']) ? (string) $payload['batch_idempotency_key'] : null,
            allowInlineDrain: isset($payload['allow_inline_drain']) ? (bool) $payload['allow_inline_drain'] : null,
        );

        echo json_encode([
            'ok' => true,
            'pid' => $pid,
            'action' => $action,
            'http_status' => 200,
            'batch_replayed' => $res['batch_replayed'],
            'device_last_processed_sequence' => $res['device']->last_processed_sequence,
            'summary' => $res['summary'],
            'results' => $res['results'],
        ]);
        exit(0);
    }

    if ($action === 'receipt_work') {
        /** @var ReceiptDeliveryWorkerService $worker */
        $worker = app(ReceiptDeliveryWorkerService::class);
        $shopId = isset($payload['shop_id']) ? (int) $payload['shop_id'] : null;
        $maxJobs = (int) ($payload['max_jobs'] ?? 50);
        $leaseSeconds = isset($payload['lease_seconds']) ? (int) $payload['lease_seconds'] : null;

        $stats = $worker->processBatch(
            shopId: $shopId,
            maxJobs: $maxJobs,
            leaseSeconds: $leaseSeconds,
        );

        echo json_encode([
            'ok' => true,
            'pid' => $pid,
            'action' => $action,
            'stats' => $stats,
        ]);
        exit(0);
    }

    if ($action === 'receipt_zombie_worker') {
        /** @var ReceiptDeliveryWorkerService $worker */
        $worker = app(ReceiptDeliveryWorkerService::class);
        $shopId = isset($payload['shop_id']) ? (int) $payload['shop_id'] : null;
        $leaseSeconds = (int) ($payload['lease_seconds'] ?? 1);
        $claimedSignalFile = (string) $payload['claimed_signal_file'];
        $resumeFile = (string) $payload['resume_file'];

        $res = $worker->processOne(
            shopId: $shopId,
            leaseSeconds: $leaseSeconds,
            afterClaimHook: static function (ReceiptDelivery $delivery, string $token) use ($claimedSignalFile, $resumeFile): void {
                file_put_contents($claimedSignalFile, json_encode([
                    'pid' => getmypid(),
                    'delivery_id' => $delivery->id,
                    'lease_token' => $token,
                ]));
                $waitDeadline = microtime(true) + 30.0;
                while (! file_exists($resumeFile)) {
                    if (microtime(true) > $waitDeadline) {
                        break;
                    }
                    usleep(10_000);
                }
            },
        );

        echo json_encode([
            'ok' => true,
            'pid' => $pid,
            'action' => $action,
            'result' => $res,
        ]);
        exit(0);
    }

    throw new InvalidArgumentException("Unknown sync concurrency worker action: {$action}");
} catch (DomainException $e) {
    echo json_encode([
        'ok' => false,
        'pid' => $pid,
        'action' => $action,
        'status' => $e->statusCode,
        'error_code' => $e->errorCode,
        'message' => $e->getMessage(),
    ]);
    exit(0);
} catch (QueryException $e) {
    echo json_encode([
        'ok' => false,
        'pid' => $pid,
        'action' => $action,
        'status' => 500,
        'error_code' => 'SQL_ERROR',
        'sql_state' => $e->getCode(),
        'message' => $e->getMessage(),
    ]);
    exit(0);
} catch (Throwable $e) {
    echo json_encode([
        'ok' => false,
        'pid' => $pid,
        'action' => $action,
        'status' => 500,
        'error_code' => 'UNEXPECTED_ERROR',
        'exception' => $e::class,
        'message' => $e->getMessage(),
    ]);
    exit(0);
}
