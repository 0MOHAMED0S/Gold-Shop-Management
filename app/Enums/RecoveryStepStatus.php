<?php

namespace App\Enums;

enum RecoveryStepStatus: string
{
    case PENDING = 'pending';
    case IN_PROGRESS = 'in_progress';
    case COMPLETED = 'completed';
    case SKIPPED = 'skipped';
    case FAILED = 'failed';

    public function isFinished(): bool
    {
        return in_array($this, [self::COMPLETED, self::SKIPPED], true);
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
