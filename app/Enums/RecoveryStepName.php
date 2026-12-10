<?php

namespace App\Enums;

enum RecoveryStepName: string
{
    case RESTORE_CLEANUP = 'restore_cleanup';
    case RESTORE_TABLE = 'restore_table';
    case RESTORE_FINALIZE = 'restore_finalize';
    case VALIDATE_SOURCES = 'validate_sources';
    case REPLAY_OP = 'replay_op';
    case RECONCILE_RECEIPT = 'reconcile_receipt';
    case DELIVER_PENDING_RECEIPT = 'deliver_pending_receipt';
    case CLOSE_PERIOD = 'close_period';
    case VERIFY_RECONCILIATION = 'verify_reconciliation';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
