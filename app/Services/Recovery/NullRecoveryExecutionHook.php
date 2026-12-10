<?php

namespace App\Services\Recovery;

use App\Contracts\Recovery\RecoveryExecutionHook;
use App\Models\RecoveryRun;
use App\Support\Recovery\DurableOperationRecord;

class NullRecoveryExecutionHook implements RecoveryExecutionHook
{
    public function beforeReplayOperation(RecoveryRun $run, DurableOperationRecord $operation): void {}

    public function afterReplayOperation(RecoveryRun $run, DurableOperationRecord $operation): void {}

    public function afterReceiptReconciliationBeforePendingDelivery(RecoveryRun $run): void {}

    public function beforeClosePeriod(RecoveryRun $run, int $periodNumber): void {}
}
