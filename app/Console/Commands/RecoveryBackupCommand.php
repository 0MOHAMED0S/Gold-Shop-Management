<?php

namespace App\Console\Commands;

use App\Models\Shop;
use App\Services\Recovery\ShopBackupService;
use Illuminate\Console\Command;
use Throwable;

class RecoveryBackupCommand extends Command
{
    protected $signature = 'recovery:backup
        {--shop= : Target shop ID or shop code}
        {--snapshot= : Optional explicit snapshot ID}';

    protected $description = 'Capture a non-locking consistent tenant-scoped database backup snapshot for a single shop';

    public function handle(ShopBackupService $backupService): int
    {
        $shopIdentifier = trim((string) $this->option('shop'));
        if ($shopIdentifier === '') {
            $this->error('Option --shop=<id|code> is required.');

            return self::FAILURE;
        }

        $shop = $this->resolveShop($shopIdentifier);
        if ($shop === null) {
            $this->error("Shop '{$shopIdentifier}' was not found.");

            return self::FAILURE;
        }

        $snapshotId = $this->option('snapshot');
        $snapshotOpt = is_string($snapshotId) && trim($snapshotId) !== '' ? trim($snapshotId) : null;

        try {
            $manifest = $backupService->createBackup(
                shopId: (int) $shop->id,
                snapshotId: $snapshotOpt,
            );

            $this->line(json_encode([
                'status' => 'ok',
                'snapshot_id' => $manifest->snapshotId,
                'shop_id' => $manifest->shopId,
                'shop_code' => $manifest->shopCode,
                'snapshot_sha256' => $manifest->snapshotSha256,
                'total_rows' => array_sum($manifest->tableRowCounts),
                'operation_numbers_count' => count($manifest->operationNumbers),
                'captured_at' => $manifest->capturedAt,
                'snapshot_path' => $manifest->snapshotPath,
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function resolveShop(string $identifier): ?Shop
    {
        if (ctype_digit($identifier)) {
            return Shop::query()->find((int) $identifier);
        }

        return Shop::query()->where('code', strtoupper($identifier))->first();
    }
}
