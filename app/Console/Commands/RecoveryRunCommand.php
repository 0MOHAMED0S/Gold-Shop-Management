<?php

namespace App\Console\Commands;

use App\Enums\RecoveryRunStatus;
use App\Enums\RecoveryVerdict;
use App\Models\RecoveryRun;
use App\Models\Shop;
use App\Services\Recovery\ShopRecoveryService;
use Illuminate\Console\Command;
use Throwable;

class RecoveryRunCommand extends Command
{
    protected $signature = 'recovery:run
        {--shop= : Target shop ID or shop code (required unless --resume is provided)}
        {--snapshot= : Optional backup snapshot ID associated with this recovery run}
        {--run-key= : Optional deterministic idempotent run key}
        {--resume= : Existing recovery_run ID to resume from last committed checkpoint}';

    protected $description = 'Execute or resume a checkpointed cross-source disaster recovery run for a single shop';

    public function handle(ShopRecoveryService $recoveryService): int
    {
        $resumeOpt = $this->option('resume');
        $resumeId = is_string($resumeOpt) && trim($resumeOpt) !== '' ? (int) trim($resumeOpt) : null;

        try {
            if ($resumeId !== null && $resumeId > 0) {
                $existingRun = RecoveryRun::query()->find($resumeId);
                if ($existingRun === null) {
                    $this->error("Recovery run #{$resumeId} was not found.");

                    return self::FAILURE;
                }

                $run = $recoveryService->resume($existingRun);
            } else {
                $shopIdentifier = trim((string) $this->option('shop'));
                if ($shopIdentifier === '') {
                    $this->error('Either --shop=<id|code> or --resume=<recovery_run_id> is required.');

                    return self::FAILURE;
                }

                $shop = $this->resolveShop($shopIdentifier);
                if ($shop === null) {
                    $this->error("Shop '{$shopIdentifier}' was not found.");

                    return self::FAILURE;
                }

                $snapshotOpt = $this->option('snapshot');
                $snapshotId = is_string($snapshotOpt) && trim($snapshotOpt) !== '' ? trim($snapshotOpt) : null;
                $runKeyOpt = $this->option('run-key');
                $runKey = is_string($runKeyOpt) && trim($runKeyOpt) !== '' ? trim($runKeyOpt) : null;

                $run = $recoveryService->execute(
                    shopId: (int) $shop->id,
                    backupSnapshotId: $snapshotId,
                    runKey: $runKey,
                );
            }

            $output = [
                'recovery_run_id' => (int) $run->id,
                'shop_id' => (int) $run->shop_id,
                'run_key' => $run->run_key,
                'status' => $run->status->value,
                'verdict' => $run->verdict->value,
                'failure_code' => $run->failure_code,
                'failure_reason' => $run->failure_reason,
                'summary' => $run->decodedSummary(),
                'discrepancies_count' => $run->discrepancies->count(),
            ];

            $this->line(json_encode($output, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return ($run->status === RecoveryRunStatus::COMPLETED && $run->verdict === RecoveryVerdict::MATCHED)
                ? self::SUCCESS
                : self::FAILURE;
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
