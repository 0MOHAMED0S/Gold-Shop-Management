<?php

namespace App\Console\Commands;

use App\Services\Receipts\ReceiptDeliveryWorkerService;
use Illuminate\Console\Command;

class ReceiptsWorkCommand extends Command
{
    protected $signature = 'receipts:work
        {--once : Process one batch of eligible receipt deliveries and exit}
        {--max-jobs=50 : Maximum deliveries to process per cycle}
        {--sleep=2 : Seconds to sleep between idle polling cycles}
        {--lease-seconds= : Override worker lease TTL in seconds}
        {--shop= : Optional tenant shop ID filter}';

    protected $description = 'Deliver transactional receipt outbox jobs idempotently to the external receipt service';

    public function handle(ReceiptDeliveryWorkerService $workerService): int
    {
        $once = (bool) $this->option('once');
        $maxJobs = max(1, (int) $this->option('max-jobs'));
        $sleepSeconds = max(1, (int) $this->option('sleep'));
        $leaseOpt = $this->option('lease-seconds');
        $leaseSeconds = ($leaseOpt !== null && $leaseOpt !== '') ? max(1, (int) $leaseOpt) : null;
        $shopOpt = $this->option('shop');
        $shopId = ($shopOpt !== null && $shopOpt !== '') ? (int) $shopOpt : null;

        do {
            $stats = $workerService->processBatch(
                shopId: $shopId,
                maxJobs: $maxJobs,
                leaseSeconds: $leaseSeconds,
            );

            $this->line(json_encode([
                'worker' => 'receipts',
                'pid' => getmypid(),
                'stats' => $stats,
            ], JSON_THROW_ON_ERROR));

            if ($once) {
                break;
            }

            if ($stats['claimed'] === 0) {
                sleep($sleepSeconds);
            }
        } while (true);

        return self::SUCCESS;
    }
}
