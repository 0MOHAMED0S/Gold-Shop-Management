<?php

namespace App\Enums;

enum SyncOperationStatus: string
{
    case WAITING = 'waiting';
    case PROCESSING = 'processing';
    case SUCCEEDED = 'succeeded';
    case REJECTED = 'rejected';
    case RETRY_WAIT = 'retry_wait';
    case AWAITING_RESOLUTION = 'awaiting_resolution';

    public function isTerminal(): bool
    {
        return $this === self::SUCCEEDED || $this === self::REJECTED;
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
