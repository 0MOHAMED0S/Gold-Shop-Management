<?php

declare(strict_types=1);

use App\Enums\PaymentMethod;
use App\Exceptions\DomainException;
use App\Models\BranchTransfer;
use App\Models\Invoice;
use App\Models\Shop;
use App\Models\Treasury;
use App\Models\TreasuryMovement;
use App\Models\User;
use App\Services\Branch\EmployeeAssignmentService;
use App\Services\Idempotency\IdempotencyService;
use App\Services\Inventory\BranchTransferService;
use App\Services\Sales\SaleService;
use App\Services\Tenancy\OperatingContextResolver;
use App\Services\Treasury\TreasuryMovementRecorder;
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
]);
DB::purge('mysql');

if (! empty($payload['hold_in_tx_ms']) || ! empty($payload['signal_in_tx_file'])) {
    $holdMs = (int) ($payload['hold_in_tx_ms'] ?? 0);
    $signalFile = isset($payload['signal_in_tx_file']) ? (string) $payload['signal_in_tx_file'] : null;

    app()->bind(TreasuryMovementRecorder::class, static function () use ($holdMs, $signalFile): TreasuryMovementRecorder {
        return new class($holdMs, $signalFile) extends TreasuryMovementRecorder
        {
            public function __construct(
                private readonly int $holdMs,
                private readonly ?string $signalFile,
            ) {}

            public function recordSaleInflow(
                Treasury $lockedTreasury,
                Invoice $invoice,
                User $actor,
                array $metadata = [],
            ): TreasuryMovement {
                $movement = parent::recordSaleInflow($lockedTreasury, $invoice, $actor, $metadata);

                if ($this->signalFile !== null) {
                    file_put_contents($this->signalFile, (string) microtime(true));
                }

                if ($this->holdMs > 0) {
                    usleep($this->holdMs * 1000);
                }

                return $movement;
            }
        };
    });
}

// Pre-warm DB connection before hitting the barrier for maximum lock overlap.
DB::select('SELECT 1');

$actor = isset($payload['actor_id']) ? User::findOrFail((int) $payload['actor_id']) : null;
$context = null;
if ($actor !== null && in_array($action, ['idempotent_sale', 'standalone_sale', 'transfer_create'], true)) {
    /** @var OperatingContextResolver $resolver */
    $resolver = app(OperatingContextResolver::class);
    $branchId = isset($payload['branch_id']) ? (int) $payload['branch_id'] : null;
    $context = $resolver->resolve($actor, $branchId);
    Shop::findOrFail($context->shopId);
}

