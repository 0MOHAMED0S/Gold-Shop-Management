<?php

namespace App\Services\Recovery;

use App\Enums\ShopStatus;
use App\Models\Branch;
use App\Models\RecoveryRun;
use App\Models\Shop;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Operational orchestrator for safe, tenant-isolated, concurrency-protected durable operation backfill.
 *
 * Guarantees:
 * - Zero mutations to financial records, invoices, inventory, treasury balances, or ledger tables.
 * - Per-shop MySQL/MariaDB advisory session locks (`GET_LOCK`/`RELEASE_LOCK`) serialize concurrent runs
 *   for the same shop across OS processes and servers without locking InnoDB tenant tables or blocking other shops.
 * - Automatically skips shops currently undergoing an active RecoveryRun (`active_slot = 1`) so backfill
 *   never interferes with restore/recovery checkpoints or weakens lease fencing.
 * - Never silently swallows per-record or shop-level failures.
 */
class DurableOperationBackfillService
{
    public function __construct(
        private readonly DurableOperationRecorder $recorder,
    ) {}

    /**
     * Execute operational backfill for a single explicitly selected shop (optionally filtered to one branch).
     *
     * @return array<string, mixed>
     */
    public function backfillShop(
        Shop $shop,
        bool $dryRun = false,
        ?Branch $branch = null,
        int $lockTimeoutSeconds = 0,
    ): array {
        if ($branch !== null && (int) $branch->shop_id !== (int) $shop->id) {
            throw new RuntimeException('Selected branch does not belong to the target shop.');
        }

        $shopResult = $this->executeIsolatedForShop(
            shop: $shop,
            dryRun: $dryRun,
            branch: $branch,
            lockTimeoutSeconds: max(0, $lockTimeoutSeconds),
        );

        return $this->aggregateResults(
            shopResults: [$shopResult],
            dryRun: $dryRun,
            mode: 'single_shop',
        );
    }

    /**
     * Execute operational backfill across all eligible shops sequentially with strict per-shop isolation.
     *
     * Eligible shops default to active operational shops (`status = 'active'`).
     * Pass `$includeInactive = true` to also scan suspended/archived shops.
     *
     * @return array<string, mixed>
     */
    public function backfillAllEligibleShops(
        bool $dryRun = false,
        bool $includeInactive = false,
        int $lockTimeoutSeconds = 0,
    ): array {
        $query = Shop::query()->orderBy('id');
        if (! $includeInactive) {
            $query->where('status', ShopStatus::ACTIVE->value);
        }

        $shops = $query->get();
        $shopResults = [];

        /** @var Shop $shop */
        foreach ($shops as $shop) {
            $shopResults[] = $this->executeIsolatedForShop(
                shop: $shop,
                dryRun: $dryRun,
                branch: null,
                lockTimeoutSeconds: max(0, $lockTimeoutSeconds),
            );
        }

        return $this->aggregateResults(
            shopResults: $shopResults,
            dryRun: $dryRun,
            mode: 'all_eligible_shops',
        );
    }

    /**
     * Compute the schema-namespaced advisory lock name for a given shop (<= 35 ASCII chars, MySQL 8.0+ safe).
     */
    public function advisoryLockNameForShop(int $shopId): string
    {
        $dbName = (string) DB::connection()->getDatabaseName();
        $dbHash = substr(hash('sha256', $dbName), 0, 12);

        return "gsms_bf_{$dbHash}_s{$shopId}";
    }

