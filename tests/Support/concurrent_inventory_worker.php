<?php

use App\Exceptions\DomainException;
use App\Models\Branch;
use App\Models\BranchTransfer;
use App\Models\ScrapGoldLot;
use App\Models\Shop;
use App\Models\User;
use App\Models\WastageRecord;
use App\Models\WorkshopOrder;
use App\Services\Idempotency\IdempotencyService;
use App\Services\Inventory\BranchTransferService;
use App\Services\Inventory\ConsignmentService;
use App\Services\Inventory\ScrapGoldService;
use App\Services\Inventory\WorkshopService;
use App\Services\Tenancy\OperatingContextResolver;
use Illuminate\Contracts\Console\Kernel;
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

/** @var User $actor */
$actor = User::findOrFail((int) $payload['actor_id']);
/** @var OperatingContextResolver $resolver */
$resolver = app(OperatingContextResolver::class);
$branchId = isset($payload['branch_id']) ? (int) $payload['branch_id'] : null;
$context = $resolver->resolve($actor, $branchId);

/** @var IdempotencyService $idempotency */
$idempotency = app(IdempotencyService::class);
/** @var ScrapGoldService $scrapService */
$scrapService = app(ScrapGoldService::class);
/** @var ConsignmentService $consignmentService */
$consignmentService = app(ConsignmentService::class);
/** @var WorkshopService $workshopService */
$workshopService = app(WorkshopService::class);
/** @var BranchTransferService $transferService */
$transferService = app(BranchTransferService::class);

// Pre-warm DB connection & Shop before hitting barrier for maximum overlap
Shop::findOrFail($context->shopId);

file_put_contents($readyFile, '1');
$deadline = microtime(true) + 15.0;
while (! file_exists($goFile)) {
    if (microtime(true) > $deadline) {
        fwrite(STDERR, "Barrier timeout\n");
        exit(2);
    }
    usleep(1000);
}

$operationStartedAt = microtime(true);
$operationFinishedAt = null;
$committedAt = null;

if (! empty($payload['before_execute_file'])) {
    file_put_contents((string) $payload['before_execute_file'], '1');
}

