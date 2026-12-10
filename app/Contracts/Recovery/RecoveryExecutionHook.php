<?php

namespace App\Contracts\Recovery;

use App\Models\RecoveryRun;
use App\Support\Recovery\DurableOperationRecord;

/**
 * Deterministic test seam for simulating mid-recovery crashes/interruptions
 * and concurrency pauses cleanly without sleeps.
 */
interface RecoveryExecutionHook
{
    public function beforeReplayOperation(RecoveryRun $run, DurableOperationRecord $operation): void;

    public function afterReplayOperation(RecoveryRun $run, DurableOperationRecord $operation): void;

    public function afterReceiptReconciliationBeforePendingDelivery(RecoveryRun $run): void;

    public function beforeClosePeriod(RecoveryRun $run, int $periodNumber): void;
}
