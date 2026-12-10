<?php

namespace App\Contracts\Recovery;

use App\Support\Recovery\DurableClosingRecord;
use App\Support\Recovery\DurableOperationRecord;

/**
 * Append-only separate durable storage contract for approved cashier operations
 * and daily period closings (Ticket 05 RECOVERY-002, DR-Q1, DR-Q6).
 *
 * Strictly append-only: production code never exposes destructive delete methods.
 */
interface DurableOperationStore
{
    public function getStoragePath(): string;

    /**
     * Initialize storage schema if not yet present (safe/idempotent).
     */
    public function initialize(): void;

    /**
     * Durably append an approved committed cashier sale operation (idempotent per shop+operation_number).
     */
    public function appendOperation(DurableOperationRecord $record): DurableOperationRecord;

    /**
     * Durably append an approved committed daily closing record (idempotent per shop+business_period_id).
     */
    public function appendDailyClosing(DurableClosingRecord $record): DurableClosingRecord;

    /**
     * Verify store presence, physical readability, SQLite PRAGMA integrity_check,
     * schema validity, and row-level SHA-256 / HMAC checksums.
     *
     * @return array{
     *     healthy: bool,
     *     structurally_valid: bool,
     *     exists: bool,
     *     integrity_check: string,
     *     checked_operations: int,
     *     checked_closings: int,
     *     corrupted_operations: list<array<string, mixed>>,
     *     corrupted_closings: list<array<string, mixed>>,
     *     error: ?string
     * }
     */
    public function verifyIntegrity(?int $shopId = null): array;

    /**
     * Read all durable cashier operations for a shop, including per-row integrity status.
     * Fails closed (throws RecoveryException) if the store file is missing or physically corrupted.
     *
     * @return list<array{record: DurableOperationRecord, checksum_valid: bool, hmac_valid: bool}>
     */
    public function listOperationsForShop(int $shopId): array;

    /**
     * Find a single durable cashier operation for a shop by operation_number.
     * Fails closed if the store file is missing or physically corrupted.
     *
     * @return array{record: DurableOperationRecord, checksum_valid: bool, hmac_valid: bool}|null
     */
    public function findOperationByNumber(int $shopId, string $operationNumber): ?array;

    /**
     * Read all durable daily closings for a shop, including per-row integrity status.
     * Fails closed if the store file is missing or physically corrupted.
     *
     * @return list<array{record: DurableClosingRecord, checksum_valid: bool, hmac_valid: bool}>
     */
    public function listDailyClosingsForShop(int $shopId): array;
}
