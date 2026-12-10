<?php

namespace App\Support\Sync;

use App\Enums\SyncOperationStatus;
use App\Enums\SyncResolutionType;

final readonly class SyncErrorClassification
{
    public function __construct(
        public SyncOperationStatus $targetStatus,
        public string $errorCode,
        public string $errorMessage,
        public ?SyncResolutionType $resolutionType = null,
        public ?int $blockedBusinessPeriodId = null,
        public ?int $blockedTreasuryId = null,
    ) {}

    public function advancesCursor(): bool
    {
        return $this->targetStatus === SyncOperationStatus::REJECTED;
    }
}
