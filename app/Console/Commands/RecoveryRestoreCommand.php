<?php

namespace App\Console\Commands;

use App\Models\Shop;
use App\Services\Recovery\ShopRestoreService;
use Illuminate\Console\Command;
use Throwable;

/**
 * DR-Q2: CLI-only destructive tenant-scoped selective restore with multi-factor confirmation & checksum safeguards.
 */
class RecoveryRestoreCommand extends Command
{
    protected $signature = 'recovery:restore
        {--shop= : Target shop ID or shop code}
        {--snapshot= : Verified tenant backup snapshot ID}
        {--confirm-shop-code= : Explicit confirmation matching target shop code}
        {--restore-key= : Optional idempotent restore key for crash resumability}
        {--allow-production-restore : Mandatory explicit flag when executing in production (alongside RECOVERY_ALLOW_PRODUCTION_CLI_RESTORE=true)}';

    protected $description = 'Execute a checkpointed, tenant-isolated selective database restore for a single shop without modifying other shops';

    public function handle(ShopRestoreService $restoreService): int
    {
        $shopIdentifier = trim((string) $this->option('shop'));
        $snapshotId = trim((string) $this->option('snapshot'));
        $confirmShopCode = trim((string) $this->option('confirm-shop-code'));

        if ($shopIdentifier === '' || $snapshotId === '' || $confirmShopCode === '') {
            $this->error('Options --shop, --snapshot, and --confirm-shop-code are all required.');

            return self::FAILURE;
        }

        $shop = $this->resolveShop($shopIdentifier);
        if ($shop === null) {
            $this->error("Shop '{$shopIdentifier}' was not found.");

            return self::FAILURE;
        }

        $restoreKeyOpt = $this->option('restore-key');
        $restoreKey = is_string($restoreKeyOpt) && trim($restoreKeyOpt) !== '' ? trim($restoreKeyOpt) : null;

        try {
            $result = $restoreService->restore(
                shopId: (int) $shop->id,
                snapshotId: $snapshotId,
                confirmShopCode: $confirmShopCode,
                restoreKey: $restoreKey,
                allowProductionRestore: (bool) $this->option('allow-production-restore'),
            );

            $this->line(json_encode(array_merge(['status' => 'ok', 'shop_id' => (int) $shop->id, 'shop_code' => $shop->code], $result), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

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
