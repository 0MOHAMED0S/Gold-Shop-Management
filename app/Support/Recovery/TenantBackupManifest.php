<?php

namespace App\Support\Recovery;

final readonly class TenantBackupManifest
{
    /**
     * @param  array<string, int>  $tableRowCounts
     * @param  list<string>  $operationNumbers
     */
    public function __construct(
        public string $snapshotId,
        public int $shopId,
        public string $shopCode,
        public bool $hasBranches,
        public int $schemaMigrationCount,
        public ?string $latestMigration,
        public string $dbEngineVersion,
        public string $capturedAt,
        public string $snapshotSha256,
        public array $tableRowCounts,
        public string $snapshotPath,
        public string $manifestPath,
        public array $operationNumbers = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'schema_version' => 1,
            'snapshot_id' => $this->snapshotId,
            'shop_id' => $this->shopId,
            'shop_code' => $this->shopCode,
            'has_branches' => $this->hasBranches,
            'schema_migration_count' => $this->schemaMigrationCount,
            'latest_migration' => $this->latestMigration,
            'db_engine_version' => $this->dbEngineVersion,
            'captured_at' => $this->capturedAt,
            'snapshot_sha256' => $this->snapshotSha256,
            'table_row_counts' => $this->tableRowCounts,
            'operation_numbers' => $this->operationNumbers,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, string $snapshotPath, string $manifestPath): self
    {
        $counts = [];
        foreach (is_array($data['table_row_counts'] ?? null) ? $data['table_row_counts'] : [] as $table => $count) {
            $counts[(string) $table] = (int) $count;
        }

        $opNumbers = [];
        foreach (is_array($data['operation_numbers'] ?? null) ? $data['operation_numbers'] : [] as $opNum) {
            if (is_string($opNum) && trim($opNum) !== '') {
                $opNumbers[] = strtoupper(trim($opNum));
            }
        }
        $opNumbers = array_values(array_unique($opNumbers));
        sort($opNumbers, SORT_STRING);

        return new self(
            snapshotId: (string) ($data['snapshot_id'] ?? ''),
            shopId: (int) ($data['shop_id'] ?? 0),
            shopCode: (string) ($data['shop_code'] ?? ''),
            hasBranches: (bool) ($data['has_branches'] ?? false),
            schemaMigrationCount: (int) ($data['schema_migration_count'] ?? 0),
            latestMigration: isset($data['latest_migration']) ? (string) $data['latest_migration'] : null,
            dbEngineVersion: (string) ($data['db_engine_version'] ?? ''),
            capturedAt: (string) ($data['captured_at'] ?? ''),
            snapshotSha256: (string) ($data['snapshot_sha256'] ?? ''),
            tableRowCounts: $counts,
            snapshotPath: $snapshotPath,
            manifestPath: $manifestPath,
            operationNumbers: $opNumbers,
        );
    }
}
