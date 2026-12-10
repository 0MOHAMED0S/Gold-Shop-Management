<?php

namespace App\Services\Recovery;

use App\Contracts\Recovery\DurableOperationStore;
use App\Enums\DurableOperationType;
use App\Exceptions\RecoveryException;
use App\Support\Recovery\DurableClosingRecord;
use App\Support\Recovery\DurableOperationRecord;
use PDO;
use Throwable;

/**
 * DR-Q1: Independent SQLite WAL append-only store for approved cashier sales and daily closings.
 *
 * Durability guarantees:
 * - PRAGMA journal_mode = WAL
 * - PRAGMA synchronous = FULL (OS fsync on every transaction commit)
 * - PRAGMA busy_timeout = 5000
 * - PRAGMA foreign_keys = ON
 * - Explicit BEGIN IMMEDIATE write transactions
 * - Canonical per-record SHA-256 checksum (+ optional HMAC-SHA256)
 *
 * Physical failure-domain note: In production, RECOVERY_DURABLE_SQLITE_PATH MUST be mounted on
 * an independent storage volume separated from the MySQL/MariaDB data volume. Sharing a single
 * physical disk in local dev/testing protects only against logical DB loss/rollbacks.
 */
class SqliteDurableOperationStore implements DurableOperationStore
{
    private string $databasePath;

    private int $busyTimeoutMs;

    private ?string $hmacKey;

    public function __construct(
        ?string $databasePath = null,
        ?int $busyTimeoutMs = null,
        ?string $hmacKey = null,
    ) {
        $this->databasePath = $databasePath ?? (string) config(
            'recovery.durable.sqlite_path',
            storage_path('app/recovery-durable/durable_operations.sqlite')
        );
        $this->busyTimeoutMs = max(500, $busyTimeoutMs ?? (int) config('recovery.durable.busy_timeout_ms', 5000));
        $configuredHmac = $hmacKey ?? config('recovery.durable.hmac_key');
        $this->hmacKey = is_string($configuredHmac) && $configuredHmac !== '' ? $configuredHmac : null;
    }

    public function getStoragePath(): string
    {
        return $this->databasePath;
    }

    public function initialize(): void
    {
        $this->connectForWrite();
    }

    public function appendOperation(DurableOperationRecord $record): DurableOperationRecord
    {
        $signed = $record->withComputedIntegrity($this->hmacKey);
        $pdo = $this->connectForWrite();

        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $existingStmt = $pdo->prepare(
                'SELECT * FROM durable_cashier_operations WHERE shop_id = :shop_id AND operation_number = :op_num LIMIT 1'
            );
            $existingStmt->execute([
                ':shop_id' => $signed->shopId,
                ':op_num' => $signed->operationNumber,
            ]);
            $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);

            if (is_array($existing)) {
                $existingRecord = $this->hydrateOperation($existing);
                $pdo->exec('COMMIT');

                if (hash_equals($existingRecord->checksumSha256, $signed->checksumSha256)) {
                    return $existingRecord;
                }

                throw RecoveryException::durableLogCorrupted(
                    "Conflicting durable operation already exists for shop #{$signed->shopId} operation '{$signed->operationNumber}'.",
                    [
                        'shop_id' => $signed->shopId,
                        'operation_number' => $signed->operationNumber,
                    ]
                );
            }

