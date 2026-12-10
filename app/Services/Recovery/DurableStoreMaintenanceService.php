<?php

namespace App\Services\Recovery;

use App\Contracts\Recovery\DurableOperationStore;
use App\Exceptions\RecoveryException;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Recovery\RecoveryPathGuard;
use Illuminate\Support\Str;
use PDO;
use Throwable;

/**
 * DR-Q1: Independent online backup and integrity verification for the SQLite WAL durable operation store.
 */
class DurableStoreMaintenanceService
{
    public function __construct(
        private readonly DurableOperationStore $store,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Verify SQLite file health (PRAGMA integrity_check) and row-level SHA-256/HMAC checksums.
     *
     * @return array<string, mixed>
     */
    public function verify(?int $shopId = null, ?User $actor = null, bool $recordAudit = false): array
    {
        $report = $this->store->verifyIntegrity($shopId);

        if ($recordAudit) {
            $this->auditLogger->log(
                action: 'recovery.durable_store.verified',
                shopId: $shopId,
                actor: $actor,
                newValues: [
                    'healthy' => $report['healthy'],
                    'integrity_check' => $report['integrity_check'],
                    'checked_operations' => $report['checked_operations'],
                    'checked_closings' => $report['checked_closings'],
                    'corrupted_operations_count' => count($report['corrupted_operations']),
                    'corrupted_closings_count' => count($report['corrupted_closings']),
                ],
            );
        }

        return $report;
    }

    /**
     * Create an independent transactionally consistent online backup of the SQLite WAL durable store.
     * Refuses to back up a missing or corrupted store (fail-closed).
     *
     * @return array{
     *     backup_id: string,
     *     source_path: string,
     *     backup_file: string,
     *     manifest_file: string,
     *     sha256: string,
     *     bytes: int,
     *     checked_operations: int,
     *     checked_closings: int,
     *     captured_at: string
     * }
     */
    public function backup(?string $backupId = null, ?User $actor = null, bool $recordAudit = false): array
    {
        $verification = $this->store->verifyIntegrity();
        if (! $verification['healthy']) {
            throw RecoveryException::durableStoreUnavailableOrCorrupted(
                (string) ($verification['error'] ?? 'Refusing to back up unhealthy durable store.')
            );
        }

        $effectiveBackupId = $backupId !== null && $backupId !== ''
            ? RecoveryPathGuard::assertSafeIdentifier($backupId, 'backup_id', 100)
            : 'durable_'.now()->utc()->format('Ymd_His').'_'.Str::lower(Str::random(8));

        $backupsRoot = (string) config('recovery.backups.path', storage_path('app/recovery-backups'));
        $targetDir = RecoveryPathGuard::resolveContainedDirectory(
            allowedRoot: $backupsRoot,
            relativeSegments: ['durable-store', $effectiveBackupId],
            createIfMissing: true,
        );

        if ($targetDir === null) {
            throw RecoveryException::invalidBackupPath();
        }

        $sourcePath = $this->store->getStoragePath();
        $backupFile = RecoveryPathGuard::prepareContainedFileForWrite($targetDir, 'durable_operations.sqlite');
        $manifestFile = RecoveryPathGuard::prepareContainedFileForWrite($targetDir, 'manifest.json');

        if (is_file($backupFile)) {
            unlink($backupFile);
        }

        $this->executeConsistentSqliteSnapshot($sourcePath, $backupFile);

        // Verify the backed-up SQLite snapshot itself passes PRAGMA integrity_check!
        $backupPdo = new PDO('sqlite:'.$backupFile, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $backupIntegrity = strtolower(trim((string) $backupPdo->query('PRAGMA integrity_check')->fetchColumn()));
        $backupPdo = null;

        if ($backupIntegrity !== 'ok') {
            throw RecoveryException::durableStoreUnavailableOrCorrupted(
                "Backed-up SQLite snapshot failed PRAGMA integrity_check: {$backupIntegrity}"
            );
        }

        $sha256 = (string) hash_file('sha256', $backupFile);
        $bytes = (int) filesize($backupFile);
        $capturedAt = now()->utc()->toIso8601String();

        $manifest = [
            'schema_version' => 1,
            'backup_id' => $effectiveBackupId,
            'captured_at' => $capturedAt,
            'sha256' => $sha256,
            'bytes' => $bytes,
            'checked_operations' => $verification['checked_operations'],
            'checked_closings' => $verification['checked_closings'],
            'integrity_check' => 'ok',
        ];

        $tmpManifest = $manifestFile.'.tmp.'.Str::random(8);
        file_put_contents($tmpManifest, json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        rename($tmpManifest, $manifestFile);

        if ($recordAudit) {
            $this->auditLogger->log(
                action: 'recovery.durable_store.backed_up',
                actor: $actor,
                newValues: [
                    'backup_id' => $effectiveBackupId,
                    'sha256' => $sha256,
                    'bytes' => $bytes,
                    'checked_operations' => $verification['checked_operations'],
                    'checked_closings' => $verification['checked_closings'],
                ],
            );
        }

        return [
            'backup_id' => $effectiveBackupId,
            'source_path' => $sourcePath,
            'backup_file' => $backupFile,
            'manifest_file' => $manifestFile,
            'sha256' => $sha256,
            'bytes' => $bytes,
            'checked_operations' => $verification['checked_operations'],
            'checked_closings' => $verification['checked_closings'],
            'captured_at' => $capturedAt,
        ];
    }

    /**
     * Verify a previously created SQLite durable store backup against its manifest SHA-256 & integrity_check.
     *
     * @return array{valid: bool, sha256_match: bool, integrity_check: string, error: ?string}
     */
    public function verifyBackup(string $backupDir): array
    {
        $backupsRoot = (string) config('recovery.backups.path', storage_path('app/recovery-backups'));
        $canonicalDir = RecoveryPathGuard::resolveExistingDirectoryWithinRoot($backupsRoot, $backupDir);

        if ($canonicalDir === null) {
            return [
                'valid' => false,
                'sha256_match' => false,
                'integrity_check' => 'missing_files',
                'error' => 'Backup file or manifest.json is missing.',
            ];
        }

        $backupFile = RecoveryPathGuard::resolveContainedFile($canonicalDir, 'durable_operations.sqlite');
        $manifestFile = RecoveryPathGuard::resolveContainedFile($canonicalDir, 'manifest.json');

        if ($backupFile === null || $manifestFile === null) {
            return [
                'valid' => false,
                'sha256_match' => false,
                'integrity_check' => 'missing_files',
                'error' => 'Backup file or manifest.json is missing.',
            ];
        }

        try {
            $manifest = json_decode((string) file_get_contents($manifestFile), true, 512, JSON_THROW_ON_ERROR);
            $expectedSha = (string) ($manifest['sha256'] ?? '');
            $actualSha = (string) hash_file('sha256', $backupFile);
            $shaMatch = $expectedSha !== '' && hash_equals($expectedSha, $actualSha);

            $pdo = new PDO('sqlite:'.$backupFile, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $integrity = strtolower(trim((string) $pdo->query('PRAGMA integrity_check')->fetchColumn()));
            $pdo = null;

            $valid = $shaMatch && $integrity === 'ok';

            return [
                'valid' => $valid,
                'sha256_match' => $shaMatch,
                'integrity_check' => $integrity,
                'error' => $valid ? null : 'SQLite durable store backup failed SHA-256 or PRAGMA integrity_check.',
            ];
        } catch (RecoveryException $e) {
            throw $e;
        } catch (Throwable) {
            return [
                'valid' => false,
                'sha256_match' => false,
                'integrity_check' => 'error',
                'error' => 'SQLite durable store backup verification failed.',
            ];
        }
    }

    private function executeConsistentSqliteSnapshot(string $sourcePath, string $backupFile): void
    {
        $pdo = new PDO('sqlite:'.$sourcePath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 5,
        ]);
        $pdo->exec('PRAGMA busy_timeout = 5000;');

        try {
            $escapedPath = str_replace("'", "''", $backupFile);
            $pdo->exec("VACUUM INTO '{$escapedPath}'");
        } catch (Throwable) {
            // Fallback for SQLite builds without VACUUM INTO: checkpoint WAL under write lock & copy atomically.
            $pdo->exec('BEGIN IMMEDIATE');
            try {
                $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');
                $tmpCopy = $backupFile.'.tmp.'.Str::random(8);
                if (! copy($sourcePath, $tmpCopy)) {
                    throw RecoveryException::durableStoreUnavailableOrCorrupted('Failed to copy SQLite store during fallback backup.');
                }
                rename($tmpCopy, $backupFile);
                $pdo->exec('COMMIT');
            } catch (Throwable $fallbackError) {
                if ($pdo->inTransaction()) {
                    $pdo->exec('ROLLBACK');
                }
                throw RecoveryException::durableStoreUnavailableOrCorrupted($fallbackError->getMessage());
            }
        } finally {
            $pdo = null;
        }
    }
}
