<?php

namespace App\Console\Commands;

use App\Services\Sync\SyncDeviceDrainService;
use Illuminate\Console\Command;

class SyncWorkCommand extends Command
{
    protected $signature = 'sync:work
        {--once : Drain pending offline sync devices once and exit}
        {--max-jobs=100 : Maximum sync operations to execute per cycle}
        {--sleep=2 : Seconds to sleep between idle polling cycles}
        {--lease-seconds= : Override per-device lease TTL in seconds}
        {--shop= : Optional tenant shop ID filter}
        {--device= : Optional POS device ID filter}';

    protected $description = 'Drain queued and retryable offline POS sync operations sequentially per device with InnoDB lease fencing';

    public function handle(SyncDeviceDrainService $drainService): int
    {
        $once = (bool) $this->option('once');
        $maxJobs = max(1, (int) $this->option('max-jobs'));
        $sleepSeconds = max(1, (int) $this->option('sleep'));
        $leaseOpt = $this->option('lease-seconds');
        $leaseSeconds = ($leaseOpt !== null && $leaseOpt !== '') ? max(1, (int) $leaseOpt) : null;
        $shopOpt = $this->option('shop');
        $shopId = ($shopOpt !== null && $shopOpt !== '') ? (int) $shopOpt : null;
        $deviceOpt = $this->option('device');
        $deviceId = ($deviceOpt !== null && $deviceOpt !== '') ? (int) $deviceOpt : null;

        do {
            $stats = $drainService->drainPendingDevices(
                shopId: $shopId,
                deviceId: $deviceId,
                maxOperationsTotal: $maxJobs,
                leaseSeconds: $leaseSeconds,
            );

            $this->line(json_encode([
                'worker' => 'sync',
                'pid' => getmypid(),
                'stats' => $stats,
            ], JSON_THROW_ON_ERROR));

            if ($once) {
                break;
            }

            if ($stats['operations_processed'] === 0) {
                sleep($sleepSeconds);
            }
        } while (true);

        return self::SUCCESS;
    }
}
