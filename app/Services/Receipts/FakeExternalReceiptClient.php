<?php

namespace App\Services\Receipts;

use App\Contracts\Receipts\ExternalReceiptClient;
use App\Exceptions\ReceiptDeliveryException;
use App\Support\Receipts\ExternalReceiptRecord;
use App\Support\Receipts\ExternalReceiptResponse;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Persistent isolated SQLite WAL mock external receipt service (Ticket 03 SYNC-012).
 *
 * Completely isolated from tenant MySQL tables so external receipts and fault rules survive
 * multi-process workers, application restarts, and future Phase 5 MySQL database restores.
 */
class FakeExternalReceiptClient implements ExternalReceiptClient
{
    public const FAULT_DROP_ACK_AFTER_PERSIST = 'drop_ack_after_persist';

    public const FAULT_TIMEOUT = 'timeout';

    public const FAULT_HTTP_503 = 'http_503';

    public const FAULT_PERMANENT_422 = 'permanent_422';

    private string $databasePath;

    public function __construct(?string $databasePath = null)
    {
        $this->databasePath = $databasePath ?? (string) config(
            'receipts.fake.database_path',
            storage_path('app/external-receipt-service/receipts.sqlite')
        );
    }

    public function getDatabasePath(): string
    {
        return $this->databasePath;
    }

    public function deliver(array $receiptPayload, string $idempotencyKey): ExternalReceiptResponse
    {
        $shopId = (int) ($receiptPayload['shop_id'] ?? 0);
        $invoiceNumber = (string) ($receiptPayload['invoice_number'] ?? '');

        if ($shopId <= 0 || $invoiceNumber === '' || trim($idempotencyKey) === '') {
            throw ReceiptDeliveryException::externalPermanentFailure(
                'External receipt payload requires shop_id, invoice_number, and idempotency_key.',
                422
            );
        }

        $pdo = $this->connect();
        $nowIso = now()->toIso8601String();
        $faultMode = null;
        $deduplicated = false;
        $externalReceiptRef = '';

        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $faultMode = $this->consumeFaultRule($pdo, $idempotencyKey);

            if ($faultMode === self::FAULT_TIMEOUT) {
                $pdo->exec('COMMIT');
                throw ReceiptDeliveryException::externalTransientFailure(
                    'Simulated external receipt service request timeout.',
                    504
                );
            }

            if ($faultMode === self::FAULT_HTTP_503) {
                $pdo->exec('COMMIT');
                throw ReceiptDeliveryException::externalTransientFailure(
                    'Simulated external receipt service HTTP 503 Service Unavailable.',
                    503
                );
            }

            if ($faultMode === self::FAULT_PERMANENT_422) {
                $pdo->exec('COMMIT');
                throw ReceiptDeliveryException::externalPermanentFailure(
                    'Simulated external receipt service HTTP 422 Unprocessable Payload.',
                    422
                );
            }

            $existingStmt = $pdo->prepare(
                'SELECT id, external_receipt_ref, received_count FROM external_receipts WHERE shop_id = :shop_id AND idempotency_key = :key LIMIT 1'
            );
            $existingStmt->execute([
                ':shop_id' => $shopId,
                ':key' => $idempotencyKey,
            ]);
            $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);

            if (is_array($existing)) {
                $deduplicated = true;
                $externalReceiptRef = (string) $existing['external_receipt_ref'];

                $updateStmt = $pdo->prepare(
                    'UPDATE external_receipts SET received_count = received_count + 1, last_received_at = :now WHERE id = :id'
                );
                $updateStmt->execute([
                    ':now' => $nowIso,
                    ':id' => (int) $existing['id'],
                ]);
            } else {
                $externalReceiptRef = 'EXT-RCPT-'.strtoupper(substr(hash('sha256', $shopId.'|'.$idempotencyKey), 0, 12));

                $insertStmt = $pdo->prepare(
                    'INSERT INTO external_receipts (shop_id, idempotency_key, external_receipt_ref, invoice_number, payload_json, received_count, first_received_at, last_received_at)
                     VALUES (:shop_id, :key, :ref, :invoice_number, :payload_json, 1, :first_at, :last_at)'
                );
                $insertStmt->execute([
                    ':shop_id' => $shopId,
                    ':key' => $idempotencyKey,
                    ':ref' => $externalReceiptRef,
                    ':invoice_number' => $invoiceNumber,
                    ':payload_json' => json_encode($receiptPayload, JSON_THROW_ON_ERROR),
                    ':first_at' => $nowIso,
                    ':last_at' => $nowIso,
                ]);
            }

