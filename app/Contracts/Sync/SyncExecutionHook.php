<?php

namespace App\Contracts\Sync;

use App\Models\Invoice;
use App\Models\PosDevice;
use App\Models\SyncOperation;

interface SyncExecutionHook
{
    /**
     * Invoked AFTER an atomic batch Idempotency-Key reservation ('processing') commits and BEFORE
     * per-operation sync_operations persistence begins (enables deterministic concurrency & crash-recovery tests).
     */
    public function afterBatchReservationBeforePersist(int $shopId, int $deviceId, string $batchKey, string $leaseToken): void;

    /**
     * Invoked AFTER Claim TX #1 commits status='processing' and BEFORE Execution TX #2 starts.
     */
    public function afterClaimBeforeExecution(SyncOperation $operation, PosDevice $device, string $leaseToken): void;

    /**
     * Invoked inside Execution TX #2 AFTER pre-execution fencing/actor checks and BEFORE SaleService runs.
     */
    public function beforeSaleExecution(SyncOperation $operation, PosDevice $device, string $leaseToken): void;

    /**
     * Invoked inside Execution TX #2 AFTER SaleService + Receipt Outbox insert and BEFORE TX #2 commits.
     */
    public function afterSaleBeforeSyncCommit(SyncOperation $operation, Invoice $invoice): void;
}
