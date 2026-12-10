<?php

namespace App\Services\Recovery;

use App\Exceptions\RecoveryException;
use App\Models\Shop;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Recovery\RecoveryPathGuard;
use App\Support\Recovery\TenantBackupManifest;
use App\Support\Recovery\TenantTableTopology;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Tenant-scoped, non-locking consistent snapshot backup service (Ticket 05 RECOVERY-001).
 *
 * Exports ONLY the target shop's row in `shops` and all 34 shop_id-partitioned domain tables,
 * strictly excluding global/framework tables, Phase 5 DR control-plane tables, and all other tenants.
 */
class ShopBackupService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    public function createBackup(
        int $shopId,
        ?string $snapshotId = null,
        ?User $actor = null,
    ): TenantBackupManifest {
        /** @var Shop $shop */
        $shop = Shop::query()->findOrFail($shopId);

        $effectiveSnapshotId = $snapshotId !== null && $snapshotId !== ''
            ? RecoveryPathGuard::assertSafeIdentifier($snapshotId, 'snapshot_id', 100)
            : 'snap_shop'.$shop->id.'_'.now()->utc()->format('Ymd_His').'_'.Str::lower(Str::random(8));

        [$snapshotData, $tableRowCounts, $operationNumbers, $meta] = $this->captureConsistentSnapshot($shop->id);

        $backupsRoot = (string) config('recovery.backups.path', storage_path('app/recovery-backups'));
        $targetDir = RecoveryPathGuard::resolveContainedDirectory(
            allowedRoot: $backupsRoot,
            relativeSegments: ['shop_'.$shop->id, $effectiveSnapshotId],
            createIfMissing: true,
        );

        if ($targetDir === null) {
            throw RecoveryException::invalidBackupPath();
        }

        $snapshotPath = RecoveryPathGuard::prepareContainedFileForWrite($targetDir, 'snapshot.json');
        $manifestPath = RecoveryPathGuard::prepareContainedFileForWrite($targetDir, 'manifest.json');

        $encodedSnapshot = json_encode($snapshotData, JSON_THROW_ON_ERROR);
        $snapshotSha256 = hash('sha256', $encodedSnapshot);

        $tmpSnapshot = $snapshotPath.'.tmp.'.Str::random(8);
        file_put_contents($tmpSnapshot, $encodedSnapshot);
        rename($tmpSnapshot, $snapshotPath);

        $manifest = new TenantBackupManifest(
            snapshotId: $effectiveSnapshotId,
            shopId: (int) $shop->id,
            shopCode: (string) $shop->code,
            hasBranches: (bool) $shop->has_branches,
            schemaMigrationCount: $meta['migration_count'],
            latestMigration: $meta['latest_migration'],
            dbEngineVersion: $meta['db_engine_version'],
            capturedAt: $meta['captured_at'],
            snapshotSha256: $snapshotSha256,
            tableRowCounts: $tableRowCounts,
            snapshotPath: $snapshotPath,
            manifestPath: $manifestPath,
            operationNumbers: $operationNumbers,
        );

        $tmpManifest = $manifestPath.'.tmp.'.Str::random(8);
        file_put_contents($tmpManifest, json_encode($manifest->toArray(), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        rename($tmpManifest, $manifestPath);

        $this->auditLogger->log(
            action: 'recovery.backup.created',
            auditable: $shop,
            shopId: (int) $shop->id,
            actor: $actor,
            newValues: [
                'snapshot_id' => $manifest->snapshotId,
                'snapshot_sha256' => $manifest->snapshotSha256,
                'total_tables' => count($tableRowCounts),
                'total_rows' => array_sum($tableRowCounts),
                'operation_numbers_count' => count($operationNumbers),
            ],
        );

        return $manifest;
    }

    /**
     * Load and cryptographically verify a tenant backup snapshot before any restore or inspection.
     *
     * @return array{manifest: TenantBackupManifest, data: array<string, mixed>}
     */
    public function loadVerifiedSnapshot(int $shopId, string $snapshotId): array
    {
        $safeId = RecoveryPathGuard::assertSafeIdentifier($snapshotId, 'snapshot_id', 128);
        $backupsRoot = (string) config('recovery.backups.path', storage_path('app/recovery-backups'));
        $targetDir = RecoveryPathGuard::resolveContainedDirectory(
            allowedRoot: $backupsRoot,
            relativeSegments: ['shop_'.$shopId, $safeId],
            createIfMissing: false,
        );

        if ($targetDir === null) {
            throw RecoveryException::backupNotFound($safeId);
        }

        $snapshotPath = RecoveryPathGuard::resolveContainedFile($targetDir, 'snapshot.json');
        $manifestPath = RecoveryPathGuard::resolveContainedFile($targetDir, 'manifest.json');

        if ($snapshotPath === null || $manifestPath === null) {
            throw RecoveryException::backupNotFound($safeId);
        }

        try {
            $manifestRaw = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw RecoveryException::backupChecksumMismatch($snapshotId);
        }

        if (! is_array($manifestRaw)) {
            throw RecoveryException::backupChecksumMismatch($snapshotId);
        }

        $manifest = TenantBackupManifest::fromArray($manifestRaw, $snapshotPath, $manifestPath);
        if ($manifest->shopId !== $shopId) {
            throw RecoveryException::backupShopMismatch($shopId, $manifest->shopId);
        }

        $actualSha = (string) hash_file('sha256', $snapshotPath);
        if ($manifest->snapshotSha256 === '' || ! hash_equals($manifest->snapshotSha256, $actualSha)) {
            throw RecoveryException::backupChecksumMismatch($snapshotId);
        }

        try {
            $data = json_decode((string) file_get_contents($snapshotPath), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw RecoveryException::backupChecksumMismatch($snapshotId);
        }

        if (! is_array($data) || (int) ($data['shop']['id'] ?? 0) !== $shopId) {
            throw RecoveryException::backupShopMismatch($shopId, (int) ($data['shop']['id'] ?? 0));
        }

        return [
            'manifest' => $manifest,
            'data' => $data,
        ];
    }

    /**
     * List verified backup manifests stored for a specific shop (strictly shop-scoped).
     *
     * @return list<TenantBackupManifest>
     */
    public function listBackupsForShop(int $shopId): array
    {
        $backupsRoot = (string) config('recovery.backups.path', storage_path('app/recovery-backups'));
        $shopDir = RecoveryPathGuard::resolveContainedDirectory(
            allowedRoot: $backupsRoot,
            relativeSegments: ['shop_'.$shopId],
            createIfMissing: false,
        );

        if ($shopDir === null) {
            return [];
        }

        $manifests = [];
        foreach (scandir($shopDir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || ! RecoveryPathGuard::isSafeIdentifier($entry, 128)) {
                continue;
            }

            try {
                $dir = RecoveryPathGuard::resolveContainedDirectory(
                    allowedRoot: $backupsRoot,
                    relativeSegments: ['shop_'.$shopId, $entry],
                    createIfMissing: false,
                );
                if ($dir === null) {
                    continue;
                }

                $manifestPath = RecoveryPathGuard::resolveContainedFile($dir, 'manifest.json');
                $snapshotPath = RecoveryPathGuard::resolveContainedFile($dir, 'snapshot.json');
                if ($manifestPath === null || $snapshotPath === null) {
                    continue;
                }

                $raw = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
                if (is_array($raw) && (int) ($raw['shop_id'] ?? 0) === $shopId) {
                    $manifests[] = TenantBackupManifest::fromArray($raw, $snapshotPath, $manifestPath);
                }
            } catch (Throwable) {
                continue;
            }
        }

        usort(
            $manifests,
            static fn (TenantBackupManifest $a, TenantBackupManifest $b): int => strcmp($b->capturedAt, $a->capturedAt)
        );

        return $manifests;
    }

    /**
     * Capture a consistent read-only snapshot strictly scoped to $shopId without acquiring write locks.
     *
     * @return array{0: array<string, mixed>, 1: array<string, int>, 2: list<string>, 3: array{migration_count: int, latest_migration: ?string, db_engine_version: string, captured_at: string}}
     */
    private function captureConsistentSnapshot(int $shopId): array
    {
        $startedManualConsistentTx = false;
        if (DB::transactionLevel() === 0) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            DB::statement('START TRANSACTION WITH CONSISTENT SNAPSHOT');
            $startedManualConsistentTx = true;
        }

        try {
            $shopRow = DB::table('shops')->where('id', $shopId)->first();
            if ($shopRow === null) {
                throw RecoveryException::backupNotFound("shop#{$shopId}");
            }

            $tablesData = [];
            $tableRowCounts = [];
            $operationNumbers = [];

            foreach (TenantTableTopology::restoreOrder() as $table) {
                $generatedCols = TenantTableTopology::generatedColumnsForTable($table);
                $rows = DB::table($table)
                    ->where('shop_id', $shopId)
                    ->orderBy('id')
                    ->get();

                $serializedRows = [];
                foreach ($rows as $rowObj) {
                    $rowArr = (array) $rowObj;
                    foreach ($generatedCols as $genCol) {
                        unset($rowArr[$genCol]);
                    }
                    $serializedRows[] = $rowArr;

                    if ($table === 'invoices') {
                        $opNum = $rowArr['operation_number'] ?? $rowArr['invoice_number'] ?? null;
                        if (is_string($opNum) && trim($opNum) !== '') {
                            $operationNumbers[] = strtoupper(trim($opNum));
                        }
                    }
                }

                $tablesData[$table] = $serializedRows;
                $tableRowCounts[$table] = count($serializedRows);
            }

            $operationNumbers = array_values(array_unique($operationNumbers));
            sort($operationNumbers, SORT_STRING);

            $migrationCount = (int) DB::table('migrations')->count();
            $latestMigration = DB::table('migrations')->orderByDesc('id')->value('migration');
            $dbVersionRow = DB::selectOne('SELECT VERSION() AS ver');
            $dbVersion = (string) ($dbVersionRow->ver ?? 'unknown');
            $capturedAt = now()->utc()->toIso8601String();

            $snapshotData = [
                'schema_version' => 1,
                'captured_at' => $capturedAt,
                'db_engine_version' => $dbVersion,
                'schema_migration_count' => $migrationCount,
                'latest_migration' => $latestMigration !== null ? (string) $latestMigration : null,
                'shop' => (array) $shopRow,
                'tables' => $tablesData,
            ];

            if ($startedManualConsistentTx) {
                DB::statement('COMMIT');
                $startedManualConsistentTx = false;
            }

            return [
                $snapshotData,
                $tableRowCounts,
                $operationNumbers,
                [
                    'migration_count' => $migrationCount,
                    'latest_migration' => $latestMigration !== null ? (string) $latestMigration : null,
                    'db_engine_version' => $dbVersion,
                    'captured_at' => $capturedAt,
                ],
            ];
        } catch (Throwable $e) {
            if ($startedManualConsistentTx) {
                try {
                    DB::statement('ROLLBACK');
                } catch (Throwable) {
                    // ignore rollback failure on read-only snapshot
                }
            }
            throw $e;
        }
    }
}
