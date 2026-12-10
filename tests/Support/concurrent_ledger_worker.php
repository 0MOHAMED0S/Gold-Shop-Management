<?php

declare(strict_types=1);

use App\Enums\JournalEntryType;
use App\Exceptions\DomainException;
use App\Models\BusinessPeriod;
use App\Models\JournalEntry;
use App\Models\Merchant;
use App\Models\MerchantPayment;
use App\Models\MerchantPurchase;
use App\Models\MerchantSettlement;
use App\Models\Shop;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Idempotency\IdempotencyService;
use App\Services\Ledger\BusinessPeriodService;
use App\Services\Ledger\JournalPostingService;
use App\Services\Ledger\LedgerAccountService;
use App\Services\Ledger\MerchantLedgerOperationService;
use App\Services\Sales\SaleService;
use App\Services\Tenancy\OperatingContextResolver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Model;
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

// Optional deterministic transaction hold inside JournalPostingService::postWithinTransaction
// or BusinessPeriodService::buildPeriodSnapshot to test exact lock-contention windows cleanly.
if (! empty($payload['hold_after_journal_ms']) || ! empty($payload['signal_after_journal_file'])) {
    $holdMs = (int) ($payload['hold_after_journal_ms'] ?? 0);
    $signalFile = isset($payload['signal_after_journal_file']) ? (string) $payload['signal_after_journal_file'] : null;

    app()->bind(JournalPostingService::class, static function ($app) use ($holdMs, $signalFile): JournalPostingService {
        return new class($app->make(LedgerAccountService::class), $app->make(AuditLogger::class), $holdMs, $signalFile) extends JournalPostingService
        {
            public function __construct(
                LedgerAccountService $ledgerAccountService,
                AuditLogger $auditLogger,
                private readonly int $holdMs,
                private readonly ?string $signalFile,
            ) {
                parent::__construct($ledgerAccountService, $auditLogger);
            }

            public function postWithinTransaction(
                Shop $lockedShop,
                BusinessPeriod $lockedOpenPeriod,
                JournalEntryType $entryType,
                string $description,
                array $lines,
                User $lockedActor,
                ?int $merchantId = null,
                ?int $branchId = null,
                ?Model $source = null,
                ?int $reversedEntryId = null,
                ?string $requestedEntryNumber = null,
                ?array $metadata = null,
            ): JournalEntry {
                $entry = parent::postWithinTransaction(
                    $lockedShop,
                    $lockedOpenPeriod,
                    $entryType,
                    $description,
                    $lines,
                    $lockedActor,
                    $merchantId,
                    $branchId,
                    $source,
                    $reversedEntryId,
                    $requestedEntryNumber,
                    $metadata,
                );

                if ($this->signalFile !== null) {
                    file_put_contents($this->signalFile, (string) microtime(true));
                }

                if ($this->holdMs > 0) {
                    usleep($this->holdMs * 1000);
                }

                return $entry;
            }
        };
    });
}

if (! empty($payload['hold_during_close_ms']) || ! empty($payload['signal_during_close_file'])) {
    $holdMs = (int) ($payload['hold_during_close_ms'] ?? 0);
    $signalFile = isset($payload['signal_during_close_file']) ? (string) $payload['signal_during_close_file'] : null;

    app()->bind(BusinessPeriodService::class, static function ($app) use ($holdMs, $signalFile): BusinessPeriodService {
        return new class($app->make(LedgerAccountService::class), $app->make(AuditLogger::class), $holdMs, $signalFile) extends BusinessPeriodService
        {
            public function __construct(
                LedgerAccountService $ledgerAccountService,
                AuditLogger $auditLogger,
                private readonly int $holdMs,
                private readonly ?string $signalFile,
            ) {
                parent::__construct($ledgerAccountService, $auditLogger);
            }

            public function buildPeriodSnapshot(int $shopId, BusinessPeriod $period): array
            {
                $snapshot = parent::buildPeriodSnapshot($shopId, $period);

                if ($this->signalFile !== null) {
                    file_put_contents($this->signalFile, (string) microtime(true));
                }

                if ($this->holdMs > 0) {
                    usleep($this->holdMs * 1000);
                }

                return $snapshot;
            }
        };
    });
}

// Pre-warm DB connection before hitting the barrier for true simultaneous lock overlap.
DB::select('SELECT 1');

