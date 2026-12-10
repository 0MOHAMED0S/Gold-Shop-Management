<?php

namespace App\Enums;

enum RecoveryDiscrepancyStatus: string
{
    case MANUAL_REVIEW_REQUIRED = 'manual_review_required';
    case REVIEWED_ACKNOWLEDGED = 'reviewed_acknowledged';
    case RESOLVED = 'resolved';

    public function canTransitionTo(self $next): bool
    {
        return match ($this) {
            self::MANUAL_REVIEW_REQUIRED => in_array($next, [self::REVIEWED_ACKNOWLEDGED, self::RESOLVED], true),
            self::REVIEWED_ACKNOWLEDGED => $next === self::RESOLVED,
            self::RESOLVED => false,
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
