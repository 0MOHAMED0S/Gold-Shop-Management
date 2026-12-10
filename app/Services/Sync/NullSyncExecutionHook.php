<?php

namespace App\Services\Sync;

use App\Contracts\Sync\SyncExecutionHook;
use App\Models\Invoice;
use App\Models\PosDevice;
use App\Models\SyncOperation;

class NullSyncExecutionHook implements SyncExecutionHook
{
    public function afterBatchReservationBeforePersist(int $shopId, int $deviceId, string $batchKey, string $leaseToken): void {}

    public function afterClaimBeforeExecution(SyncOperation $operation, PosDevice $device, string $leaseToken): void {}

    public function beforeSaleExecution(SyncOperation $operation, PosDevice $device, string $leaseToken): void {}

    public function afterSaleBeforeSyncCommit(SyncOperation $operation, Invoice $invoice): void {}
}