$actor = isset($payload['actor_id']) ? User::findOrFail((int) $payload['actor_id']) : null;
$context = null;
if ($actor !== null && ! in_array($action, ['raw_deadlock_provoker', 'hold_shop_and_revoke_branch'], true)) {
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
    if ($action === 'reverse_payment') {
        /** @var IdempotencyService $idempotency */
        $idempotency = app(IdempotencyService::class);
        /** @var MerchantLedgerOperationService $service */
        $service = app(MerchantLedgerOperationService::class);

        $payment = MerchantPayment::findOrFail((int) $payload['payment_id']);
        $reason = (string) ($payload['reason'] ?? 'Concurrent payment reversal');

        if (! empty($payload['wait_for_file'])) {
            $waitDeadline = microtime(true) + 15.0;
            while (! file_exists((string) $payload['wait_for_file'])) {
                if (microtime(true) > $waitDeadline) {
                    throw new RuntimeException('Timed out waiting for wait_for_file');
                }
                usleep(2000);
            }
        }

        $result = $idempotency->execute(
            shopId: $context->shopId,
            operationType: 'ledger.merchant_payment.reverse',
            idempotencyKey: (string) $payload['idempotency_key'],
            canonicalPayload: [
                'merchant_payment_id' => (int) $payment->id,
                'reason' => $reason,
            ],
            operation: static function () use ($service, $context, $payment, $reason, $actor): array {
                $reversed = $service->reversePayment($context, $payment, ['reason' => $reason], $actor);

                return [
                    'status' => 200,
                    'resource' => $reversed,
                    'body' => [
                        'id' => (int) $reversed->id,
                        'status' => $reversed->status->value,
                        'reversed_by_journal_id' => (int) $reversed->reversed_by_journal_id,
                    ],
                ];
            }
        );

        echo json_encode(['ok' => true, 'pid' => getmypid(), 'started_at' => $startedAt, 'finished_at' => microtime(true), 'result' => $result], JSON_THROW_ON_ERROR);
    } elseif ($action === 'reverse_purchase') {
        /** @var IdempotencyService $idempotency */
        $idempotency = app(IdempotencyService::class);
        /** @var MerchantLedgerOperationService $service */
        $service = app(MerchantLedgerOperationService::class);

        $purchase = MerchantPurchase::findOrFail((int) $payload['purchase_id']);
        $reason = (string) ($payload['reason'] ?? 'Concurrent purchase reversal');

        $result = $idempotency->execute(
            shopId: $context->shopId,
            operationType: 'ledger.merchant_purchase.reverse',
            idempotencyKey: (string) $payload['idempotency_key'],
            canonicalPayload: [
                'merchant_purchase_id' => (int) $purchase->id,
                'reason' => $reason,
            ],
            operation: static function () use ($service, $context, $purchase, $reason, $actor): array {
                $reversed = $service->reversePurchase($context, $purchase, ['reason' => $reason], $actor);

                return [
                    'status' => 200,
                    'resource' => $reversed,
                    'body' => [
                        'id' => (int) $reversed->id,
                        'status' => $reversed->status->value,
                        'reversed_by_journal_id' => (int) $reversed->reversed_by_journal_id,
                    ],
                ];
            }
        );

        echo json_encode(['ok' => true, 'pid' => getmypid(), 'started_at' => $startedAt, 'finished_at' => microtime(true), 'result' => $result], JSON_THROW_ON_ERROR);
    } elseif ($action === 'reverse_settlement') {
        /** @var IdempotencyService $idempotency */
        $idempotency = app(IdempotencyService::class);
        /** @var MerchantLedgerOperationService $service */
        $service = app(MerchantLedgerOperationService::class);

        $settlement = MerchantSettlement::findOrFail((int) $payload['settlement_id']);
        $reason = (string) ($payload['reason'] ?? 'Concurrent settlement reversal');

        if (! empty($payload['wait_for_file'])) {
            $waitDeadline = microtime(true) + 15.0;
            while (! file_exists((string) $payload['wait_for_file'])) {
                if (microtime(true) > $waitDeadline) {
                    throw new RuntimeException('Timed out waiting for wait_for_file');
                }
                usleep(2000);
            }
        }

        $result = $idempotency->execute(
            shopId: $context->shopId,
            operationType: 'ledger.merchant_settlement.reverse',
            idempotencyKey: (string) $payload['idempotency_key'],
            canonicalPayload: [
                'merchant_settlement_id' => (int) $settlement->id,
                'reason' => $reason,
            ],
            operation: static function () use ($service, $context, $settlement, $reason, $actor): array {
                $reversed = $service->reverseSettlement($context, $settlement, ['reason' => $reason], $actor);

                return [
                    'status' => 200,
                    'resource' => $reversed,
                    'body' => [
                        'id' => (int) $reversed->id,
                        'status' => $reversed->status->value,
                        'reversed_by_journal_id' => (int) $reversed->reversed_by_journal_id,
                    ],
                ];
            }
        );

        echo json_encode(['ok' => true, 'pid' => getmypid(), 'started_at' => $startedAt, 'finished_at' => microtime(true), 'result' => $result], JSON_THROW_ON_ERROR);
    } elseif ($action === 'record_payment') {
        /** @var IdempotencyService $idempotency */
        $idempotency = app(IdempotencyService::class);
        /** @var MerchantLedgerOperationService $service */
        $service = app(MerchantLedgerOperationService::class);

        $merchant = Merchant::findOrFail((int) $payload['merchant_id']);
        $paymentData = (array) $payload['payment'];

        if (! empty($payload['wait_for_file'])) {
            $waitDeadline = microtime(true) + 15.0;
            while (! file_exists((string) $payload['wait_for_file'])) {
                if (microtime(true) > $waitDeadline) {
                    throw new RuntimeException('Timed out waiting for wait_for_file');
                }
                usleep(2000);
            }
        }

        $result = $idempotency->execute(
            shopId: $context->shopId,
            operationType: 'ledger.merchant_payment.create',
            idempotencyKey: (string) $payload['idempotency_key'],
            canonicalPayload: [
                'merchant_id' => (int) $merchant->id,
                'amount_piasters' => (int) $paymentData['amount_piasters'],
                'settlement_id' => isset($paymentData['settlement_id']) ? (int) $paymentData['settlement_id'] : null,
                'treasury_id' => isset($paymentData['treasury_id']) ? (int) $paymentData['treasury_id'] : null,
                'business_period_id' => isset($paymentData['business_period_id']) ? (int) $paymentData['business_period_id'] : null,
                'payment_method' => $paymentData['payment_method'] ?? 'cash',
                'notes' => $paymentData['notes'] ?? null,
            ],
            operation: static function () use ($service, $context, $merchant, $paymentData, $actor): array {
                $payment = $service->recordPayment($context, $merchant, $paymentData, $actor);

                return [
                    'status' => 201,
                    'resource' => $payment,
                    'body' => [
                        'id' => (int) $payment->id,
                        'payment_number' => $payment->payment_number,
                        'business_period_id' => (int) $payment->business_period_id,
                        'amount_piasters' => (int) $payment->amount_piasters,
                        'journal_entry_id' => (int) $payment->journal_entry_id,
                    ],
                ];
            }
        );

        echo json_encode(['ok' => true, 'pid' => getmypid(), 'started_at' => $startedAt, 'finished_at' => microtime(true), 'result' => $result], JSON_THROW_ON_ERROR);
    } elseif ($action === 'standalone_record_payment') {
        /** @var MerchantLedgerOperationService $service */
        $service = app(MerchantLedgerOperationService::class);
        $merchant = Merchant::findOrFail((int) $payload['merchant_id']);
        $payment = $service->recordPayment($context, $merchant, (array) $payload['payment'], $actor);

        echo json_encode([
            'ok' => true,
            'pid' => getmypid(),
            'started_at' => $startedAt,
            'finished_at' => microtime(true),
            'result' => [
                'status' => 201,
                'body' => [
                    'id' => (int) $payment->id,
                    'journal_entry_id' => (int) $payment->journal_entry_id,
                    'amount_piasters' => (int) $payment->amount_piasters,
                ],
            ],
        ], JSON_THROW_ON_ERROR);
    } elseif ($action === 'close_period') {
        /** @var IdempotencyService $idempotency */
        $idempotency = app(IdempotencyService::class);
        /** @var BusinessPeriodService $service */
        $service = app(BusinessPeriodService::class);

        $period = isset($payload['period_id']) ? BusinessPeriod::findOrFail((int) $payload['period_id']) : null;

        if (! empty($payload['wait_for_file'])) {
            $waitDeadline = microtime(true) + 15.0;
            while (! file_exists((string) $payload['wait_for_file'])) {
                if (microtime(true) > $waitDeadline) {
                    throw new RuntimeException('Timed out waiting for wait_for_file');
                }
                usleep(2000);
            }
        }

        $result = $idempotency->execute(
            shopId: $context->shopId,
            operationType: 'ledger.period.close',
            idempotencyKey: (string) $payload['idempotency_key'],
            canonicalPayload: [
                'business_period_id' => $period?->id,
                'notes' => $payload['notes'] ?? null,
            ],
            operation: static function () use ($service, $context, $period, $payload, $actor): array {
                $closed = $service->closePeriod($context, $period, ['notes' => $payload['notes'] ?? null], $actor);

                return [
                    'status' => 200,
                    'resource' => $closed['closed_period'],
                    'body' => [
                        'closed_period_id' => (int) $closed['closed_period']->id,
                        'daily_closing_id' => (int) $closed['daily_closing']->id,
                        'total_merchant_payable_money_piasters' => (int) $closed['daily_closing']->total_merchant_payable_money_piasters,
                        'journal_entries_count' => (int) $closed['daily_closing']->journal_entries_count,
                    ],
                ];
            }
        );

        echo json_encode(['ok' => true, 'pid' => getmypid(), 'started_at' => $startedAt, 'finished_at' => microtime(true), 'result' => $result], JSON_THROW_ON_ERROR);
    } elseif ($action === 'create_settlement') {
        /** @var IdempotencyService $idempotency */
        $idempotency = app(IdempotencyService::class);
        /** @var MerchantLedgerOperationService $service */
        $service = app(MerchantLedgerOperationService::class);

        $merchant = Merchant::findOrFail((int) $payload['merchant_id']);
        $data = (array) $payload['settlement'];
        $itemIds = isset($data['gold_item_ids']) ? array_values(array_map('intval', $data['gold_item_ids'])) : [];
        sort($itemIds, SORT_NUMERIC);

        $result = $idempotency->execute(
            shopId: $context->shopId,
            operationType: 'ledger.merchant_settlement.create',
            idempotencyKey: (string) $payload['idempotency_key'],
            canonicalPayload: [
                'merchant_id' => (int) $merchant->id,
                'karat' => isset($data['karat']) ? (int) $data['karat'] : null,
                'weight_mg' => isset($data['weight_mg']) ? (int) $data['weight_mg'] : null,
                'rate_piasters_per_gram' => (int) $data['rate_piasters_per_gram'],
                'gold_item_ids' => $itemIds,
                'notes' => $data['notes'] ?? null,
            ],
            operation: static function () use ($service, $context, $merchant, $data, $actor): array {
                $settlement = $service->createSettlement($context, $merchant, $data, $actor);

                return [
                    'status' => 201,
                    'resource' => $settlement,
                    'body' => [
                        'id' => (int) $settlement->id,
                        'settlement_number' => $settlement->settlement_number,
                        'weight_mg' => (int) $settlement->weight_mg,
                        'total_piasters' => (int) $settlement->total_piasters,
                    ],
                ];
            }
        );

        echo json_encode(['ok' => true, 'pid' => getmypid(), 'started_at' => $startedAt, 'finished_at' => microtime(true), 'result' => $result], JSON_THROW_ON_ERROR);
    } elseif ($action === 'record_purchase') {
        /** @var IdempotencyService $idempotency */
        $idempotency = app(IdempotencyService::class);
        /** @var MerchantLedgerOperationService $service */
        $service = app(MerchantLedgerOperationService::class);

        $merchant = Merchant::findOrFail((int) $payload['merchant_id']);
        $data = (array) $payload['purchase'];

        $result = $idempotency->execute(
            shopId: $context->shopId,
            operationType: 'ledger.merchant_purchase.create',
            idempotencyKey: (string) $payload['idempotency_key'],
            canonicalPayload: [
                'merchant_id' => (int) $merchant->id,
                'gold_weight_mg' => (int) ($data['gold_weight_mg'] ?? 0),
                'making_charges_piasters' => (int) ($data['making_charges_piasters'] ?? 0),
                'karat' => (int) ($data['karat'] ?? 21),
            ],
            operation: static function () use ($service, $context, $merchant, $data, $actor): array {
                $purchase = $service->recordPurchase($context, $merchant, $data, $actor);

                return [
                    'status' => 201,
                    'resource' => $purchase,
                    'body' => [
                        'id' => (int) $purchase->id,
                        'gold_weight_mg' => (int) $purchase->gold_weight_mg,
                        'making_charges_piasters' => (int) $purchase->making_charges_piasters,
                    ],
                ];
            }
        );

        echo json_encode(['ok' => true, 'pid' => getmypid(), 'started_at' => $startedAt, 'finished_at' => microtime(true), 'result' => $result], JSON_THROW_ON_ERROR);
    } elseif ($action === 'sell_consignment') {
        /** @var IdempotencyService $idempotency */
        $idempotency = app(IdempotencyService::class);
        /** @var SaleService $saleService */
        $saleService = app(SaleService::class);

        $saleData = (array) $payload['sale'];
        $codes = array_values(array_map(static fn (string $c): string => strtoupper(trim($c)), $saleData['item_codes']));
        sort($codes, SORT_STRING);

        $result = $idempotency->execute(
            shopId: $context->shopId,
            operationType: 'sales.invoice.create',
            idempotencyKey: (string) $payload['idempotency_key'],
            canonicalPayload: [
                'branch_id' => $context->branchId,
                'item_codes' => $codes,
            ],
            operation: static function () use ($saleService, $context, $saleData, $actor): array {
                $invoice = $saleService->createSale($context, $saleData, $actor);

                return [
                    'status' => 201,
                    'resource' => $invoice,
                    'body' => [
                        'id' => (int) $invoice->id,
                        'invoice_number' => $invoice->invoice_number,
                    ],
                ];
            }
        );

        echo json_encode(['ok' => true, 'pid' => getmypid(), 'started_at' => $startedAt, 'finished_at' => microtime(true), 'result' => $result], JSON_THROW_ON_ERROR);
    } elseif ($action === 'raw_deadlock_provoker') {
        // Holds merchants FOR UPDATE (with undo weight so InnoDB picks the competing payment tx as victim!)
        // and then requests shops FOR UPDATE to provoke a genuine MariaDB/MySQL 1213 deadlock.
        $shopId = (int) $payload['shop_id'];
        $merchantId = (int) $payload['merchant_id'];
        $dummyMerchantIds = (array) ($payload['dummy_merchant_ids'] ?? []);
        $lockedMerchantFile = (string) $payload['locked_merchant_file'];
        $proceedToShopFile = (string) $payload['proceed_to_shop_file'];

        $pdo = DB::connection('mysql')->getPdo();
        $pdo->beginTransaction();

        foreach ($dummyMerchantIds as $mid) {
            $u = $pdo->prepare('UPDATE merchants SET name = CONCAT(name, "") WHERE id = ?');
            $u->execute([(int) $mid]);
        }

        $stmt = $pdo->prepare('SELECT id FROM merchants WHERE id = ? FOR UPDATE');
        $stmt->execute([$merchantId]);
        $stmt->fetch();

        file_put_contents($lockedMerchantFile, (string) microtime(true));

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

        usleep(50_000);
        $pdo->rollBack();

        echo json_encode(['ok' => true, 'pid' => getmypid(), 'role' => 'provoker_survived'], JSON_THROW_ON_ERROR);
    } elseif ($action === 'hold_shop_and_revoke_branch') {
        $shopId = (int) $payload['shop_id'];
        $branchId = (int) $payload['branch_id'];
        $targetUserId = (int) $payload['target_user_id'];
        $lockedShopFile = (string) $payload['locked_shop_file'];
        $holdMs = (int) ($payload['hold_ms'] ?? 200);

        $pdo = DB::connection('mysql')->getPdo();
        $pdo->beginTransaction();

        $stmt = $pdo->prepare('SELECT id FROM shops WHERE id = ? FOR UPDATE');
        $stmt->execute([$shopId]);
        $stmt->fetch();

        file_put_contents($lockedShopFile, (string) microtime(true));

        usleep($holdMs * 1000);

        $upd = $pdo->prepare('UPDATE branch_user SET is_active = 0 WHERE shop_id = ? AND branch_id = ? AND user_id = ?');
        $upd->execute([$shopId, $branchId, $targetUserId]);

        $pdo->commit();

        echo json_encode(['ok' => true, 'pid' => getmypid(), 'role' => 'branch_revoked'], JSON_THROW_ON_ERROR);
    } else {
        throw new InvalidArgumentException("Unknown ledger worker action: {$action}");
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