            $insertStmt = $pdo->prepare(
                'INSERT INTO durable_cashier_operations (
                    shop_id, branch_id, operation_number, operation_uuid, operation_type, source_channel,
                    idempotency_key, request_hash, original_invoice_id, invoice_number, invoice_uuid,
                    receipt_idempotency_key, business_period_id, business_date, actor_user_id, treasury_id,
                    total_piasters, total_weight_mg, payload_json, checksum_sha256, hmac_sha256, committed_at
                ) VALUES (
                    :shop_id, :branch_id, :operation_number, :operation_uuid, :operation_type, :source_channel,
                    :idempotency_key, :request_hash, :original_invoice_id, :invoice_number, :invoice_uuid,
                    :receipt_idempotency_key, :business_period_id, :business_date, :actor_user_id, :treasury_id,
                    :total_piasters, :total_weight_mg, :payload_json, :checksum_sha256, :hmac_sha256, :committed_at
                )'
            );

            $insertStmt->execute([
                ':shop_id' => $signed->shopId,
                ':branch_id' => $signed->branchId,
                ':operation_number' => $signed->operationNumber,
                ':operation_uuid' => $signed->operationUuid,
                ':operation_type' => $signed->operationType->value,
                ':source_channel' => $signed->sourceChannel,
                ':idempotency_key' => $signed->idempotencyKey,
                ':request_hash' => $signed->requestHash,
                ':original_invoice_id' => $signed->originalInvoiceId,
                ':invoice_number' => $signed->invoiceNumber,
                ':invoice_uuid' => $signed->invoiceUuid,
                ':receipt_idempotency_key' => $signed->receiptIdempotencyKey,
                ':business_period_id' => $signed->businessPeriodId,
                ':business_date' => $signed->businessDate,
                ':actor_user_id' => $signed->actorUserId,
                ':treasury_id' => $signed->treasuryId,
                ':total_piasters' => $signed->totalPiasters,
                ':total_weight_mg' => $signed->totalWeightMg,
                ':payload_json' => json_encode($signed->payload, JSON_THROW_ON_ERROR),
                ':checksum_sha256' => $signed->checksumSha256,
                ':hmac_sha256' => $signed->hmacSha256,
                ':committed_at' => $signed->committedAt,
            ]);

            $pdo->exec('COMMIT');

            return $signed;
        } catch (RecoveryException $e) {
            if ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }
            throw $e;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }
            throw RecoveryException::durableStoreUnavailableOrCorrupted($e->getMessage());
        }
    }

    public function appendDailyClosing(DurableClosingRecord $record): DurableClosingRecord
    {
        $signed = $record->withComputedIntegrity($this->hmacKey);
        $pdo = $this->connectForWrite();

        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $existingStmt = $pdo->prepare(
                'SELECT * FROM durable_daily_closings WHERE shop_id = :shop_id AND business_period_id = :period_id LIMIT 1'
            );
            $existingStmt->execute([
                ':shop_id' => $signed->shopId,
                ':period_id' => $signed->businessPeriodId,
            ]);
            $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);

            if (is_array($existing)) {
                $existingRecord = $this->hydrateClosing($existing);
                $pdo->exec('COMMIT');

                if (hash_equals($existingRecord->recordChecksumSha256, $signed->recordChecksumSha256)) {
                    return $existingRecord;
                }

                throw RecoveryException::durableLogCorrupted(
                    "Conflicting durable daily closing already exists for shop #{$signed->shopId} period #{$signed->periodNumber}.",
                    [
                        'shop_id' => $signed->shopId,
                        'business_period_id' => $signed->businessPeriodId,
                        'period_number' => $signed->periodNumber,
                    ]
                );
            }

            $insertStmt = $pdo->prepare(
                'INSERT INTO durable_daily_closings (
                    shop_id, business_period_id, period_number, business_date, closed_by, closed_at,
                    journal_entries_count, invoices_count, invoices_total_piasters,
                    total_merchant_payable_gold_mg, total_merchant_payable_money_piasters,
                    summary_json, merchant_statements_json, snapshot_checksum, notes,
                    record_checksum_sha256, hmac_sha256, committed_at
                ) VALUES (
                    :shop_id, :business_period_id, :period_number, :business_date, :closed_by, :closed_at,
                    :journal_entries_count, :invoices_count, :invoices_total_piasters,
                    :total_merchant_payable_gold_mg, :total_merchant_payable_money_piasters,
                    :summary_json, :merchant_statements_json, :snapshot_checksum, :notes,
                    :record_checksum_sha256, :hmac_sha256, :committed_at
                )'
            );

            $insertStmt->execute([
                ':shop_id' => $signed->shopId,
                ':business_period_id' => $signed->businessPeriodId,
                ':period_number' => $signed->periodNumber,
                ':business_date' => $signed->businessDate,
                ':closed_by' => $signed->closedBy,
                ':closed_at' => $signed->closedAt,
                ':journal_entries_count' => $signed->journalEntriesCount,
                ':invoices_count' => $signed->invoicesCount,
                ':invoices_total_piasters' => $signed->invoicesTotalPiasters,
                ':total_merchant_payable_gold_mg' => $signed->totalMerchantPayableGoldMg,
                ':total_merchant_payable_money_piasters' => $signed->totalMerchantPayableMoneyPiasters,
                ':summary_json' => json_encode($signed->summaryPayload, JSON_THROW_ON_ERROR),
                ':merchant_statements_json' => json_encode($signed->merchantStatements, JSON_THROW_ON_ERROR),
                ':snapshot_checksum' => $signed->snapshotChecksum,
                ':notes' => $signed->notes,
                ':record_checksum_sha256' => $signed->recordChecksumSha256,
                ':hmac_sha256' => $signed->hmacSha256,
                ':committed_at' => $signed->committedAt,
            ]);

            $pdo->exec('COMMIT');

            return $signed;
        } catch (RecoveryException $e) {
            if ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }
            throw $e;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }
            throw RecoveryException::durableStoreUnavailableOrCorrupted($e->getMessage());
        }
    }

    public function verifyIntegrity(?int $shopId = null): array
    {
        if (! is_file($this->databasePath) || filesize($this->databasePath) === 0) {
            return [
                'healthy' => false,
                'structurally_valid' => false,
                'exists' => is_file($this->databasePath),
                'integrity_check' => 'missing_or_empty',
                'checked_operations' => 0,
                'checked_closings' => 0,
                'corrupted_operations' => [],
                'corrupted_closings' => [],
                'error' => "Durable SQLite store file does not exist or is empty at '{$this->databasePath}'.",
            ];
        }

        try {
            $pdo = $this->connectExistingStrict();

            $integrityResult = strtolower(trim((string) $pdo->query('PRAGMA integrity_check')->fetchColumn()));
            if ($integrityResult !== 'ok') {
                return [
                    'healthy' => false,
                    'structurally_valid' => false,
                    'exists' => true,
                    'integrity_check' => $integrityResult,
                    'checked_operations' => 0,
                    'checked_closings' => 0,
                    'corrupted_operations' => [],
                    'corrupted_closings' => [],
                    'error' => "SQLite PRAGMA integrity_check failed: {$integrityResult}",
                ];
            }

            $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
            if (
                ! in_array('durable_cashier_operations', $tables, true)
                || ! in_array('durable_daily_closings', $tables, true)
            ) {
                return [
                    'healthy' => false,
                    'structurally_valid' => false,
                    'exists' => true,
                    'integrity_check' => 'missing_schema_tables',
                    'checked_operations' => 0,
                    'checked_closings' => 0,
                    'corrupted_operations' => [],
                    'corrupted_closings' => [],
                    'error' => 'Required durable store schema tables are missing.',
                ];
            }

            $opSql = 'SELECT * FROM durable_cashier_operations';
            $opParams = [];
            if ($shopId !== null) {
                $opSql .= ' WHERE shop_id = :shop_id';
                $opParams[':shop_id'] = $shopId;
            }
            $opSql .= ' ORDER BY id ASC';

            $opStmt = $pdo->prepare($opSql);
            $opStmt->execute($opParams);
            $checkedOps = 0;
            $corruptedOps = [];

            while (is_array($row = $opStmt->fetch(PDO::FETCH_ASSOC))) {
                $checkedOps++;
                $evaluated = $this->evaluateOperationIntegrity($row);
                if (! $evaluated['checksum_valid'] || ! $evaluated['hmac_valid']) {
                    $corruptedOps[] = [
                        'id' => (int) ($row['id'] ?? 0),
                        'shop_id' => (int) ($row['shop_id'] ?? 0),
                        'operation_number' => (string) ($row['operation_number'] ?? ''),
                        'invoice_number' => (string) ($row['invoice_number'] ?? ''),
                        'checksum_valid' => $evaluated['checksum_valid'],
                        'hmac_valid' => $evaluated['hmac_valid'],
                    ];
                }
            }

            $clSql = 'SELECT * FROM durable_daily_closings';
            $clParams = [];
            if ($shopId !== null) {
                $clSql .= ' WHERE shop_id = :shop_id';
                $clParams[':shop_id'] = $shopId;
            }
            $clSql .= ' ORDER BY id ASC';

            $clStmt = $pdo->prepare($clSql);
            $clStmt->execute($clParams);
            $checkedClosings = 0;
            $corruptedClosings = [];

            while (is_array($row = $clStmt->fetch(PDO::FETCH_ASSOC))) {
                $checkedClosings++;
                $evaluated = $this->evaluateClosingIntegrity($row);
                if (! $evaluated['checksum_valid'] || ! $evaluated['hmac_valid']) {
                    $corruptedClosings[] = [
                        'id' => (int) ($row['id'] ?? 0),
                        'shop_id' => (int) ($row['shop_id'] ?? 0),
                        'business_period_id' => (int) ($row['business_period_id'] ?? 0),
                        'period_number' => (int) ($row['period_number'] ?? 0),
                        'checksum_valid' => $evaluated['checksum_valid'],
                        'hmac_valid' => $evaluated['hmac_valid'],
                    ];
                }
            }

            $healthy = $corruptedOps === [] && $corruptedClosings === [];

            return [
                'healthy' => $healthy,
                'structurally_valid' => true,
                'exists' => true,
                'integrity_check' => 'ok',
                'checked_operations' => $checkedOps,
                'checked_closings' => $checkedClosings,
                'corrupted_operations' => $corruptedOps,
                'corrupted_closings' => $corruptedClosings,
                'error' => $healthy ? null : 'One or more durable store rows failed SHA-256/HMAC integrity verification.',
            ];
        } catch (Throwable $e) {
            return [
                'healthy' => false,
                'structurally_valid' => false,
                'exists' => is_file($this->databasePath),
                'integrity_check' => 'error',
                'checked_operations' => 0,
                'checked_closings' => 0,
                'corrupted_operations' => [],
                'corrupted_closings' => [],
                'error' => $e->getMessage(),
            ];
        }
    }

    public function listOperationsForShop(int $shopId): array
    {
        $pdo = $this->connectExistingAndVerifyPhysicalHealth();

        $stmt = $pdo->prepare(
            'SELECT * FROM durable_cashier_operations WHERE shop_id = :shop_id ORDER BY committed_at ASC, id ASC'
        );
        $stmt->execute([':shop_id' => $shopId]);

        $results = [];
        while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            $results[] = $this->evaluateOperationIntegrity($row);
        }

        return $results;
    }

    public function findOperationByNumber(int $shopId, string $operationNumber): ?array
    {
        $pdo = $this->connectExistingAndVerifyPhysicalHealth();

        $stmt = $pdo->prepare(
            'SELECT * FROM durable_cashier_operations WHERE shop_id = :shop_id AND operation_number = :op_num LIMIT 1'
        );
        $stmt->execute([
            ':shop_id' => $shopId,
            ':op_num' => strtoupper(trim($operationNumber)),
        ]);

        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->evaluateOperationIntegrity($row) : null;
    }

    public function listDailyClosingsForShop(int $shopId): array
    {
        $pdo = $this->connectExistingAndVerifyPhysicalHealth();

        $stmt = $pdo->prepare(
            'SELECT * FROM durable_daily_closings WHERE shop_id = :shop_id ORDER BY period_number ASC, id ASC'
        );
        $stmt->execute([':shop_id' => $shopId]);

        $results = [];
        while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            $results[] = $this->evaluateClosingIntegrity($row);
        }

        return $results;
    }

    /**
     * Read current SQLite durability PRAGMAs for diagnostics & unit verification.
     *
     * @return array{journal_mode: string, synchronous: int, foreign_keys: int, busy_timeout: int}
     */
    public function inspectDurabilityPragmas(): array
    {
        $pdo = $this->connectForWrite();

        return [
            'journal_mode' => strtolower((string) $pdo->query('PRAGMA journal_mode')->fetchColumn()),
            'synchronous' => (int) $pdo->query('PRAGMA synchronous')->fetchColumn(),
            'foreign_keys' => (int) $pdo->query('PRAGMA foreign_keys')->fetchColumn(),
            'busy_timeout' => (int) $pdo->query('PRAGMA busy_timeout')->fetchColumn(),
        ];
    }

    private function connectExistingAndVerifyPhysicalHealth(): PDO
    {
        if (! is_file($this->databasePath) || filesize($this->databasePath) === 0) {
            throw RecoveryException::durableStoreUnavailableOrCorrupted(
                "Durable SQLite store file is missing or empty at '{$this->databasePath}'."
            );
        }

        try {
            $pdo = $this->connectExistingStrict();
            $integrity = strtolower(trim((string) $pdo->query('PRAGMA integrity_check')->fetchColumn()));
            if ($integrity !== 'ok') {
                throw RecoveryException::durableStoreUnavailableOrCorrupted("PRAGMA integrity_check returned '{$integrity}'.");
            }

            $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
            if (
                ! in_array('durable_cashier_operations', $tables, true)
                || ! in_array('durable_daily_closings', $tables, true)
            ) {
                throw RecoveryException::durableStoreUnavailableOrCorrupted('Required durable store tables are missing.');
            }

            return $pdo;
        } catch (RecoveryException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw RecoveryException::durableStoreUnavailableOrCorrupted($e->getMessage());
        }
    }

    private function connectExistingStrict(): PDO
    {
        $pdo = new PDO('sqlite:'.$this->databasePath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => max(1, (int) ceil($this->busyTimeoutMs / 1000)),
        ]);

        $pdo->exec('PRAGMA busy_timeout = '.$this->busyTimeoutMs.';');
        $pdo->exec('PRAGMA foreign_keys = ON;');

        return $pdo;
    }

    private function connectForWrite(): PDO
    {
        $directory = dirname($this->databasePath);
        if (! is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        try {
            $pdo = new PDO('sqlite:'.$this->databasePath, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => max(1, (int) ceil($this->busyTimeoutMs / 1000)),
            ]);

            $pdo->exec('PRAGMA journal_mode = WAL;');
            $pdo->exec('PRAGMA synchronous = FULL;');
            $pdo->exec('PRAGMA busy_timeout = '.$this->busyTimeoutMs.';');
            $pdo->exec('PRAGMA foreign_keys = ON;');

            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS durable_cashier_operations (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    shop_id INTEGER NOT NULL,
                    branch_id INTEGER NULL,
                    operation_number TEXT NOT NULL,
                    operation_uuid TEXT NOT NULL,
                    operation_type TEXT NOT NULL,
                    source_channel TEXT NOT NULL,
                    idempotency_key TEXT NULL,
                    request_hash TEXT NULL,
                    original_invoice_id INTEGER NULL,
                    invoice_number TEXT NOT NULL,
                    invoice_uuid TEXT NOT NULL,
                    receipt_idempotency_key TEXT NOT NULL,
                    business_period_id INTEGER NULL,
                    business_date TEXT NULL,
                    actor_user_id INTEGER NULL,
                    treasury_id INTEGER NOT NULL,
                    total_piasters INTEGER NOT NULL,
                    total_weight_mg INTEGER NOT NULL,
                    payload_json TEXT NOT NULL,
                    checksum_sha256 TEXT NOT NULL,
                    hmac_sha256 TEXT NULL,
                    committed_at TEXT NOT NULL,
                    UNIQUE(shop_id, operation_number),
                    UNIQUE(shop_id, invoice_number)
                )'
            );

            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS durable_daily_closings (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    shop_id INTEGER NOT NULL,
                    business_period_id INTEGER NOT NULL,
                    period_number INTEGER NOT NULL,
                    business_date TEXT NOT NULL,
                    closed_by INTEGER NULL,
                    closed_at TEXT NOT NULL,
                    journal_entries_count INTEGER NOT NULL,
                    invoices_count INTEGER NOT NULL,
                    invoices_total_piasters INTEGER NOT NULL,
                    total_merchant_payable_gold_mg INTEGER NOT NULL,
                    total_merchant_payable_money_piasters INTEGER NOT NULL,
                    summary_json TEXT NOT NULL,
                    merchant_statements_json TEXT NOT NULL,
                    snapshot_checksum TEXT NOT NULL,
                    notes TEXT NULL,
                    record_checksum_sha256 TEXT NOT NULL,
                    hmac_sha256 TEXT NULL,
                    committed_at TEXT NOT NULL,
                    UNIQUE(shop_id, business_period_id),
                    UNIQUE(shop_id, period_number)
                )'
            );

            return $pdo;
        } catch (Throwable $e) {
            throw RecoveryException::durableStoreUnavailableOrCorrupted($e->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{record: DurableOperationRecord, checksum_valid: bool, hmac_valid: bool}
     */
    private function evaluateOperationIntegrity(array $row): array
    {
        $rawType = (string) ($row['operation_type'] ?? '');
        $validType = DurableOperationType::tryFrom($rawType);
        $rawPayloadJson = (string) ($row['payload_json'] ?? '');
        $decodedPayload = json_decode($rawPayloadJson, true);
        $payloadJsonValid = $rawPayloadJson !== '' && json_last_error() === JSON_ERROR_NONE && is_array($decodedPayload);

        $record = $this->hydrateOperation($row, $validType, is_array($decodedPayload) ? $decodedPayload : []);

        if ($validType === null || ! $payloadJsonValid) {
            return [
                'record' => $record,
                'checksum_valid' => false,
                'hmac_valid' => false,
            ];
        }

        $expectedChecksum = $record->computeChecksumSha256();
        $checksumValid = $record->checksumSha256 !== '' && hash_equals($expectedChecksum, $record->checksumSha256);

        $hmacValid = true;
        if ($this->hmacKey !== null) {
            $expectedHmac = $record->computeHmacSha256($this->hmacKey);
            $hmacValid = $record->hmacSha256 !== null && hash_equals($expectedHmac, $record->hmacSha256);
        }

        return [
            'record' => $record,
            'checksum_valid' => $checksumValid,
            'hmac_valid' => $hmacValid,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{record: DurableClosingRecord, checksum_valid: bool, hmac_valid: bool}
     */
    private function evaluateClosingIntegrity(array $row): array
    {
        $rawSummaryJson = (string) ($row['summary_json'] ?? '');
        $decodedSummary = json_decode($rawSummaryJson, true);
        $summaryValid = $rawSummaryJson !== '' && json_last_error() === JSON_ERROR_NONE && is_array($decodedSummary);

        $rawStatementsJson = (string) ($row['merchant_statements_json'] ?? '');
        $decodedStatements = json_decode($rawStatementsJson, true);
        $statementsValid = $rawStatementsJson !== '' && json_last_error() === JSON_ERROR_NONE && is_array($decodedStatements);

        $record = $this->hydrateClosing(
            $row,
            is_array($decodedSummary) ? $decodedSummary : [],
            is_array($decodedStatements) ? $decodedStatements : [],
        );

        if (! $summaryValid || ! $statementsValid) {
            return [
                'record' => $record,
                'checksum_valid' => false,
                'hmac_valid' => false,
            ];
        }

        $expectedChecksum = $record->computeRecordChecksumSha256();
        $checksumValid = $record->recordChecksumSha256 !== '' && hash_equals($expectedChecksum, $record->recordChecksumSha256);

        $hmacValid = true;
        if ($this->hmacKey !== null) {
            $expectedHmac = $record->computeHmacSha256($this->hmacKey);
            $hmacValid = $record->hmacSha256 !== null && hash_equals($expectedHmac, $record->hmacSha256);
        }

        return [
            'record' => $record,
            'checksum_valid' => $checksumValid,
            'hmac_valid' => $hmacValid,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>|null  $decodedPayload
     */
    private function hydrateOperation(
        array $row,
        ?DurableOperationType $operationType = null,
        ?array $decodedPayload = null,
    ): DurableOperationRecord {
        if ($decodedPayload === null) {
            $parsed = json_decode((string) ($row['payload_json'] ?? '{}'), true);
            $decodedPayload = is_array($parsed) ? $parsed : [];
        }

        $resolvedType = $operationType
            ?? DurableOperationType::tryFrom((string) ($row['operation_type'] ?? ''))
            ?? DurableOperationType::SALE;

        return new DurableOperationRecord(
            shopId: (int) $row['shop_id'],
            branchId: $row['branch_id'] !== null ? (int) $row['branch_id'] : null,
            operationNumber: (string) $row['operation_number'],
            operationUuid: (string) $row['operation_uuid'],
            operationType: $resolvedType,
            sourceChannel: (string) $row['source_channel'],
            idempotencyKey: $row['idempotency_key'] !== null ? (string) $row['idempotency_key'] : null,
            requestHash: $row['request_hash'] !== null ? (string) $row['request_hash'] : null,
            originalInvoiceId: $row['original_invoice_id'] !== null ? (int) $row['original_invoice_id'] : null,
            invoiceNumber: (string) $row['invoice_number'],
            invoiceUuid: (string) $row['invoice_uuid'],
            receiptIdempotencyKey: (string) $row['receipt_idempotency_key'],
            businessPeriodId: $row['business_period_id'] !== null ? (int) $row['business_period_id'] : null,
            businessDate: $row['business_date'] !== null ? (string) $row['business_date'] : null,
            actorUserId: $row['actor_user_id'] !== null ? (int) $row['actor_user_id'] : null,
            treasuryId: (int) $row['treasury_id'],
            totalPiasters: (int) $row['total_piasters'],
            totalWeightMg: (int) $row['total_weight_mg'],
            payload: $decodedPayload,
            committedAt: (string) $row['committed_at'],
            checksumSha256: (string) ($row['checksum_sha256'] ?? ''),
            hmacSha256: $row['hmac_sha256'] !== null ? (string) $row['hmac_sha256'] : null,
        );
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>|null  $summary
     * @param  list<array<string, mixed>>|null  $statements
     */
    private function hydrateClosing(
        array $row,
        ?array $summary = null,
        ?array $statements = null,
    ): DurableClosingRecord {
        if ($summary === null) {
            $parsedSummary = json_decode((string) ($row['summary_json'] ?? '{}'), true);
            $summary = is_array($parsedSummary) ? $parsedSummary : [];
        }

        if ($statements === null) {
            $parsedStatements = json_decode((string) ($row['merchant_statements_json'] ?? '[]'), true);
            $statements = is_array($parsedStatements) ? $parsedStatements : [];
        }

        return new DurableClosingRecord(
            shopId: (int) $row['shop_id'],
            businessPeriodId: (int) $row['business_period_id'],
            periodNumber: (int) $row['period_number'],
            businessDate: (string) $row['business_date'],
            closedBy: $row['closed_by'] !== null ? (int) $row['closed_by'] : null,
            closedAt: (string) $row['closed_at'],
            journalEntriesCount: (int) $row['journal_entries_count'],
            invoicesCount: (int) $row['invoices_count'],
            invoicesTotalPiasters: (int) $row['invoices_total_piasters'],
            totalMerchantPayableGoldMg: (int) $row['total_merchant_payable_gold_mg'],
            totalMerchantPayableMoneyPiasters: (int) $row['total_merchant_payable_money_piasters'],
            summaryPayload: $summary,
            merchantStatements: $statements,
            snapshotChecksum: (string) $row['snapshot_checksum'],
            notes: $row['notes'] !== null ? (string) $row['notes'] : null,
            committedAt: (string) $row['committed_at'],
            recordChecksumSha256: (string) ($row['record_checksum_sha256'] ?? ''),
            hmacSha256: $row['hmac_sha256'] !== null ? (string) $row['hmac_sha256'] : null,
        );
    }
}
