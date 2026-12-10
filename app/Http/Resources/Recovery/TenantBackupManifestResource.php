<?php

namespace App\Http\Resources\Recovery;

use App\Support\Recovery\TenantBackupManifest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TenantBackupManifest
 */
class TenantBackupManifestResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var TenantBackupManifest $manifest */
        $manifest = $this->resource;

        return [
            'snapshot_id' => $manifest->snapshotId,
            'shop_id' => $manifest->shopId,
            'shop_code' => $manifest->shopCode,
            'has_branches' => $manifest->hasBranches,
            'schema_migration_count' => $manifest->schemaMigrationCount,
            'latest_migration' => $manifest->latestMigration,
            'db_engine_version' => $manifest->dbEngineVersion,
            'captured_at' => $manifest->capturedAt,
            'snapshot_sha256' => $manifest->snapshotSha256,
            'table_row_counts' => $manifest->tableRowCounts,
            'total_rows' => array_sum($manifest->tableRowCounts),
            'operation_numbers' => $manifest->operationNumbers,
        ];
    }
}