file_put_contents($readyFile, '1');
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
    if ($action === 'idempotent_sale') {
        /** @var IdempotencyService $idempotency */
        $idempotency = app(IdempotencyService::class);
        /** @var SaleService $saleService */
        $saleService = app(SaleService::class);

        $saleData = (array) $payload['sale'];
        $canonicalItemCodes = isset($saleData['item_codes'])
            ? array_values(array_map(static fn (string $c): string => strtoupper(trim($c)), $saleData['item_codes']))
            : [];
        sort($canonicalItemCodes, SORT_STRING);

        $canonicalItemIds = isset($saleData['item_ids'])
            ? array_values(array_map('intval', $saleData['item_ids']))
            : [];
        sort($canonicalItemIds, SORT_NUMERIC);

        $canonicalPayload = [
            'branch_id' => $context->branchId,
            'item_codes' => $canonicalItemCodes,
            'item_ids' => $canonicalItemIds,
            'payment_method' => $saleData['payment_method'] ?? PaymentMethod::CASH->value,
            'invoice_number' => $saleData['invoice_number'] ?? null,
            'customer_name' => $saleData['customer_name'] ?? null,
            'customer_phone' => $saleData['customer_phone'] ?? null,
            'notes' => $saleData['notes'] ?? null,
        ];

        $result = $idempotency->execute(
            shopId: $context->shopId,
            operationType: 'sales.invoice.create',
            idempotencyKey: (string) $payload['idempotency_key'],
            canonicalPayload: $canonicalPayload,
            operation: static function () use ($saleService, $context, $saleData, $actor): array {
                $invoice = $saleService->createSale($context, $saleData, $actor);

                return [
                    'status' => 201,
                    'resource' => $invoice,
                    'body' => [
                        'id' => $invoice->id,
                        'invoice_number' => $invoice->invoice_number,
                        'shop_id' => $invoice->shop_id,
                        'branch_id' => $invoice->branch_id,
                        'treasury_id' => $invoice->treasury_id,
                        'total_piasters' => $invoice->total_piasters,
                        'item_codes' => $invoice->items->pluck('item_code')->values()->all(),
                    ],
                ];
            }
        );

        echo json_encode([
            'ok' => true,
            'pid' => getmypid(),
            'started_at' => $startedAt,
            'finished_at' => microtime(true),
            'result' => $result,
        ], JSON_THROW_ON_ERROR);
    } elseif ($action === 'standalone_sale') {
        /** @var SaleService $saleService */
        $saleService = app(SaleService::class);
        $invoice = $saleService->createSale($context, (array) $payload['sale'], $actor);

        echo json_encode([
            'ok' => true,
            'pid' => getmypid(),
            'started_at' => $startedAt,
            'finished_at' => microtime(true),
            'result' => [
                'status' => 201,
                'body' => [
                    'id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'total_piasters' => $invoice->total_piasters,
                ],
            ],
        ], JSON_THROW_ON_ERROR);
    } elseif ($action === 'transfer_create') {
        /** @var IdempotencyService $idempotency */
        $idempotency = app(IdempotencyService::class);
        /** @var BranchTransferService $transferService */
        $transferService = app(BranchTransferService::class);

        $transferData = (array) $payload['transfer'];
        $ids = array_values(array_map('intval', $transferData['item_ids']));
        sort($ids, SORT_NUMERIC);

        $result = $idempotency->execute(
            shopId: $context->shopId,
            operationType: 'inventory.transfer.create',
            idempotencyKey: (string) $payload['idempotency_key'],
            canonicalPayload: [
                'from_branch_id' => $context->branchId,
                'transfer_number' => $transferData['transfer_number'],
                'to_branch_id' => (int) $transferData['to_branch_id'],
                'item_ids' => $ids,
                'notes' => null,
            ],
            operation: static function () use ($transferService, $context, $transferData, $actor): array {
                /** @var BranchTransfer $transfer */
                $transfer = $transferService->createTransfer($context, $transferData, $actor);

                return [
                    'status' => 201,
                    'resource' => $transfer,
                    'body' => ['id' => $transfer->id, 'transfer_number' => $transfer->transfer_number],
                ];
            }
        );

        echo json_encode([
            'ok' => true,
            'pid' => getmypid(),
            'started_at' => $startedAt,
            'finished_at' => microtime(true),
            'result' => $result,
        ], JSON_THROW_ON_ERROR);
    } elseif ($action === 'hold_shop_and_deactivate_actor') {
        $shopId = (int) $payload['shop_id'];
        $targetUser = User::findOrFail((int) $payload['target_user_id']);
        $owner = User::findOrFail((int) $payload['owner_id']);
        $lockedFile = (string) $payload['locked_shop_file'];
        $holdMs = (int) ($payload['hold_ms'] ?? 250);

        /** @var EmployeeAssignmentService $assignmentService */
        $assignmentService = app(EmployeeAssignmentService::class);

        DB::transaction(static function () use ($shopId, $targetUser, $owner, $lockedFile, $holdMs, $assignmentService): void {
            Shop::query()->lockForUpdate()->findOrFail($shopId);
            file_put_contents($lockedFile, (string) microtime(true));
            usleep($holdMs * 1000);
            $assignmentService->updateEmployee($targetUser, ['is_active' => false], $owner);
        });

        echo json_encode([
            'ok' => true,
            'pid' => getmypid(),
            'action' => 'deactivated',
        ], JSON_THROW_ON_ERROR);
    } elseif ($action === 'hold_shop_and_revoke_branch') {
        $shopId = (int) $payload['shop_id'];
        $targetUser = User::findOrFail((int) $payload['target_user_id']);
        $owner = User::findOrFail((int) $payload['owner_id']);
        $lockedFile = (string) $payload['locked_shop_file'];
        $holdMs = (int) ($payload['hold_ms'] ?? 250);
        $replacementBranches = (array) ($payload['replacement_branches'] ?? []);

        /** @var EmployeeAssignmentService $assignmentService */
        $assignmentService = app(EmployeeAssignmentService::class);

        DB::transaction(static function () use ($shopId, $targetUser, $owner, $lockedFile, $holdMs, $replacementBranches, $assignmentService): void {
            Shop::query()->lockForUpdate()->findOrFail($shopId);
            file_put_contents($lockedFile, (string) microtime(true));
            usleep($holdMs * 1000);
            $assignmentService->assignBranches($targetUser, $replacementBranches, $owner);
        });

        echo json_encode([
            'ok' => true,
            'pid' => getmypid(),
            'action' => 'branch_revoked',
        ], JSON_THROW_ON_ERROR);
    } elseif ($action === 'raw_deadlock_provoker') {
        // Locks gold_items FIRST (with heavy undo weight so InnoDB chooses the competing Sale tx as victim!)
        // and then requests shops FOR UPDATE to provoke a real MariaDB 1213 deadlock.
        $shopId = (int) $payload['shop_id'];
        $itemId = (int) $payload['gold_item_id'];
        $dummyIds = (array) ($payload['dummy_item_ids'] ?? []);
        $lockedItemFile = (string) $payload['locked_item_file'];
        $proceedToShopFile = (string) $payload['proceed_to_shop_file'];

        $pdo = DB::connection('mysql')->getPdo();
        $pdo->beginTransaction();

        foreach ($dummyIds as $did) {
            $u = $pdo->prepare('UPDATE gold_items SET name = CONCAT(name, "") WHERE id = ?');
            $u->execute([(int) $did]);
        }

        $stmt = $pdo->prepare('SELECT id FROM gold_items WHERE id = ? FOR UPDATE');
        $stmt->execute([$itemId]);
        $stmt->fetch();

        file_put_contents($lockedItemFile, (string) microtime(true));

        $waitDeadline = microtime(true) + 15.0;
        while (! file_exists($proceedToShopFile)) {
            if (microtime(true) > $waitDeadline) {
                $pdo->rollBack();
                throw new RuntimeException('Timed out waiting for proceed_to_shop_file');
            }
            usleep(2000);
        }

        $stmt2 = $pdo->prepare('SELECT id FROM shops WHERE id = ? FOR UPDATE');
        $stmt2->execute([$shopId]);
        $stmt2->fetch();

        // Release locks cleanly so the deadlock victim's Laravel retry attempt commits cleanly.
        usleep(50_000);
        $pdo->rollBack();

        echo json_encode([
            'ok' => true,
            'pid' => getmypid(),
            'role' => 'provoker_survived',
        ], JSON_THROW_ON_ERROR);
    } else {
        throw new InvalidArgumentException("Unknown sales worker action: {$action}");
    }
} catch (DomainException $e) {
    echo json_encode([
        'ok' => false,
        'pid' => getmypid(),
        'started_at' => $startedAt,
        'finished_at' => microtime(true),
        'error_code' => $e->errorCode,
        'status' => $e->statusCode,
        'message' => $e->getMessage(),
    ], JSON_THROW_ON_ERROR);
} catch (QueryException $e) {
    echo json_encode([
        'ok' => false,
        'pid' => getmypid(),
        'started_at' => $startedAt,
        'finished_at' => microtime(true),
        'error_code' => (string) $e->getCode(),
        'sqlstate' => $e->errorInfo[0] ?? null,
        'driver_code' => $e->errorInfo[1] ?? null,
        'status' => 500,
        'exception' => $e::class,
        'message' => $e->getMessage(),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    echo json_encode([
        'ok' => false,
        'pid' => getmypid(),
        'started_at' => $startedAt,
        'finished_at' => microtime(true),
        'error_code' => 'UNEXPECTED',
        'status' => 500,
        'exception' => $e::class,
        'message' => $e->getMessage(),
    ], JSON_THROW_ON_ERROR);
}
