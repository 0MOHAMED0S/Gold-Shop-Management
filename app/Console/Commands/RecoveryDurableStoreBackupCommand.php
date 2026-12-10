<?php

namespace App\Console\Commands;

use App\Services\Recovery\DurableStoreMaintenanceService;
use Illuminate\Console\Command;
use Throwable;

class RecoveryDurableStoreBackupCommand extends Command
{
    protected $signature = 'recovery:durable-store-backup
        {--backup-id= : Optional explicit backup ID}';

    protected $description = 'Create an independent transactionally consistent online backup of the SQLite WAL durable operation store (DR-Q1)';

    public function handle(DurableStoreMaintenanceService $maintenanceService): int
    {
        $backupOpt = $this->option('backup-id');
        $backupId = is_string($backupOpt) && trim($backupOpt) !== '' ? trim($backupOpt) : null;

        try {
            $result = $maintenanceService->backup(
                backupId: $backupId,
                recordAudit: true,
            );

            $this->line(json_encode(array_merge(['status' => 'ok'], $result), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