            // Receipt is now durably committed in the isolated external store BEFORE ACK simulation.
            $pdo->exec('COMMIT');
        } catch (ReceiptDeliveryException $e) {
            throw $e;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }
            throw new RuntimeException('Fake external receipt store error: '.$e->getMessage(), 0, $e);
        }

        if ($faultMode === self::FAULT_DROP_ACK_AFTER_PERSIST) {
            throw ReceiptDeliveryException::externalTransientFailure(
                'Simulated network drop after external receipt persistence (ACK lost).',
                503
            );
        }

        return new ExternalReceiptResponse(
            accepted: true,
            httpStatus: $deduplicated ? 200 : 201,
            externalReceiptRef: $externalReceiptRef,
            deduplicated: $deduplicated,
        );
    }

    public function findByIdempotencyKey(int $shopId, string $idempotencyKey): ?ExternalReceiptRecord
    {
        $pdo = $this->connect();
        $stmt = $pdo->prepare(
            'SELECT shop_id, idempotency_key, external_receipt_ref, invoice_number, payload_json, received_count, first_received_at, last_received_at
             FROM external_receipts
             WHERE shop_id = :shop_id AND idempotency_key = :key
             LIMIT 1'
        );
        $stmt->execute([
            ':shop_id' => $shopId,
            ':key' => $idempotencyKey,
        ]);

        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrateRecord($row) : null;
    }

    public function listForShop(int $shopId): array
    {
        $pdo = $this->connect();
        $stmt = $pdo->prepare(
            'SELECT shop_id, idempotency_key, external_receipt_ref, invoice_number, payload_json, received_count, first_received_at, last_received_at
             FROM external_receipts
             WHERE shop_id = :shop_id
             ORDER BY id ASC'
        );
        $stmt->execute([':shop_id' => $shopId]);

        $records = [];
        while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            $records[] = $this->hydrateRecord($row);
        }

        return $records;
    }

    public function armFault(string $mode, ?string $targetIdempotencyKey = null, int $times = 1): void
    {
        $pdo = $this->connect();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO fault_rules (mode, target_idempotency_key, remaining_triggers) VALUES (:mode, :key, :times)'
            );
            $stmt->execute([
                ':mode' => $mode,
                ':key' => $targetIdempotencyKey,
                ':times' => max(1, $times),
            ]);
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }
            throw $e;
        }
    }

    public function clearFaults(): void
    {
        $pdo = $this->connect();
        $pdo->exec('DELETE FROM fault_rules');
    }

    public function resetStore(): void
    {
        $pdo = $this->connect();
        $pdo->exec('DELETE FROM external_receipts');
        $pdo->exec('DELETE FROM fault_rules');
    }

    public function countReceiptsForShop(int $shopId): int
    {
        $pdo = $this->connect();
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM external_receipts WHERE shop_id = :shop_id');
        $stmt->execute([':shop_id' => $shopId]);

        return (int) $stmt->fetchColumn();
    }

    public function countAllReceipts(): int
    {
        $pdo = $this->connect();

        return (int) $pdo->query('SELECT COUNT(*) FROM external_receipts')->fetchColumn();
    }

    private function consumeFaultRule(PDO $pdo, string $idempotencyKey): ?string
    {
        $stmt = $pdo->prepare(
            'SELECT id, mode FROM fault_rules
             WHERE remaining_triggers > 0
               AND (target_idempotency_key IS NULL OR target_idempotency_key = :key)
             ORDER BY CASE WHEN target_idempotency_key IS NOT NULL THEN 0 ELSE 1 END, id ASC
             LIMIT 1'
        );
        $stmt->execute([':key' => $idempotencyKey]);
        $rule = $stmt->fetch(PDO::FETCH_ASSOC);

        if (! is_array($rule)) {
            return null;
        }

        $dec = $pdo->prepare('UPDATE fault_rules SET remaining_triggers = remaining_triggers - 1 WHERE id = :id');
        $dec->execute([':id' => (int) $rule['id']]);

        return (string) $rule['mode'];
    }

    private function connect(): PDO
    {
        $directory = dirname($this->databasePath);
        if (! is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        $pdo = new PDO('sqlite:'.$this->databasePath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 5,
        ]);

        $pdo->exec('PRAGMA journal_mode = WAL;');
        $pdo->exec('PRAGMA synchronous = FULL;');
        $pdo->exec('PRAGMA busy_timeout = 5000;');

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS external_receipts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                shop_id INTEGER NOT NULL,
                idempotency_key TEXT NOT NULL,
                external_receipt_ref TEXT NOT NULL,
                invoice_number TEXT NOT NULL,
                payload_json TEXT NOT NULL,
                received_count INTEGER NOT NULL DEFAULT 1,
                first_received_at TEXT NOT NULL,
                last_received_at TEXT NOT NULL,
                UNIQUE(shop_id, idempotency_key)
            )'
        );

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS fault_rules (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                mode TEXT NOT NULL,
                target_idempotency_key TEXT NULL,
                remaining_triggers INTEGER NOT NULL DEFAULT 1
            )'
        );

        return $pdo;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function hydrateRecord(array $row): ExternalReceiptRecord
    {
        $decoded = json_decode((string) $row['payload_json'], true);

        return new ExternalReceiptRecord(
            shopId: (int) $row['shop_id'],
            idempotencyKey: (string) $row['idempotency_key'],
            externalReceiptRef: (string) $row['external_receipt_ref'],
            invoiceNumber: (string) $row['invoice_number'],
            payload: is_array($decoded) ? $decoded : [],
            receivedCount: (int) $row['received_count'],
            firstReceivedAt: (string) $row['first_received_at'],
            lastReceivedAt: (string) $row['last_received_at'],
        );
    }
}