    /**
     * @return array<string, mixed>
     */
    private function executeIsolatedForShop(
        Shop $shop,
        bool $dryRun,
        ?Branch $branch,
        int $lockTimeoutSeconds,
    ): array {
        $shopId = (int) $shop->id;
        $branchId = $branch !== null ? (int) $branch->id : null;
        $lockName = $this->advisoryLockNameForShop($shopId);

        $base = [
            'shop_id' => $shopId,
            'shop_code' => (string) $shop->code,
            'shop_status' => $shop->status->value,
            'branch_id' => $branchId,
            'branch_code' => $branch?->code,
            'dry_run' => $dryRun,
            'status' => 'ok',
            'operations_examined' => 0,
            'operations_missing' => 0,
            'operations_backfilled' => 0,
            'operations_skipped' => 0,
            'operations_failed' => 0,
            'closings_examined' => 0,
            'closings_missing' => 0,
            'closings_backfilled' => 0,
            'closings_skipped' => 0,
            'closings_failed' => 0,
            'records_examined' => 0,
            'missing_records_detected' => 0,
            'records_backfilled' => 0,
            'records_skipped' => 0,
            'records_failed' => 0,
            'failures' => [],
        ];

        $lockAcquired = $this->acquireAdvisoryLock($lockName, $lockTimeoutSeconds);
        if (! $lockAcquired) {
            Log::warning('Skipped durable operation backfill due to concurrent backfill lock.', [
                'shop_id' => $shopId,
                'shop_code' => $shop->code,
                'lock_name' => $lockName,
            ]);

            $base['status'] = 'skipped_locked';

            return $base;
        }

        try {
            // Never interfere with an active recovery or selective restore run on this shop.
            $activeRecoveryExists = RecoveryRun::query()
                ->where('shop_id', $shopId)
                ->where('active_slot', 1)
                ->exists();

            if ($activeRecoveryExists) {
                Log::warning('Skipped durable operation backfill because an active recovery run holds this shop.', [
                    'shop_id' => $shopId,
                    'shop_code' => $shop->code,
                ]);

                $base['status'] = 'skipped_active_recovery';

                return $base;
            }

            $detailed = $this->recorder->backfillShopDetailed(
                shopId: $shopId,
                dryRun: $dryRun,
                branchId: $branchId,
                continueOnRecordError: true,
            );

            $status = $dryRun ? 'dry_run' : 'ok';
            if ($detailed['records_failed'] > 0) {
                $status = $detailed['records_backfilled'] > 0 ? 'partial_failure' : 'failed';
            }

            $result = array_merge($base, [
                'status' => $status,
                'durable_store_exists' => $detailed['durable_store_exists'],
                'operations_examined' => $detailed['operations_examined'],
                'operations_missing' => $detailed['operations_missing'],
                'operations_backfilled' => $detailed['operations_backfilled'],
                'operations_skipped' => $detailed['operations_skipped'],
                'operations_failed' => $detailed['operations_failed'],
                'closings_examined' => $detailed['closings_examined'],
                'closings_missing' => $detailed['closings_missing'],
                'closings_backfilled' => $detailed['closings_backfilled'],
                'closings_skipped' => $detailed['closings_skipped'],
                'closings_failed' => $detailed['closings_failed'],
                'records_examined' => $detailed['records_examined'],
                'missing_records_detected' => $detailed['missing_records_detected'],
                'records_backfilled' => $detailed['records_backfilled'],
                'records_skipped' => $detailed['records_skipped'],
                'records_failed' => $detailed['records_failed'],
                'failures' => $detailed['failures'],
            ]);

            if (! $dryRun && ($result['records_backfilled'] > 0 || $result['records_failed'] > 0)) {
                Log::info('Durable operation backfill completed for shop.', [
                    'shop_id' => $shopId,
                    'shop_code' => $shop->code,
                    'branch_id' => $branchId,
                    'status' => $status,
                    'operations_backfilled' => $result['operations_backfilled'],
                    'closings_backfilled' => $result['closings_backfilled'],
                    'records_failed' => $result['records_failed'],
                ]);
            }

            return $result;
        } catch (Throwable $e) {
            $failure = [
                'type' => 'shop',
                'shop_id' => $shopId,
                'shop_code' => (string) $shop->code,
                'branch_id' => $branchId,
                'reason' => $e->getMessage(),
            ];

            Log::error('Durable operation backfill failed at shop level.', $failure);

            $base['status'] = 'failed';
            $base['records_failed'] = 1;
            $base['failures'] = [$failure];

            return $base;
        } finally {
            $this->releaseAdvisoryLock($lockName);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $shopResults
     * @return array<string, mixed>
     */
    private function aggregateResults(array $shopResults, bool $dryRun, string $mode): array
    {
        $shopsSucceeded = 0;
        $shopsSkippedLocked = 0;
        $shopsSkippedActiveRecovery = 0;
        $shopsFailed = 0;

        $opsExamined = 0;
        $opsMissing = 0;
        $opsBackfilled = 0;
        $opsSkipped = 0;
        $opsFailed = 0;

        $closingsExamined = 0;
        $closingsMissing = 0;
        $closingsBackfilled = 0;
        $closingsSkipped = 0;
        $closingsFailed = 0;

        $recordsExamined = 0;
        $missingRecordsDetected = 0;
        $recordsBackfilled = 0;
        $recordsSkipped = 0;
        $recordsFailed = 0;

        $failures = [];

        foreach ($shopResults as $shop) {
            $shopStatus = (string) $shop['status'];
            if (in_array($shopStatus, ['ok', 'dry_run'], true)) {
                $shopsSucceeded++;
            } elseif ($shopStatus === 'skipped_locked') {
                $shopsSkippedLocked++;
            } elseif ($shopStatus === 'skipped_active_recovery') {
                $shopsSkippedActiveRecovery++;
            } else {
                $shopsFailed++;
            }

            $opsExamined += (int) $shop['operations_examined'];
            $opsMissing += (int) $shop['operations_missing'];
            $opsBackfilled += (int) $shop['operations_backfilled'];
            $opsSkipped += (int) $shop['operations_skipped'];
            $opsFailed += (int) $shop['operations_failed'];

            $closingsExamined += (int) $shop['closings_examined'];
            $closingsMissing += (int) $shop['closings_missing'];
            $closingsBackfilled += (int) $shop['closings_backfilled'];
            $closingsSkipped += (int) $shop['closings_skipped'];
            $closingsFailed += (int) $shop['closings_failed'];

            $recordsExamined += (int) $shop['records_examined'];
            $missingRecordsDetected += (int) $shop['missing_records_detected'];
            $recordsBackfilled += (int) $shop['records_backfilled'];
            $recordsSkipped += (int) $shop['records_skipped'];
            $recordsFailed += (int) $shop['records_failed'];

            foreach ($shop['failures'] as $failure) {
                $failures[] = $failure;
            }
        }

        $overallStatus = $dryRun ? 'dry_run' : 'ok';
        if ($shopsFailed > 0 || $recordsFailed > 0) {
            $overallStatus = ($shopsSucceeded > 0 || $recordsBackfilled > 0) ? 'partial_failure' : 'failed';
        } elseif ($mode === 'single_shop' && $shopsSkippedLocked > 0) {
            $overallStatus = 'skipped_locked';
        } elseif ($mode === 'single_shop' && $shopsSkippedActiveRecovery > 0) {
            $overallStatus = 'skipped_active_recovery';
        }

        return [
            'status' => $overallStatus,
            'mode' => $mode,
            'dry_run' => $dryRun,
            'shops_scanned' => count($shopResults),
            'shops_succeeded' => $shopsSucceeded,
            'shops_skipped_locked' => $shopsSkippedLocked,
            'shops_skipped_active_recovery' => $shopsSkippedActiveRecovery,
            'shops_failed' => $shopsFailed,
            'operations_examined' => $opsExamined,
            'operations_missing' => $opsMissing,
            'operations_backfilled' => $opsBackfilled,
            'operations_skipped' => $opsSkipped,
            'operations_failed' => $opsFailed,
            'closings_examined' => $closingsExamined,
            'closings_missing' => $closingsMissing,
            'closings_backfilled' => $closingsBackfilled,
            'closings_skipped' => $closingsSkipped,
            'closings_failed' => $closingsFailed,
            'records_examined' => $recordsExamined,
            'missing_records_detected' => $missingRecordsDetected,
            'records_backfilled' => $recordsBackfilled,
            'records_skipped' => $recordsSkipped,
            'records_failed' => $recordsFailed,
            'failures' => $failures,
            'shops' => $shopResults,
        ];
    }

    private function acquireAdvisoryLock(string $lockName, int $timeoutSeconds): bool
    {
        $driver = DB::connection()->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            return true;
        }

        $row = DB::selectOne('SELECT GET_LOCK(?, ?) AS acquired', [$lockName, $timeoutSeconds]);
        $acquired = $row?->acquired ?? null;

        if ($acquired === null) {
            throw new RuntimeException("Database advisory lock acquisition failed for '{$lockName}'.");
        }

        return (int) $acquired === 1;
    }

    private function releaseAdvisoryLock(string $lockName): void
    {
        $driver = DB::connection()->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            return;
        }

        try {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName]);
        } catch (Throwable $e) {
            Log::warning('Failed to explicitly release durable backfill advisory lock.', [
                'lock_name' => $lockName,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
