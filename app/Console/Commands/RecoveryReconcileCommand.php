<?php

namespace App\Console\Commands;

use App\Models\RecoveryRun;
use App\Models\Shop;
use App\Services\Recovery\CrossSourceReconciler;
use Illuminate\Console\Command;
use Throwable;

class RecoveryReconcileCommand extends Command
{
    protected $signature = 'recovery:reconcile
        {--shop= : Target shop ID or shop code}
        {--run= : Optional recovery_run ID to inspect against}
        {--json : Output full structured JSON report}';

    protected $description = 'Run 3-way cross-source reconciliation (durable store, primary DB, external receipt service) for a single shop';

    public function handle(CrossSourceReconciler $reconciler): int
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

        $run = null;
        $runOpt = $this->option('run');
        if (is_string($runOpt) && trim($runOpt) !== '') {
            $run = RecoveryRun::query()
                ->where('shop_id', $shop->id)
                ->where('id', (int) trim($runOpt))
                ->first();

            if ($run === null) {
                $this->error("Recovery run #{$runOpt} was not found for shop '{$shop->code}'.");

                return self::FAILURE;
            }
        }

        try {
            $report = $reconciler->reconcile(
                shopId: (int) $shop->id,
                run: $run,
                persistDiscrepancies: false,
                recordAudit: true,
            );

            if ((bool) $this->option('json')) {
                $this->line(json_encode($report->toArray(), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            } else {
                $this->line($report->formatDiffReport());
            }

            return $report->matched ? self::SUCCESS : self::FAILURE;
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