try {
    $result = match ($action) {
        'idempotent_scrap' => $idempotency->execute(
            shopId: $context->shopId,
            operationType: 'inventory.scrap.receive',
            idempotencyKey: (string) $payload['idempotency_key'],
            canonicalPayload: [
                'branch_id' => $context->branchId,
                'payload' => $payload['scrap'],
            ],
            operation: function () use ($scrapService, $context, $payload, $actor, &$operationFinishedAt): array {
                $lot = $scrapService->receiveScrap($context, $payload['scrap'], $actor);
                $operationFinishedAt = microtime(true);

                return [
                    'status' => 201,
                    'resource' => $lot,
                    'body' => ['id' => $lot->id, 'lot_code' => $lot->lot_code],
                ];
            }
        ),

        'idempotent_scrap_delayed' => $idempotency->execute(
            shopId: $context->shopId,
            operationType: 'inventory.scrap.receive',
            idempotencyKey: (string) $payload['idempotency_key'],
            canonicalPayload: [
                'branch_id' => $context->branchId,
                'payload' => $payload['scrap'],
            ],
            operation: function () use ($scrapService, $context, $payload, $actor, &$operationFinishedAt): array {
                $processingFile = (string) $payload['processing_file'];
                $releaseFile = (string) $payload['release_file'];

                file_put_contents($processingFile, 'processing');

                $holdDeadline = microtime(true) + 15.0;
                while (! file_exists($releaseFile)) {
                    if (microtime(true) > $holdDeadline) {
                        throw new RuntimeException('Timed out waiting for release signal while holding processing key.');
                    }
                    usleep(2000);
                }

                $lot = $scrapService->receiveScrap($context, $payload['scrap'], $actor);
                $operationFinishedAt = microtime(true);

                return [
                    'status' => 201,
                    'resource' => $lot,
                    'body' => ['id' => $lot->id, 'lot_code' => $lot->lot_code],
                ];
            }
        ),

        'dispatch_workshop' => $idempotency->execute(
            shopId: $context->shopId,
            operationType: 'inventory.workshop.dispatch',
            idempotencyKey: (string) $payload['idempotency_key'],
            canonicalPayload: [
                'scrap_lot_id' => (int) $payload['scrap_lot_id'],
                'branch_id' => $context->branchId,
                'order_number' => $payload['dispatch']['order_number'],
                'workshop_name' => $payload['dispatch']['workshop_name'],
                'sent_weight_mg' => (int) $payload['dispatch']['sent_weight_mg'],
                'notes' => $payload['dispatch']['notes'] ?? null,
            ],
            operation: function () use ($workshopService, $context, $payload, $actor): array {
                $lot = ScrapGoldLot::findOrFail((int) $payload['scrap_lot_id']);
                $order = $workshopService->dispatchToWorkshop($context, $lot, $payload['dispatch'], $actor);

                return [
                    'status' => 201,
                    'resource' => $order,
                    'body' => ['id' => $order->id, 'order_number' => $order->order_number],
                ];
            }
        ),

        'receive_workshop' => $idempotency->execute(
            shopId: $context->shopId,
            operationType: 'inventory.workshop.receive',
            idempotencyKey: (string) $payload['idempotency_key'],
            canonicalPayload: [
                'workshop_order_id' => (int) $payload['workshop_order_id'],
                'receipt_number' => $payload['receive']['receipt_number'],
                'items' => $payload['receive']['items'],
            ],
            operation: function () use ($workshopService, $context, $payload, $actor): array {
                $order = WorkshopOrder::findOrFail((int) $payload['workshop_order_id']);
                $receipt = $workshopService->receiveFromWorkshop($context, $order, $payload['receive'], $actor);

                return [
                    'status' => 201,
                    'resource' => $receipt,
                    'body' => ['id' => $receipt->id, 'receipt_number' => $receipt->receipt_number],
                ];
            }
        ),

        'approve_wastage' => $idempotency->execute(
            shopId: $context->shopId,
            operationType: 'inventory.wastage.approve',
            idempotencyKey: (string) $payload['idempotency_key'],
            canonicalPayload: [
                'wastage_record_id' => (int) $payload['wastage_id'],
                'payload' => ['notes' => $payload['notes'] ?? null],
            ],
            operation: function () use ($workshopService, $context, $payload, $actor): array {
                $wastage = WastageRecord::findOrFail((int) $payload['wastage_id']);
                $approved = $workshopService->approveWastage($context, $wastage, $payload['notes'] ?? null, $actor);

                return [
                    'status' => 200,
                    'resource' => $approved,
                    'body' => ['id' => $approved->id, 'status' => $approved->status->value],
                ];
            }
        ),

        'create_transfer' => $idempotency->execute(
            shopId: $context->shopId,
            operationType: 'inventory.transfer.create',
            idempotencyKey: (string) $payload['idempotency_key'],
            canonicalPayload: $payload['transfer'],
            operation: function () use ($transferService, $context, $payload, $actor): array {
                Branch::findOrFail((int) $payload['transfer']['to_branch_id']);
                $transfer = $transferService->createTransfer($context, $payload['transfer'], $actor);

                return [
                    'status' => 201,
                    'resource' => $transfer,
                    'body' => ['id' => $transfer->id, 'transfer_number' => $transfer->transfer_number],
                ];
            }
        ),

        'accept_transfer' => $idempotency->execute(
            shopId: $context->shopId,
            operationType: 'inventory.transfer.accept',
            idempotencyKey: (string) $payload['idempotency_key'],
            canonicalPayload: [
                'branch_transfer_id' => (int) $payload['transfer_id'],
                'payload' => $payload['accept'],
            ],
            operation: function () use ($transferService, $context, $payload, $actor): array {
                $transfer = BranchTransfer::findOrFail((int) $payload['transfer_id']);
                $receipt = $transferService->acceptItems($context, $transfer, $payload['accept'], $actor);

                return [
                    'status' => 200,
                    'resource' => $receipt,
                    'body' => ['id' => $receipt->id, 'transfer_status' => $receipt->transfer->status->value],
                ];
            }
        ),

        'cancel_transfer' => $idempotency->execute(
            shopId: $context->shopId,
            operationType: 'inventory.transfer.cancel',
            idempotencyKey: (string) $payload['idempotency_key'],
            canonicalPayload: ['branch_transfer_id' => (int) $payload['transfer_id']],
            operation: function () use ($transferService, $context, $payload, $actor): array {
                $transfer = BranchTransfer::findOrFail((int) $payload['transfer_id']);
                $cancelled = $transferService->cancelTransfer($context, $transfer, 'Concurrent cancel', $actor);

                return [
                    'status' => 200,
                    'resource' => $cancelled,
                    'body' => ['id' => $cancelled->id, 'status' => $cancelled->status->value],
                ];
            }
        ),

        'idempotent_consignment' => $idempotency->execute(
            shopId: $context->shopId,
            operationType: 'inventory.consignment.receive',
            idempotencyKey: (string) $payload['idempotency_key'],
            canonicalPayload: [
                'branch_id' => $context->branchId,
                'payload' => $payload['consignment'],
            ],
            operation: function () use ($consignmentService, $context, $payload, $actor, &$operationFinishedAt): array {
                $receipt = $consignmentService->receiveConsignment($context, $payload['consignment'], $actor);
                $operationFinishedAt = microtime(true);

                return [
                    'status' => 201,
                    'resource' => $receipt,
                    'body' => ['id' => $receipt->id, 'receipt_number' => $receipt->receipt_number],
                ];
            }
        ),

        'deactivate_branch_delayed' => DB::transaction(function () use ($context, $payload): array {
            Shop::query()->lockForUpdate()->findOrFail($context->shopId);

            /** @var Branch $lockedBranch */
            $lockedBranch = Branch::query()
                ->where('shop_id', $context->shopId)
                ->where('id', (int) $payload['target_branch_id'])
                ->lockForUpdate()
                ->firstOrFail();

            $processingFile = (string) $payload['processing_file'];
            $releaseFile = (string) $payload['release_file'];

            file_put_contents($processingFile, 'locked');

            $holdDeadline = microtime(true) + 15.0;
            while (! file_exists($releaseFile)) {
                if (microtime(true) > $holdDeadline) {
                    throw new RuntimeException('Timed out waiting for deactivate_branch_delayed release.');
                }
                usleep(2000);
            }

            $lockedBranch->update(['is_active' => false]);

            return ['branch_id' => $lockedBranch->id, 'is_active' => false];
        }),

        'shop_lock_delayed' => DB::transaction(function () use ($context, $payload): array {
            Shop::query()->lockForUpdate()->findOrFail($context->shopId);

            $processingFile = (string) $payload['processing_file'];
            $releaseFile = (string) $payload['release_file'];

            file_put_contents($processingFile, 'locked');

            $holdDeadline = microtime(true) + 15.0;
            while (! file_exists($releaseFile)) {
                if (microtime(true) > $holdDeadline) {
                    throw new RuntimeException('Timed out waiting for shop_lock_delayed release.');
                }
                usleep(2000);
            }

            return ['shop_id' => $context->shopId, 'held' => true];
        }),

        default => throw new InvalidArgumentException("Unknown action {$action}"),
    };

    $committedAt = microtime(true);

    echo json_encode([
        'ok' => true,
        'started_at' => $operationStartedAt,
        'operation_finished_at' => $operationFinishedAt,
        'finished_at' => $committedAt,
        'result' => $result,
    ]);
    exit(0);
} catch (DomainException $e) {
    echo json_encode([
        'ok' => false,
        'error' => $e::class,
        'error_code' => $e->errorCode,
        'status' => $e->statusCode,
        'message' => $e->getMessage(),
    ]);
    exit(0);
} catch (Throwable $e) {
    echo json_encode([
        'ok' => false,
        'error' => $e::class,
        'error_code' => null,
        'status' => 500,
        'message' => $e->getMessage(),
    ]);
    exit(0);
}
