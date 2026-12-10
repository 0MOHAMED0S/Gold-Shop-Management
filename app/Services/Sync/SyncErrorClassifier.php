<?php

namespace App\Services\Sync;

use App\Enums\SyncOperationStatus;
use App\Enums\SyncResolutionType;
use App\Exceptions\InactiveAccountException;
use App\Exceptions\InventoryException;
use App\Exceptions\LedgerException;
use App\Exceptions\RecoveryException;
use App\Exceptions\SaleException;
use App\Exceptions\SyncClosedPeriodException;
use App\Exceptions\SyncException;
use App\Exceptions\SyncTransientException;
use App\Exceptions\SyncTreasuryRetiredException;
use App\Exceptions\TenantContextException;
use App\Support\Sync\SyncErrorClassification;
use Throwable;

class SyncErrorClassifier
{
    public function classify(Throwable $e): SyncErrorClassification
    {
        if ($e instanceof SyncClosedPeriodException) {
            return new SyncErrorClassification(
                targetStatus: SyncOperationStatus::AWAITING_RESOLUTION,
                errorCode: 'ORIGINAL_BUSINESS_PERIOD_CLOSED',
                errorMessage: $this->truncate($e->getMessage()),
                resolutionType: SyncResolutionType::CLOSED_PERIOD,
                blockedBusinessPeriodId: $e->blockedBusinessPeriodId,
            );
        }

        if ($e instanceof SyncTreasuryRetiredException) {
            return new SyncErrorClassification(
                targetStatus: SyncOperationStatus::AWAITING_RESOLUTION,
                errorCode: 'TREASURY_RETIRED',
                errorMessage: $this->truncate($e->getMessage()),
                resolutionType: SyncResolutionType::TREASURY_RETIRED,
                blockedTreasuryId: $e->blockedTreasuryId,
            );
        }

        if ($e instanceof SaleException) {
            if ($e->isRetiredTreasury()) {
                return new SyncErrorClassification(
                    targetStatus: SyncOperationStatus::AWAITING_RESOLUTION,
                    errorCode: 'TREASURY_RETIRED',
                    errorMessage: $this->truncate(
                        "Operating treasury '".($e->blockedTreasuryCode() ?? '')."' has been permanently retired (soft-deleted) and requires explicit manual resolution."
                    ),
                    resolutionType: SyncResolutionType::TREASURY_RETIRED,
                    blockedTreasuryId: $e->blockedTreasuryId(),
                );
            }

            if ($e->errorCode === 'TREASURY_INACTIVE') {
                return new SyncErrorClassification(
                    targetStatus: SyncOperationStatus::RETRY_WAIT,
                    errorCode: 'TREASURY_INACTIVE',
                    errorMessage: $this->truncate($e->getMessage()),
                );
            }

            return new SyncErrorClassification(
                targetStatus: SyncOperationStatus::REJECTED,
                errorCode: $e->errorCode,
                errorMessage: $this->truncate($e->getMessage()),
            );
        }

        if ($e instanceof InventoryException) {
            return new SyncErrorClassification(
                targetStatus: SyncOperationStatus::REJECTED,
                errorCode: $e->errorCode,
                errorMessage: $this->truncate($e->getMessage()),
            );
        }

        // Q4: Employee deactivated mid-queue -> terminal REJECTED + cursor advances.
        if ($e instanceof InactiveAccountException) {
            return new SyncErrorClassification(
                targetStatus: SyncOperationStatus::REJECTED,
                errorCode: 'ACTOR_INACTIVE',
                errorMessage: $this->truncate($e->getMessage()),
            );
        }

        if ($e instanceof TenantContextException) {
            if ($e->errorCode === 'SHOP_INACTIVE') {
                return new SyncErrorClassification(
                    targetStatus: SyncOperationStatus::RETRY_WAIT,
                    errorCode: $e->errorCode,
                    errorMessage: $this->truncate($e->getMessage()),
                );
            }

            $code = $e->errorCode === 'BRANCH_ACCESS_DENIED'
                ? 'ACTOR_BRANCH_ACCESS_REVOKED'
                : $e->errorCode;

            return new SyncErrorClassification(
                targetStatus: SyncOperationStatus::REJECTED,
                errorCode: $code,
                errorMessage: $this->truncate($e->getMessage()),
            );
        }

        if ($e instanceof SyncException || $e instanceof RecoveryException) {
            return new SyncErrorClassification(
                targetStatus: SyncOperationStatus::REJECTED,
                errorCode: $e->errorCode,
                errorMessage: $this->truncate($e->getMessage()),
            );
        }

        if ($e instanceof LedgerException) {
            if (in_array($e->errorCode, ['NO_OPEN_BUSINESS_PERIOD', 'BUSINESS_PERIOD_CLOSED'], true)) {
                return new SyncErrorClassification(
                    targetStatus: SyncOperationStatus::RETRY_WAIT,
                    errorCode: 'TARGET_BUSINESS_PERIOD_NOT_OPEN',
                    errorMessage: $this->truncate($e->getMessage()),
                );
            }

            return new SyncErrorClassification(
                targetStatus: SyncOperationStatus::REJECTED,
                errorCode: $e->errorCode,
                errorMessage: $this->truncate($e->getMessage()),
            );
        }

        if ($e instanceof SyncTransientException) {
            return new SyncErrorClassification(
                targetStatus: SyncOperationStatus::RETRY_WAIT,
                errorCode: $e->errorCode,
                errorMessage: $this->truncate($e->getMessage()),
            );
        }

        return new SyncErrorClassification(
            targetStatus: SyncOperationStatus::RETRY_WAIT,
            errorCode: 'SYNC_TRANSIENT_FAILURE',
            errorMessage: $this->truncate($e->getMessage()),
        );
    }

    private function truncate(string $message): string
    {
        return mb_substr(trim($message), 0, 500);
    }
}
