<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Models\Shop;
use App\Services\Recovery\DurableOperationBackfillService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Operational catch-up command for the documented non-XA MySQL-commit-to-SQLite-WAL crash window.
 *
 * Idempotently backfills missing committed cashier operations (invoices) and daily closings
 * into the independent SQLite WAL durable store without mutating any primary financial tables.
 */
class RecoveryBackfillCommand extends Command
{
    protected $signature = 'recovery:backfill
        {--shop= : Target shop ID or shop code (mutually exclusive with --all)}
        {--all : Scan and backfill all eligible shops sequentially with strict tenant isolation}
        {--branch= : Optional branch ID or branch code filter (valid only with --shop on a branched shop)}
        {--dry-run : Inspect missing durable records without writing to or creating the SQLite durable store}
        {--include-inactive : Include suspended and archived shops when running with --all}
        {--lock-timeout=0 : Seconds to wait for per-shop concurrency lock (0 = non-blocking)}';

    protected $description = 'Safely backfill missing committed cashier operations and daily closings into the SQLite WAL durable store';

    public function handle(DurableOperationBackfillService $backfillService): int
    {
        $shopOpt = trim((string) ($this->option('shop') ?? ''));
        $all = (bool) $this->option('all');
        $branchOpt = trim((string) ($this->option('branch') ?? ''));
        $dryRun = (bool) $this->option('dry-run');
        $includeInactive = (bool) $this->option('include-inactive');
        $lockTimeoutRaw = trim((string) ($this->option('lock-timeout') ?? '0'));

        if ($shopOpt === '' && ! $all) {
            $this->error('Either --shop=<id|code> or --all is required.');

            return self::FAILURE;
        }

        if ($shopOpt !== '' && $all) {
            $this->error('Options --shop and --all are mutually exclusive.');

            return self::FAILURE;
        }

        if ($branchOpt !== '' && $shopOpt === '') {
            $this->error('Option --branch requires --shop=<id|code>.');

            return self::FAILURE;
        }

        if ($lockTimeoutRaw === '' || ! ctype_digit($lockTimeoutRaw)) {
            $this->error('Option --lock-timeout must be a non-negative integer.');

            return self::FAILURE;
        }

        $lockTimeout = (int) $lockTimeoutRaw;

        try {
            if ($all) {
                $report = $backfillService->backfillAllEligibleShops(
                    dryRun: $dryRun,
                    includeInactive: $includeInactive,
                    lockTimeoutSeconds: $lockTimeout,
                );
            } else {
                $shop = $this->resolveShop($shopOpt);
                if ($shop === null) {
                    $this->error("Shop '{$shopOpt}' was not found.");

                    return self::FAILURE;
                }

                $branch = null;
                if ($branchOpt !== '') {
                    if (! $shop->has_branches) {
                        $this->error("Shop '{$shop->code}' is branchless and does not support --branch filtering.");

                        return self::FAILURE;
                    }

                    $branch = $this->resolveBranchForShop((int) $shop->id, $branchOpt);
                    if ($branch === null) {
                        $this->error("Branch '{$branchOpt}' was not found for shop '{$shop->code}'.");

                        return self::FAILURE;
                    }
                }

                $report = $backfillService->backfillShop(
                    shop: $shop,
                    dryRun: $dryRun,
                    branch: $branch,
                    lockTimeoutSeconds: $lockTimeout,
                );
            }

            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            if (($report['records_failed'] ?? 0) > 0 || ($report['shops_failed'] ?? 0) > 0) {
                return self::FAILURE;
            }

            if (! $all && in_array($report['status'] ?? '', ['skipped_locked', 'skipped_active_recovery'], true)) {
                return self::FAILURE;
            }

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

    private function resolveBranchForShop(int $shopId, string $identifier): ?Branch
    {
        $query = Branch::query()->where('shop_id', $shopId);

        if (ctype_digit($identifier)) {
            return $query->where('id', (int) $identifier)->first();
        }

        return $query->where('code', strtoupper($identifier))->first();
    }
}
