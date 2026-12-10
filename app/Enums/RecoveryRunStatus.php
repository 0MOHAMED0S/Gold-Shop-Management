<?php

namespace App\Enums;

enum RecoveryRunStatus: string
{
    case STARTED = 'started';
    case VALIDATING_SOURCES = 'validating_sources';
    case REPLAYING_OPS = 'replaying_ops';
    case RECONCILING_RECEIPTS = 'reconciling_receipts';
    case DELIVERING_PENDING_RECEIPTS = 'delivering_pending_receipts';
    case CLOSING_PERIOD = 'closing_period';
    case VERIFYING_RECONCILIATION = 'verifying_reconciliation';
    case COMPLETED = 'completed';
    case COMPLETED_WITH_DISCREPANCIES = 'completed_with_discrepancies';
    case FAILED = 'failed';

    public function isTerminal(): bool
    {
        return in_array($this, [
            self::COMPLETED,
            self::COMPLETED_WITH_DISCREPANCIES,
            self::FAILED,
        ], true);
    }

    public function isActive(): bool
    {
        return ! $this->isTerminal();
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
