<?php

namespace App\Exceptions;

class RecoveryException extends DomainException
{
    public static function recoveryAlreadyInProgress(int $shopId): self
    {
        return new self(
            message: "A disaster recovery run is already actively executing for shop #{$shopId}.",
            errorCode: 'RECOVERY_ALREADY_IN_PROGRESS',
            statusCode: 409,
        );
    }

    public static function recoveryLeaseLost(int $shopId): self
    {
        return new self(
            message: "The active disaster recovery lease for shop #{$shopId} has expired or been reclaimed by another worker.",
            errorCode: 'RECOVERY_LEASE_LOST',
            statusCode: 409,
        );
    }

    public static function unsupportedRecoveryRunType(string $runKey): self
    {
        return new self(
            message: "Recovery run '{$runKey}' is not a resumable cross-source recovery run.",
            errorCode: 'UNSUPPORTED_RECOVERY_RUN_TYPE',
            statusCode: 422,
        );
    }

    public static function invalidBackupIdentifier(string $fieldName = 'snapshot_id'): self
    {
        return new self(
            message: "The {$fieldName} value contains invalid or unsafe path characters.",
            errorCode: 'INVALID_BACKUP_IDENTIFIER',
            statusCode: 422,
        );
    }

    public static function invalidBackupPath(): self
    {
        return new self(
            message: 'The requested backup location is invalid or outside the configured backup storage root.',
            errorCode: 'INVALID_BACKUP_PATH',
            statusCode: 422,
        );
    }

    public static function durableStoreUnavailableOrCorrupted(string $reason): self
    {
        return new self(
            message: 'Separate durable operation store is unavailable or failed integrity verification: '.$reason,
            errorCode: 'DURABLE_STORE_UNAVAILABLE_OR_CORRUPTED',
            statusCode: 503,
        );
    }

    public static function durableLogCorrupted(string $reason, array $details = []): self
    {
        return new self(
            message: 'Durable operation log integrity verification failed: '.$reason,
            errorCode: 'DURABLE_LOG_CORRUPTED',
            statusCode: 409,
            details: $details,
        );
    }

    public static function backupNotFound(string $snapshotId): self
    {
        return new self(
            message: "Tenant backup snapshot '{$snapshotId}' could not be found.",
            errorCode: 'BACKUP_SNAPSHOT_NOT_FOUND',
            statusCode: 404,
        );
    }

    public static function backupChecksumMismatch(string $snapshotId): self
    {
        return new self(
            message: "Tenant backup snapshot '{$snapshotId}' failed SHA-256 integrity verification.",
            errorCode: 'BACKUP_CHECKSUM_MISMATCH',
            statusCode: 409,
        );
    }

    public static function backupShopMismatch(int $expectedShopId, int $actualShopId): self
    {
        return new self(
            message: "Tenant backup snapshot belongs to shop #{$actualShopId}, not target shop #{$expectedShopId}.",
            errorCode: 'RECOVERY_SHOP_MISMATCH',
            statusCode: 409,
        );
    }

    public static function backupForeignPrimaryKeyCollision(string $table, int $primaryKey, int $occupyingShopId): self
    {
        return new self(
            message: "Refusing to overwrite foreign tenant (shop #{$occupyingShopId}) row with primary key #{$primaryKey} in table '{$table}'.",
            errorCode: 'BACKUP_PK_COLLISION_FOREIGN_TENANT',
            statusCode: 409,
        );
    }

    public static function restoreBlockedInProduction(string $reason): self
    {
        return new self(
            message: 'Destructive tenant restore blocked by production safety guard: '.$reason,
            errorCode: 'RESTORE_BLOCKED_IN_PRODUCTION',
            statusCode: 403,
        );
    }

    public static function operationNumberAlreadyExists(string $operationNumber): self
    {
        return new self(
            message: "Operation number '{$operationNumber}' already exists in this shop.",
            errorCode: 'OPERATION_NUMBER_ALREADY_EXISTS',
            statusCode: 409,
        );
    }

    public static function invalidDiscrepancyTransition(string $currentStatus, string $requestedStatus): self
    {
        return new self(
            message: "Cannot transition recovery discrepancy from '{$currentStatus}' to '{$requestedStatus}'.",
            errorCode: 'INVALID_DISCREPANCY_TRANSITION',
            statusCode: 409,
        );
    }

    public static function idRemapConflict(string $entity, int $oldId, int $existingNewId, int $requestedNewId): self
    {
        return new self(
            message: "Conflicting ID remap for {$entity}#{$oldId}: already mapped to #{$existingNewId}, cannot remap to #{$requestedNewId}.",
            errorCode: 'RECOVERY_ID_REMAP_CONFLICT',
            statusCode: 409,
        );
    }
}
