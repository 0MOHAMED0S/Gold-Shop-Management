<?php

namespace App\Console\Commands;

use App\Models\Shop;
use App\Services\Recovery\DurableStoreMaintenanceService;
use Illuminate\Console\Command;
use Throwable;

class RecoveryDurableStoreVerifyCommand extends Command
{
    protected $signature = 'recovery:durable-store-verify
        {--shop= : Optional shop ID or shop code filter}';

    protected $description = 'Verify SQLite WAL durable operation store health (PRAGMA integrity_check + row-level SHA-256/HMAC checksums) (DR-Q1)';

    public function handle(DurableStoreMaintenanceService $maintenanceService): int
    {
        $shopId = null;
        $shopOpt = trim((string) $this->option('shop'));
        if ($shopOpt !== '') {
            $shop = ctype_digit($shopOpt)
                ? Shop::query()->find((int) $shopOpt)
                : Shop::query()->where('code', strtoupper($shopOpt))->first();

            if ($shop === null) {
                $this->error("Shop '{$shopOpt}' was not found.");

                return self::FAILURE;
            }
            $shopId = (int) $shop->id;
        }

        try {
            $report = $maintenanceService->verify(
                shopId: $shopId,
                recordAudit: true,
            );

            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return ($report['healthy'] ?? false) ? self::SUCCESS : self::FAILURE;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
