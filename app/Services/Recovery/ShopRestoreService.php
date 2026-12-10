<?php

namespace App\Services\Recovery;

use App\Enums\RecoveryRunStatus;
use App\Enums\RecoveryStepName;
use App\Enums\RecoveryStepStatus;
use App\Enums\RecoveryVerdict;
use App\Exceptions\RecoveryException;
use App\Models\RecoveryRun;
use App\Models\RecoveryRunStep;
use App\Models\Shop;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Recovery\IdRemapRegistry;
use App\Support\Recovery\TenantTableTopology;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Tenant-scoped, checkpointed, resumable selective database restore service (Ticket 05, DR-Q2, DR-Q3).
 *
 * Security & Concurrency Guarantees:
 * - Strictly CLI/service-only in production (never exposed via a destructive HTTP route).
 * - Preserves FOREIGN_KEY_CHECKS=1 on every statement using exact 34-table topological ordering.
 * - Uses clustered PK-targeted deletes (DELETE WHERE id IN (...)) for Shop A so InnoDB never places
 *   secondary-index supremum gap locks blocking concurrent Shop B writes.
 * - NEVER overwrites an existing row belonging to another tenant: preserves unoccupied original PKs,
 *   updates existing same-shop PKs in-place, and allocates fresh AUTO_INCREMENT PKs + explicit
 *   checkpointed old_id -> new_id remapping across EVERY dependent FK and polymorphic reference when
 *   an original PK is occupied by another tenant.
 * - Checkpointed per table in `recovery_runs` / `recovery_run_steps`: crash/interruption resumes cleanly
 *   from the last incomplete table step, and re-running a completed restore is strictly idempotent.
 */
class ShopRestoreService
{
    public function __construct(
        private readonly ShopBackupService $backupService,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Execute or resume a checkpointed selective restore for a single shop.
     *
     * @param  (Closure(string, string, RecoveryRun): void)|null  $stepHook  Optional test seam: fn(string $phase, string $table, RecoveryRun $run)
     * @return array{
     *     recovery_run_id: int,
     *     restore_key: string,
     *     snapshot_id: string,
     *     replayed: bool,
     *     resumed: bool,
     *     tables_cleaned: int,
     *     tables_restored: int,
     *     rows_restored: int,
     *     remapped_ids: array<string, array<int, int>>
     * }
     */
    public function restore(
        int $shopId,
        string $snapshotId,
        string $confirmShopCode,
        ?string $restoreKey = null,
        ?User $actor = null,
        bool $allowProductionRestore = false,
        ?Closure $stepHook = null,
    ): array {
        /** @var Shop $shop */
        $shop = Shop::query()->findOrFail($shopId);

        // DR-Q2: Strict production & confirmation safeguards.
        if (strtoupper(trim($confirmShopCode)) !== strtoupper(trim((string) $shop->code))) {
            throw RecoveryException::restoreBlockedInProduction(
                "Confirmation shop code '{$confirmShopCode}' does not match target shop code '{$shop->code}'."
            );
        }

        if (app()->isProduction()) {
            if (! (bool) config('recovery.restore.allow_production_cli_restore', false) || ! $allowProductionRestore) {
                throw RecoveryException::restoreBlockedInProduction(
                    'Production tenant restore requires CLI execution with RECOVERY_ALLOW_PRODUCTION_CLI_RESTORE=true and explicit --allow-production-restore.'
                );
            }
        }

        $loaded = $this->backupService->loadVerifiedSnapshot($shopId, $snapshotId);
        $manifest = $loaded['manifest'];
        $snapshotData = $loaded['data'];
        $backupTables = is_array($snapshotData['tables'] ?? null) ? $snapshotData['tables'] : [];
        $backupShopRow = is_array($snapshotData['shop'] ?? null) ? $snapshotData['shop'] : [];

        $effectiveRestoreKey = $restoreKey !== null && trim($restoreKey) !== ''
            ? trim($restoreKey)
            : 'restore_'.$snapshotId.'_'.Str::lower(Str::random(8));
        $runKey = 'restore:'.$effectiveRestoreKey;

        // Claim or resume checkpointed recovery_runs control record (acquires active_slot = 1 + lease_token for Shop A only).
        [$run, $leaseToken, $replayed, $resumed] = $this->claimOrResumeRestoreRun(
            shopId: $shopId,
            runKey: $runKey,
            snapshotId: $manifest->snapshotId,
            actor: $actor,
        );

        if ($replayed) {
            $summary = $run->decodedSummary() ?? [];

            return [
                'recovery_run_id' => (int) $run->id,
                'restore_key' => $effectiveRestoreKey,
                'snapshot_id' => $manifest->snapshotId,
                'replayed' => true,
                'resumed' => false,
                'tables_cleaned' => (int) ($summary['tables_cleaned'] ?? 0),
                'tables_restored' => (int) ($summary['tables_restored'] ?? 0),
                'rows_restored' => (int) ($summary['rows_restored'] ?? 0),
                'remapped_ids' => IdRemapRegistry::fromCheckpoint($run->decodedCheckpoint())->remappedOnly(),
            ];
        }

        $checkpoint = $run->decodedCheckpoint();
        $idMap = IdRemapRegistry::fromCheckpoint($checkpoint);
        $tablesCleaned = 0;
        $tablesRestored = 0;
        $rowsRestored = 0;

        try {
            // PHASE A: Cleanup post-backup rows for Shop A ONLY (strictly child -> parent, PK-targeted chunks!).
            // F-P5-02: Never re-run destructive pre-cleanup cycle breaking once already completed or once Phase B table restoration has begun!
            $hasRestoreTableProgress = $this->hasAnyRestoreTableStep((int) $shopId, (int) $run->id);
            if (
                ! $hasRestoreTableProgress
                && ! $this->isStepFinished($shopId, (int) $run->id, RecoveryStepName::RESTORE_CLEANUP, '__break_cycles__')
            ) {
                $this->breakPreCleanupCyclesForShop($shopId, $run, $leaseToken, $backupTables);
            }

            foreach (TenantTableTopology::deleteOrder() as $table) {
                if ($hasRestoreTableProgress || $this->isStepFinished($shopId, (int) $run->id, RecoveryStepName::RESTORE_CLEANUP, $table)) {
                    continue;
                }

                if ($stepHook !== null) {
                    $stepHook('before_cleanup_table', $table, $run->fresh() ?? $run);
                }

                $backupIdsForTable = $this->extractIdsFromRows($backupTables[$table] ?? []);
                $this->cleanupTableForShop(
                    shopId: $shopId,
                    run: $run,
                    leaseToken: $leaseToken,
                    table: $table,
                    backupIds: $backupIdsForTable,
                );
                $tablesCleaned++;

                if ($stepHook !== null) {
                    $stepHook('after_cleanup_table', $table, $run->fresh() ?? $run);
                }
            }

            // PHASE B: Restore backed-up rows for Shop A ONLY (strictly parent -> child, preserving safe PKs & remapping occupied foreign PKs!).
            if (! $this->isStepFinished($shopId, (int) $run->id, RecoveryStepName::RESTORE_TABLE, '__shop_root__')) {
                $this->restoreShopRootColumns($shopId, $run, $leaseToken, $backupShopRow, includeOwnerUserId: false);
            }

            foreach (TenantTableTopology::restoreOrder() as $table) {
                if ($this->isStepFinished($shopId, (int) $run->id, RecoveryStepName::RESTORE_TABLE, $table)) {
                    continue;
                }

                if ($stepHook !== null) {
                    $stepHook('before_restore_table', $table, $run->fresh() ?? $run);
                }

                [$restoredCount, $idMap] = $this->restoreTableForShop(
                    shopId: $shopId,
                    run: $run,
                    leaseToken: $leaseToken,
                    table: $table,
                    rows: is_array($backupTables[$table] ?? null) ? $backupTables[$table] : [],
                );
                $tablesRestored++;
                $rowsRestored += $restoredCount;

                if ($stepHook !== null) {
                    $stepHook('after_restore_table', $table, $run->fresh() ?? $run);
                }
            }

            // PHASE C: Finalize nullable cycle pointers (shops.owner_user_id) & close restore run cleanly.
            if (! $this->isStepFinished($shopId, (int) $run->id, RecoveryStepName::RESTORE_FINALIZE, '__step__')) {
                if ($stepHook !== null) {
                    $stepHook('before_finalize', '__step__', $run->fresh() ?? $run);
                }

                $idMap = DB::transaction(function () use ($shopId, $run, $leaseToken, $backupShopRow, $manifest, $tablesCleaned, $tablesRestored, $rowsRestored, $actor): IdRemapRegistry {
                    Shop::query()->lockForUpdate()->findOrFail($shopId);

                    /** @var RecoveryRun $lockedRun */
                    $lockedRun = $this->lockAndVerifyRestoreLease($shopId, (int) $run->id, $leaseToken);
                    $finalIdMap = IdRemapRegistry::fromCheckpoint($lockedRun->decodedCheckpoint());

                    if ($this->isStepFinished($shopId, (int) $lockedRun->id, RecoveryStepName::RESTORE_FINALIZE, '__step__')) {
                        return $finalIdMap;
                    }

                    $origOwnerId = isset($backupShopRow['owner_user_id']) && $backupShopRow['owner_user_id'] !== null
                        ? (int) $backupShopRow['owner_user_id']
                        : null;
                    $mappedOwnerId = $origOwnerId !== null ? $finalIdMap->resolve('users', $origOwnerId) : null;

                    DB::table('shops')
                        ->where('id', $shopId)
                        ->update(['owner_user_id' => $mappedOwnerId]);

                    // Final polymorphic remap pass using complete id_map (handles polymorphic links whose
                    // target tables appeared later in FK restore order, e.g., treasury_movements -> merchant_payments).
                    $polymorphicRemaps = $this->remapPolymorphicColumnsPostRestore($shopId, $finalIdMap);

                    $this->markStepCompleted($shopId, (int) $lockedRun->id, RecoveryStepName::RESTORE_FINALIZE, '__step__', [
                        'owner_user_id' => $mappedOwnerId,
                        'polymorphic_remaps' => $polymorphicRemaps,
                    ]);

                    $updatedCheckpoint = $lockedRun->decodedCheckpoint();
                    $updatedCheckpoint['stage'] = 'completed';
                    $updatedCheckpoint['id_map'] = $finalIdMap->toArray();

                    $summary = [
                        'snapshot_id' => $manifest->snapshotId,
                        'tables_cleaned' => $tablesCleaned,
                        'tables_restored' => $tablesRestored,
                        'rows_restored' => $rowsRestored,
                        'remapped_entities' => array_keys($finalIdMap->remappedOnly()),
                        'remapped_count' => array_sum(array_map('count', $finalIdMap->remappedOnly())),
                    ];

                    $lockedRun->update([
                        'status' => RecoveryRunStatus::COMPLETED,
                        'verdict' => RecoveryVerdict::MATCHED,
                        'lease_token' => null,
                        'leased_until' => null,
                        'checkpoint_json' => json_encode($updatedCheckpoint, JSON_THROW_ON_ERROR),
                        'summary_json' => json_encode($summary, JSON_THROW_ON_ERROR),
                        'failure_code' => null,
                        'failure_reason' => null,
                        'completed_at' => now(),
                    ]);

                    $this->auditLogger->log(
                        action: 'recovery.restore.completed',
                        auditable: $lockedRun,
                        shopId: $shopId,
                        actor: $actor,
                        newValues: $summary,
                    );

                    return $finalIdMap;
                }, 5);
            }

            return [
                'recovery_run_id' => (int) $run->id,
                'restore_key' => $effectiveRestoreKey,
                'snapshot_id' => $manifest->snapshotId,
                'replayed' => false,
                'resumed' => $resumed,
                'tables_cleaned' => $tablesCleaned,
                'tables_restored' => $tablesRestored,
                'rows_restored' => $rowsRestored,
                'remapped_ids' => $idMap->remappedOnly(),
            ];
        } catch (Throwable $e) {
            // F-P5-04: Never mutate recovery_runs if THIS worker lost its lease or its lease already expired!
            if (! ($e instanceof RecoveryException && $e->errorCode === 'RECOVERY_LEASE_LOST')) {
                DB::transaction(function () use ($shopId, $run, $leaseToken, $idMap, $e): void {
                    Shop::query()->lockForUpdate()->findOrFail($shopId);

                    $lockedRun = RecoveryRun::query()
                        ->where('shop_id', $shopId)
                        ->where('id', $run->id)
                        ->lockForUpdate()
                        ->first();

                    if (
                        $lockedRun !== null
                        && $lockedRun->status->isActive()
                        && $lockedRun->lease_token !== null
                        && hash_equals($lockedRun->lease_token, $leaseToken)
                        && $lockedRun->leased_until !== null
                        && $lockedRun->leased_until->gt(now())
                    ) {
                        $cp = $lockedRun->decodedCheckpoint();
                        $cp['id_map'] = $idMap->toArray();

                        $lockedRun->update([
                            'status' => RecoveryRunStatus::FAILED,
                            'verdict' => RecoveryVerdict::UNVERIFIABLE,
                            'lease_token' => null,
                            'leased_until' => null,
                            'checkpoint_json' => json_encode($cp, JSON_THROW_ON_ERROR),
                            'failure_code' => $e instanceof RecoveryException ? $e->errorCode : 'RESTORE_INTERRUPTED',
                            'failure_reason' => mb_substr($e->getMessage(), 0, 1000),
                        ]);
                    }
                }, 5);
            }

            throw $e;
        }
    }

    /**
     * @return array{0: RecoveryRun, 1: string, 2: bool, 3: bool}
     */
    private function claimOrResumeRestoreRun(
        int $shopId,
        string $runKey,
        string $snapshotId,
        ?User $actor,
    ): array {
        $leaseSeconds = $this->resolveLeaseSeconds();

        try {
            return DB::transaction(function () use ($shopId, $runKey, $snapshotId, $actor, $leaseSeconds): array {
                Shop::query()->lockForUpdate()->findOrFail($shopId);
                $now = now();

                /** @var RecoveryRun|null $existing */
                $existing = RecoveryRun::query()
                    ->where('shop_id', $shopId)
                    ->where('run_key', $runKey)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    if ($existing->status === RecoveryRunStatus::COMPLETED) {
                        return [$existing, '', true, false];
                    }

                    if ($existing->status->isActive() && $existing->leased_until !== null && $existing->leased_until->gt($now)) {
                        throw RecoveryException::recoveryAlreadyInProgress($shopId);
                    }

                    // Ensure no OTHER active recovery/restore run holds active_slot = 1 for this shop.
                    $otherActive = RecoveryRun::query()
                        ->where('shop_id', $shopId)
                        ->where('id', '!=', $existing->id)
                        ->where('active_slot', 1)
                        ->lockForUpdate()
                        ->exists();

                    if ($otherActive) {
                        throw RecoveryException::recoveryAlreadyInProgress($shopId);
                    }

                    // Resume failed or expired-lease restore run with a brand-new fencing lease_token!
                    $leaseToken = (string) Str::uuid();
                    $existing->update([
                        'status' => RecoveryRunStatus::STARTED,
                        'verdict' => RecoveryVerdict::PENDING,
                        'lease_token' => $leaseToken,
                        'leased_until' => $now->copy()->addSeconds($leaseSeconds),
                        'failure_code' => null,
                        'failure_reason' => null,
                    ]);

                    return [$existing->fresh(), $leaseToken, false, true];
                }

                // Ensure no OTHER active recovery/restore run is in progress for this shop.
                $otherActive = RecoveryRun::query()
                    ->where('shop_id', $shopId)
                    ->where('active_slot', 1)
                    ->lockForUpdate()
                    ->exists();

                if ($otherActive) {
                    throw RecoveryException::recoveryAlreadyInProgress($shopId);
                }

                $leaseToken = (string) Str::uuid();
                $run = RecoveryRun::query()->create([
                    'shop_id' => $shopId,
                    'run_key' => $runKey,
                    'backup_snapshot_id' => $snapshotId,
                    'status' => RecoveryRunStatus::STARTED,
                    'verdict' => RecoveryVerdict::PENDING,
                    'lease_token' => $leaseToken,
                    'leased_until' => $now->copy()->addSeconds($leaseSeconds),
                    'checkpoint_json' => json_encode([
                        'mode' => 'selective_restore',
                        'snapshot_id' => $snapshotId,
                        'stage' => 'cleanup',
                        'id_map' => [],
                    ], JSON_THROW_ON_ERROR),
                    'triggered_by' => $actor?->id,
                    'started_at' => $now,
                ]);

                return [$run->fresh(), $leaseToken, false, false];
            }, 5);
        } catch (UniqueConstraintViolationException) {
            throw RecoveryException::recoveryAlreadyInProgress($shopId);
        }
    }

    /**
     * Break the two nullable FK cycles (gold_items.in_transit_transfer_id and shops.owner_user_id)
     * strictly for $shopId using PK-targeted updates so cleanup runs with FOREIGN_KEY_CHECKS=1.
     *
     * F-P5-02 & F-P5-04: Fenced by active lease_token and checkpointed as RESTORE_CLEANUP:__break_cycles__
     * so resumed restores after Phase B never wipe already-restored gold_items.in_transit_transfer_id!
     *
     * @param  array<string, mixed>  $backupTables
     */
    private function breakPreCleanupCyclesForShop(
        int $shopId,
        RecoveryRun $run,
        string $leaseToken,
        array $backupTables,
    ): void {
        DB::transaction(function () use ($shopId, $run, $leaseToken, $backupTables): void {
            Shop::query()->lockForUpdate()->findOrFail($shopId);

            $lockedRun = $this->lockAndVerifyRestoreLease($shopId, (int) $run->id, $leaseToken);

            if (
                $this->hasAnyRestoreTableStep($shopId, (int) $lockedRun->id)
                || $this->isStepFinished($shopId, (int) $lockedRun->id, RecoveryStepName::RESTORE_CLEANUP, '__break_cycles__')
            ) {
                $this->renewRestoreLease($lockedRun);

                return;
            }

            // Cycle 2: Clear in_transit_transfer_id on Shop A's gold_items via PK list (zero gap locks).
            $inTransitIds = DB::table('gold_items')
                ->where('shop_id', $shopId)
                ->whereNotNull('in_transit_transfer_id')
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            foreach (array_chunk($inTransitIds, 500) as $chunk) {
                DB::table('gold_items')
                    ->whereIn('id', $chunk)
                    ->update(['in_transit_transfer_id' => null]);
            }

            // Cycle 1: Null shops.owner_user_id temporarily ONLY if the current owner is NOT in backup users.
            $backupUserIds = $this->extractIdsFromRows($backupTables['users'] ?? []);
            $currentOwnerId = DB::table('shops')->where('id', $shopId)->value('owner_user_id');
            $clearedOwner = false;
            if ($currentOwnerId !== null && ! in_array((int) $currentOwnerId, $backupUserIds, true)) {
                DB::table('shops')
                    ->where('id', $shopId)
                    ->update(['owner_user_id' => null]);
                $clearedOwner = true;
            }

            $this->markStepCompleted($shopId, (int) $lockedRun->id, RecoveryStepName::RESTORE_CLEANUP, '__break_cycles__', [
                'cleared_in_transit_items_count' => count($inTransitIds),
                'cleared_owner_user_id' => $clearedOwner,
            ]);
            $this->renewRestoreLease($lockedRun);
        }, 5);
    }

    /**
     * PK-targeted cleanup for a single table strictly within $shopId (zero Shop B gap locks!).
     *
     * @param  list<int>  $backupIds
     */
    private function cleanupTableForShop(
        int $shopId,
        RecoveryRun $run,
        string $leaseToken,
        string $table,
        array $backupIds,
    ): void {
        $chunkSize = max(50, (int) config('recovery.restore.delete_chunk_size', 500));

        DB::transaction(function () use ($shopId, $run, $leaseToken, $table, $backupIds, $chunkSize): void {
            Shop::query()->lockForUpdate()->findOrFail($shopId);

            $lockedRun = $this->lockAndVerifyRestoreLease($shopId, (int) $run->id, $leaseToken);

            if (
                $this->hasAnyRestoreTableStep($shopId, (int) $lockedRun->id)
                || $this->isStepFinished($shopId, (int) $lockedRun->id, RecoveryStepName::RESTORE_CLEANUP, $table)
            ) {
                $this->renewRestoreLease($lockedRun);

                return;
            }

            $query = DB::table($table)->where('shop_id', $shopId);

            // Preserve DR recovery audit records (Invariant #7: never erase recovery audit history during restore).
            if ($table === 'audit_logs') {
                $query->where('action', 'not like', 'recovery.%');
            }

            // Preserve pre-backup Shop A users in-place so Sanctum tokens & Spatie roles remain intact!
            if ($table === 'users' && $backupIds !== []) {
                $query->whereNotIn('id', $backupIds);
            }

            // Self-FK 3 on journal_entries: delete reversal entries BEFORE original entries!
            if ($table === 'journal_entries') {
                $idsToDelete = $query
                    ->orderByRaw('CASE WHEN reversed_entry_id IS NOT NULL THEN 0 ELSE 1 END ASC')
                    ->orderByDesc('id')
                    ->pluck('id')
                    ->map(static fn ($id): int => (int) $id)
                    ->all();
            } else {
                $idsToDelete = $query
                    ->orderByDesc('id')
                    ->pluck('id')
                    ->map(static fn ($id): int => (int) $id)
                    ->all();
            }

            // For non-user tables that keep pre-backup rows in-place ONLY when they won't block child deletes:
            // deleting all post-backup rows (and all current rows of child-free tables) by exact PK avoids any
            // stale unique conflicts while holding ZERO gap locks on Shop B!
            if ($table !== 'users' && $backupIds !== [] && $this->shouldKeepPreBackupRowsInPlace($table)) {
                $backupIdMap = array_flip($backupIds);
                $idsToDelete = array_values(array_filter(
                    $idsToDelete,
                    static fn (int $id): bool => ! isset($backupIdMap[$id])
                ));
            }

            foreach (array_chunk($idsToDelete, $chunkSize) as $chunk) {
                DB::table($table)->whereIn('id', $chunk)->delete();
            }

            $this->markStepCompleted($shopId, (int) $lockedRun->id, RecoveryStepName::RESTORE_CLEANUP, $table, [
                'deleted_count' => count($idsToDelete),
            ]);
            $this->renewRestoreLease($lockedRun);
        }, 5);
    }

    /**
     * Restore rows for one table strictly inside $shopId, preserving safe original PKs
     * and remapping occupied foreign-tenant PKs cleanly via $idMap (DR-Q3).
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{0: int, 1: IdRemapRegistry}
     */
    private function restoreTableForShop(
        int $shopId,
        RecoveryRun $run,
        string $leaseToken,
        string $table,
        array $rows,
    ): array {
        // Self-FK 3 on journal_entries: insert/restore original entries strictly BEFORE reversal entries!
        if ($table === 'journal_entries') {
            usort($rows, static function (array $a, array $b): int {
                $aRev = isset($a['reversed_entry_id']) && $a['reversed_entry_id'] !== null ? 1 : 0;
                $bRev = isset($b['reversed_entry_id']) && $b['reversed_entry_id'] !== null ? 1 : 0;
                if ($aRev !== $bRev) {
                    return $aRev <=> $bRev;
                }

                return ((int) ($a['id'] ?? 0)) <=> ((int) ($b['id'] ?? 0));
            });
        }

        return DB::transaction(function () use ($shopId, $run, $leaseToken, $table, $rows): array {
            Shop::query()->lockForUpdate()->findOrFail($shopId);

            $lockedRun = $this->lockAndVerifyRestoreLease($shopId, (int) $run->id, $leaseToken);
            $txIdMap = IdRemapRegistry::fromCheckpoint($lockedRun->decodedCheckpoint());

            if ($this->isStepFinished($shopId, (int) $lockedRun->id, RecoveryStepName::RESTORE_TABLE, $table)) {
                $this->renewRestoreLease($lockedRun);

                return [0, $txIdMap];
            }

            $generatedCols = TenantTableTopology::generatedColumnsForTable($table);
            $fkMap = TenantTableTopology::foreignKeyColumns()[$table] ?? [];
            $polyCols = TenantTableTopology::polymorphicColumns()[$table] ?? [];

            $restored = 0;

            foreach ($rows as $rawRow) {
                if (! is_array($rawRow)) {
                    continue;
                }

                $origId = (int) ($rawRow['id'] ?? 0);
                if ($origId <= 0) {
                    continue;
                }

                // Never restore a row belonging to a different shop even if snapshot JSON was somehow inconsistent.
                if ((int) ($rawRow['shop_id'] ?? 0) !== $shopId) {
                    throw RecoveryException::backupShopMismatch($shopId, (int) ($rawRow['shop_id'] ?? 0));
                }

                $prepared = $rawRow;
                foreach ($generatedCols as $genCol) {
                    unset($prepared[$genCol]);
                }

                // Remap every dependent FK column using $txIdMap (DR-Q3).
                foreach ($fkMap as $column => $parentTable) {
                    if (array_key_exists($column, $prepared) && $prepared[$column] !== null) {
                        $prepared[$column] = $txIdMap->resolve($parentTable, (int) $prepared[$column]);
                    }
                }

                // Remap every polymorphic (type, id) column pair using $txIdMap (DR-Q3).
                foreach ($polyCols as $poly) {
                    $typeCol = $poly['type_column'];
                    $idCol = $poly['id_column'];
                    if (isset($prepared[$typeCol], $prepared[$idCol]) && $prepared[$idCol] !== null) {
                        $targetTable = TenantTableTopology::morphClassToTable((string) $prepared[$typeCol]);
                        if ($targetTable !== null) {
                            $prepared[$idCol] = $txIdMap->resolve($targetTable, (int) $prepared[$idCol]);
                        }
                    }
                }

                // Remap embedded JSON references (receipt_deliveries.payload_json, sync_operations.result_payload, idempotency_keys.response_body).
                $prepared = $this->remapEmbeddedJsonReferences($table, $prepared, $txIdMap);

                // Safe PK check: NEVER overwrite a row belonging to another tenant!
                $targetId = $txIdMap->has($table, $origId) ? $txIdMap->resolve($table, $origId) : $origId;

                $existingRow = DB::table($table)
                    ->where('id', $targetId)
                    ->lockForUpdate()
                    ->first(['id', 'shop_id']);

                if ($existingRow === null) {
                    // Target PK is unoccupied -> preserve safe original PK!
                    $prepared['id'] = $targetId;
                    DB::table($table)->insert($prepared);
                    $txIdMap->record($table, $origId, $targetId);
                } elseif ((int) $existingRow->shop_id === $shopId) {
                    // Target PK belongs to THIS shop -> update in-place idempotently!
                    $updateData = $prepared;
                    unset($updateData['id']);
                    DB::table($table)
                        ->where('id', $targetId)
                        ->where('shop_id', $shopId)
                        ->update($updateData);
                    $txIdMap->record($table, $origId, $targetId);
                } else {
                    // Target PK is occupied by ANOTHER tenant -> NEVER overwrite! Allocate fresh PK & record remap (DR-Q3)!
                    $insertData = $prepared;
                    unset($insertData['id']);
                    $newId = (int) DB::table($table)->insertGetId($insertData);
                    $txIdMap->record($table, $origId, $newId);
                }

                $restored++;
            }

            // Persist updated id_map, renewed lease, & step checkpoint atomically!
            $cp = $lockedRun->decodedCheckpoint();
            $cp['stage'] = 'restore_table:'.$table;
            $cp['id_map'] = $txIdMap->toArray();
            $lockedRun->update([
                'checkpoint_json' => json_encode($cp, JSON_THROW_ON_ERROR),
                'leased_until' => now()->addSeconds($this->resolveLeaseSeconds()),
            ]);

            $this->markStepCompleted($shopId, (int) $lockedRun->id, RecoveryStepName::RESTORE_TABLE, $table, [
                'restored_count' => $restored,
            ]);

            return [$restored, $txIdMap];
        }, 5);
    }

    /**
     * @param  array<string, mixed>  $backupShopRow
     */
    private function restoreShopRootColumns(
        int $shopId,
        RecoveryRun $run,
        string $leaseToken,
        array $backupShopRow,
        bool $includeOwnerUserId,
    ): void {
        DB::transaction(function () use ($shopId, $run, $leaseToken, $backupShopRow, $includeOwnerUserId): void {
            Shop::query()->lockForUpdate()->findOrFail($shopId);

            $lockedRun = $this->lockAndVerifyRestoreLease($shopId, (int) $run->id, $leaseToken);

            if ($this->isStepFinished($shopId, (int) $lockedRun->id, RecoveryStepName::RESTORE_TABLE, '__shop_root__')) {
                $this->renewRestoreLease($lockedRun);

                return;
            }

            if ($backupShopRow !== []) {
                $update = $backupShopRow;
                unset($update['id']);
                if (! $includeOwnerUserId) {
                    unset($update['owner_user_id']);
                }

                DB::table('shops')->where('id', $shopId)->update($update);
            }

            $this->markStepCompleted($shopId, (int) $lockedRun->id, RecoveryStepName::RESTORE_TABLE, '__shop_root__', [
                'updated' => $backupShopRow !== [],
            ]);
            $this->renewRestoreLease($lockedRun);
        }, 5);
    }

    /**
     * Remap embedded entity PK references inside known JSON columns recursively according to
     * explicit per-table schemas whenever parent PKs were remapped (DR-Q3, F-P5-09).
     *
     * Arbitrary numeric fields, unknown keys, and original JSON encodings (when unchanged) are preserved untouched.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function remapEmbeddedJsonReferences(string $table, array $row, IdRemapRegistry $idMap): array
    {
        if ($idMap->remappedOnly() === []) {
            return $row;
        }

        if ($table === 'receipt_deliveries' && isset($row['payload_json']) && is_string($row['payload_json'])) {
            $row['payload_json'] = $this->remapJsonColumnValue(
                $row['payload_json'],
                $this->receiptDeliveryPayloadJsonSchema(),
                $idMap,
            );
        }

        if ($table === 'sync_operations' && isset($row['result_payload']) && is_string($row['result_payload'])) {
            $row['result_payload'] = $this->remapJsonColumnValue(
                $row['result_payload'],
                $this->syncResultPayloadJsonSchema(),
                $idMap,
            );
        }

        if ($table === 'journal_entries' && isset($row['metadata']) && is_string($row['metadata'])) {
            $row['metadata'] = $this->remapJsonColumnValue(
                $row['metadata'],
                $this->journalMetadataJsonSchema(),
                $idMap,
            );
        }

        if ($table === 'idempotency_keys' && isset($row['response_body']) && is_string($row['response_body'])) {
            $resourceTable = TenantTableTopology::morphClassToTable(
                isset($row['resource_type']) ? (string) $row['resource_type'] : null
            );
            $row['response_body'] = $this->remapJsonColumnValue(
                $row['response_body'],
                $this->idempotencyResponseBodyJsonSchema($resourceTable),
                $idMap,
            );
        }

        return $row;
    }

    /**
     * @param  array<string, string|array<string, mixed>>  $schema
     */
    private function remapJsonColumnValue(string $rawJson, array $schema, IdRemapRegistry $idMap): string
    {
        $decoded = json_decode($rawJson, true);
        if (! is_array($decoded)) {
            return $rawJson;
        }

        $remapped = $idMap->remapJsonStructure($decoded, $schema);
        if ($remapped === $decoded) {
            return $rawJson;
        }

        return json_encode($remapped, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, string|array<string, mixed>>
     */
    private function receiptDeliveryPayloadJsonSchema(): array
    {
        return [
            'invoice_id' => 'invoices',
            'branch_id' => 'branches',
            'items' => [
                'type' => 'list',
                'item_schema' => [
                    'gold_item_id' => 'gold_items',
                    'invoice_item_id' => 'invoice_items',
                ],
            ],
        ];
    }

    /**
     * @return array<string, string|array<string, mixed>>
     */
    private function syncResultPayloadJsonSchema(): array
    {
        return [
            'invoice_id' => 'invoices',
            'business_period_id' => 'business_periods',
            'treasury_id' => 'treasuries',
            'receipt_delivery_id' => 'receipt_deliveries',
            'blocked_treasury_id' => 'treasuries',
            'selected_treasury_id' => 'treasuries',
        ];
    }

    /**
     * @return array<string, string|array<string, mixed>>
     */
    private function journalMetadataJsonSchema(): array
    {
        return [
            'invoice_id' => 'invoices',
            'gold_item_id' => 'gold_items',
            'merchant_id' => 'merchants',
            'branch_id' => 'branches',
            'treasury_id' => 'treasuries',
            'sync_operation_id' => 'sync_operations',
            'device_id' => 'pos_devices',
            'blocked_business_period_id' => 'business_periods',
            'posted_business_period_id' => 'business_periods',
            'blocked_treasury_id' => 'treasuries',
            'selected_treasury_id' => 'treasuries',
            'resolved_by_user_id' => 'users',
            'original_submitted_by_user_id' => 'users',
            'merchant_purchase_id' => 'merchant_purchases',
            'merchant_settlement_id' => 'merchant_settlements',
            'merchant_payment_id' => 'merchant_payments',
        ];
    }

    /**
     * Declarative recursive schema for `idempotency_keys.response_body` (`{ success, message, data: {...} }`).
     * Only explicitly defined entity reference fields are remapped; arbitrary numeric values and unknown fields
     * are preserved verbatim.
     *
     * @return array<string, string|array<string, mixed>>
     */
    private function idempotencyResponseBodyJsonSchema(?string $resourceTable): array
    {
        $goldItemNestedSchema = [
            'id' => 'gold_items',
            'branch_id' => 'branches',
            'merchant_id' => 'merchants',
            'consignment_receipt_id' => 'consignment_receipts',
            'source_scrap_lot_id' => 'scrap_gold_lots',
            'in_transit_transfer_id' => 'branch_transfers',
            'workshop_order_id' => 'workshop_orders',
            'workshop_receipt_id' => 'workshop_receipts',
            'created_by' => 'users',
        ];

        $treasuryMovementItemSchema = [
            'id' => 'treasury_movements',
            'treasury_id' => 'treasuries',
            'branch_id' => 'branches',
            'created_by' => 'users',
            'source_id' => ['type' => 'polymorphic', 'type_field' => 'source_type'],
        ];

        $inventoryMovementItemSchema = [
            'id' => 'inventory_movements',
            'gold_item_id' => 'gold_items',
            'branch_id' => 'branches',
            'from_branch_id' => 'branches',
            'to_branch_id' => 'branches',
            'created_by' => 'users',
            'source_id' => ['type' => 'polymorphic', 'type_field' => 'source_type'],
        ];

        $receiptDeliveryObjectSchema = [
            'id' => 'receipt_deliveries',
            'invoice_id' => 'invoices',
            'branch_id' => 'branches',
        ];

        $dailyClosingObjectSchema = [
            'id' => 'daily_closings',
            'business_period_id' => 'business_periods',
            'closed_by' => 'users',
        ];

        $businessPeriodObjectSchema = [
            'id' => 'business_periods',
            'opened_by' => 'users',
            'closed_by' => 'users',
            'daily_closing' => ['type' => 'object', 'schema' => $dailyClosingObjectSchema],
        ];

        $invoiceItemSchema = [
            'id' => 'invoice_items',
            'invoice_id' => 'invoices',
            'gold_item_id' => 'gold_items',
            'merchant_id' => 'merchants',
            'gold_item' => ['type' => 'object', 'schema' => $goldItemNestedSchema],
        ];

        $itemsSchema = match ($resourceTable) {
            'invoices' => $invoiceItemSchema,
            'branch_transfers' => [
                'id' => 'branch_transfer_items',
                'branch_transfer_id' => 'branch_transfers',
                'gold_item_id' => 'gold_items',
                'accepted_by' => 'users',
                'gold_item' => ['type' => 'object', 'schema' => $goldItemNestedSchema],
            ],
            'branch_transfer_receipts' => [
                'id' => 'branch_transfer_receipt_items',
                'branch_transfer_id' => 'branch_transfers',
                'branch_transfer_item_id' => 'branch_transfer_items',
                'gold_item_id' => 'gold_items',
                'gold_item' => ['type' => 'object', 'schema' => $goldItemNestedSchema],
            ],
            'merchant_settlements' => [
                'id' => 'merchant_settlement_items',
                'merchant_settlement_id' => 'merchant_settlements',
                'gold_item_id' => 'gold_items',
                'gold_item' => ['type' => 'object', 'schema' => $goldItemNestedSchema],
            ],
            'workshop_receipts', 'consignment_receipts' => $goldItemNestedSchema,
            default => [
                'invoice_id' => 'invoices',
                'gold_item_id' => 'gold_items',
                'branch_transfer_id' => 'branch_transfers',
                'branch_transfer_item_id' => 'branch_transfer_items',
                'merchant_settlement_id' => 'merchant_settlements',
                'merchant_id' => 'merchants',
                'gold_item' => ['type' => 'object', 'schema' => $goldItemNestedSchema],
            ],
        };

        $dataSchema = [
            'branch_id' => 'branches',
            'from_branch_id' => 'branches',
            'to_branch_id' => 'branches',
            'treasury_id' => 'treasuries',
            'blocked_treasury_id' => 'treasuries',
            'selected_treasury_id' => 'treasuries',
            'business_period_id' => 'business_periods',
            'blocked_business_period_id' => 'business_periods',
            'posted_business_period_id' => 'business_periods',
            'merchant_id' => 'merchants',
            'invoice_id' => 'invoices',
            'result_invoice_id' => 'invoices',
            'gold_item_id' => 'gold_items',
            'source_scrap_lot_id' => 'scrap_gold_lots',
            'in_transit_transfer_id' => 'branch_transfers',
            'scrap_lot_id' => 'scrap_gold_lots',
            'workshop_order_id' => 'workshop_orders',
            'workshop_receipt_id' => 'workshop_receipts',
            'consignment_receipt_id' => 'consignment_receipts',
            'branch_transfer_id' => 'branch_transfers',
            'journal_entry_id' => 'journal_entries',
            'reversal_journal_entry_id' => 'journal_entries',
            'reversed_entry_id' => 'journal_entries',
            'device_id' => 'pos_devices',
            'receipt_delivery_id' => 'receipt_deliveries',
            'sold_by' => 'users',
            'created_by' => 'users',
            'received_by' => 'users',
            'dispatched_by' => 'users',
            'approved_by' => 'users',
            'cancelled_by' => 'users',
            'closed_by' => 'users',
            'opened_by' => 'users',
            'submitted_by_user_id' => 'users',
            'resolved_by_user_id' => 'users',
            'source_id' => ['type' => 'polymorphic', 'type_field' => 'source_type'],
            'branch' => ['type' => 'object', 'schema' => ['id' => 'branches']],
            'from_branch' => ['type' => 'object', 'schema' => ['id' => 'branches']],
            'to_branch' => ['type' => 'object', 'schema' => ['id' => 'branches']],
            'treasury' => ['type' => 'object', 'schema' => ['id' => 'treasuries', 'branch_id' => 'branches']],
            'blocked_treasury' => ['type' => 'object', 'schema' => ['id' => 'treasuries', 'branch_id' => 'branches']],
            'selected_treasury' => ['type' => 'object', 'schema' => ['id' => 'treasuries', 'branch_id' => 'branches']],
            'merchant' => ['type' => 'object', 'schema' => ['id' => 'merchants', 'created_by' => 'users']],
            'device' => ['type' => 'object', 'schema' => ['id' => 'pos_devices', 'branch_id' => 'branches', 'registered_by' => 'users', 'revoked_by' => 'users']],
            'receipt_delivery' => ['type' => 'object', 'schema' => $receiptDeliveryObjectSchema],
            'daily_closing' => ['type' => 'object', 'schema' => $dailyClosingObjectSchema],
            'closed_period' => ['type' => 'object', 'schema' => $businessPeriodObjectSchema],
            'next_period' => ['type' => 'object', 'schema' => $businessPeriodObjectSchema],
            'result_payload' => ['type' => 'object', 'schema' => $this->syncResultPayloadJsonSchema()],
            'result_invoice' => [
                'type' => 'object',
                'schema' => [
                    'id' => 'invoices',
                    'branch_id' => 'branches',
                    'treasury_id' => 'treasuries',
                    'business_period_id' => 'business_periods',
                    'sold_by' => 'users',
                    'branch' => ['type' => 'object', 'schema' => ['id' => 'branches']],
                    'treasury' => ['type' => 'object', 'schema' => ['id' => 'treasuries', 'branch_id' => 'branches']],
                    'items' => ['type' => 'list', 'item_schema' => $invoiceItemSchema],
                    'treasury_movements' => ['type' => 'list', 'item_schema' => $treasuryMovementItemSchema],
                    'receipt_delivery' => ['type' => 'object', 'schema' => $receiptDeliveryObjectSchema],
                ],
            ],
            'items' => ['type' => 'list', 'item_schema' => $itemsSchema],
            'treasury_movements' => ['type' => 'list', 'item_schema' => $treasuryMovementItemSchema],
            'inventory_movements' => ['type' => 'list', 'item_schema' => $inventoryMovementItemSchema],
            'lines' => [
                'type' => 'list',
                'item_schema' => [
                    'id' => 'journal_lines',
                    'journal_entry_id' => 'journal_entries',
                    'ledger_account_id' => 'ledger_accounts',
                    'merchant_id' => 'merchants',
                ],
            ],
            'receipts' => [
                'type' => 'list',
                'item_schema' => [
                    'id' => 'branch_transfer_receipts',
                    'branch_id' => 'branches',
                    'branch_transfer_id' => 'branch_transfers',
                    'received_by' => 'users',
                    'items' => [
                        'type' => 'list',
                        'item_schema' => [
                            'id' => 'branch_transfer_receipt_items',
                            'branch_transfer_id' => 'branch_transfers',
                            'branch_transfer_item_id' => 'branch_transfer_items',
                            'gold_item_id' => 'gold_items',
                        ],
                    ],
                ],
            ],
        ];

        if ($resourceTable !== null) {
            $dataSchema['id'] = $resourceTable;
        }

        return [
            'data' => [
                'type' => 'object',
                'schema' => $dataSchema,
            ],
        ];
    }

    /**
     * Post-restore polymorphic reconciliation pass: once ALL 34 tenant tables are restored and `$idMap` is complete,
     * ensure every polymorphic (type, id) link in Shop A points to the final remapped parent PK (DR-Q3).
     *
     * Note: Only runs updates for targets that were actually remapped (oldId !== newId), preserving zero-cost no-op
     * when all original PKs were preserved safely.
     */
    private function remapPolymorphicColumnsPostRestore(int $shopId, IdRemapRegistry $idMap): int
    {
        $remappedEntities = $idMap->remappedOnly();
        if ($remappedEntities === []) {
            return 0;
        }

        $orderIndex = array_flip(TenantTableTopology::restoreOrder());
        $updatedCount = 0;

        foreach (TenantTableTopology::polymorphicColumns() as $table => $polySpecs) {
            $tableOrder = $orderIndex[$table] ?? PHP_INT_MAX;

            foreach ($polySpecs as $spec) {
                $typeCol = $spec['type_column'];
                $idCol = $spec['id_column'];

                $rows = DB::table($table)
                    ->where('shop_id', $shopId)
                    ->whereNotNull($typeCol)
                    ->whereNotNull($idCol)
                    ->get(['id', $typeCol, $idCol]);

                foreach ($rows as $row) {
                    $targetTable = TenantTableTopology::morphClassToTable((string) $row->{$typeCol});
                    if ($targetTable === null || ! isset($remappedEntities[$targetTable])) {
                        continue;
                    }

                    // Only remap polymorphic targets restored STRICTLY AFTER $table so already-remapped
                    // earlier targets (where targetOrder < tableOrder) can NEVER be double-remapped!
                    $targetOrder = $orderIndex[$targetTable] ?? -1;
                    if ($targetOrder <= $tableOrder) {
                        continue;
                    }

                    $currentTargetId = (int) $row->{$idCol};
                    if (isset($remappedEntities[$targetTable][$currentTargetId])) {
                        $newTargetId = $remappedEntities[$targetTable][$currentTargetId];
                        DB::table($table)
                            ->where('id', (int) $row->id)
                            ->where('shop_id', $shopId)
                            ->update([$idCol => $newTargetId]);
                        $updatedCount++;
                    }
                }
            }
        }

        // Also update sync_operations.result_payload.receipt_delivery_id if receipt_deliveries (which restores
        // strictly after sync_operations in TenantTableTopology::restoreOrder()) had any remapped PKs (F-P5-09).
        if (isset($remappedEntities['receipt_deliveries'])) {
            $syncRows = DB::table('sync_operations')
                ->where('shop_id', $shopId)
                ->whereNotNull('result_payload')
                ->get(['id', 'result_payload']);

            $lateSchema = ['receipt_delivery_id' => 'receipt_deliveries'];
            foreach ($syncRows as $syncRow) {
                $rawPayload = (string) $syncRow->result_payload;
                $patchedPayload = $this->remapJsonColumnValue($rawPayload, $lateSchema, $idMap);
                if ($patchedPayload !== $rawPayload) {
                    DB::table('sync_operations')
                        ->where('id', (int) $syncRow->id)
                        ->where('shop_id', $shopId)
                        ->update(['result_payload' => $patchedPayload]);
                    $updatedCount++;
                }
            }
        }

        return $updatedCount;
    }

    private function shouldKeepPreBackupRowsInPlace(string $table): bool
    {
        // Keep root master records in-place when they already exist for this shop (updated in restore_table)
        // so FK-referenced pre-backup master IDs & auth sessions remain undisturbed while all post-backup rows are deleted.
        return in_array($table, [
            'shop_settings',
            'branches',
            'users',
            'branch_user',
            'merchants',
            'ledger_accounts',
            'business_periods',
            'treasuries',
        ], true);
    }

    private function resolveLeaseSeconds(): int
    {
        return max(1, (int) config('recovery.lease_seconds', 120));
    }

    private function lockAndVerifyRestoreLease(int $shopId, int $runId, string $leaseToken): RecoveryRun
    {
        /** @var RecoveryRun $lockedRun */
        $lockedRun = RecoveryRun::query()
            ->where('shop_id', $shopId)
            ->where('id', $runId)
            ->lockForUpdate()
            ->firstOrFail();

        if (
            ! $lockedRun->status->isActive()
            || $lockedRun->lease_token === null
            || ! hash_equals($lockedRun->lease_token, $leaseToken)
            || $lockedRun->leased_until === null
            || ! $lockedRun->leased_until->gt(now())
        ) {
            throw RecoveryException::recoveryLeaseLost($shopId);
        }

        return $lockedRun;
    }

    private function renewRestoreLease(RecoveryRun $lockedRun): void
    {
        $lockedRun->update([
            'leased_until' => now()->addSeconds($this->resolveLeaseSeconds()),
        ]);
    }

    private function hasAnyRestoreTableStep(int $shopId, int $runId): bool
    {
        return RecoveryRunStep::query()
            ->where('shop_id', $shopId)
            ->where('recovery_run_id', $runId)
            ->where('step_name', RecoveryStepName::RESTORE_TABLE->value)
            ->exists();
    }

    private function isStepFinished(int $shopId, int $runId, RecoveryStepName $stepName, string $itemKey): bool
    {
        $status = RecoveryRunStep::query()
            ->where('shop_id', $shopId)
            ->where('recovery_run_id', $runId)
            ->where('step_name', $stepName->value)
            ->where('item_key', $itemKey)
            ->value('status');

        return in_array($status, [RecoveryStepStatus::COMPLETED->value, RecoveryStepStatus::SKIPPED->value], true);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function markStepCompleted(
        int $shopId,
        int $runId,
        RecoveryStepName $stepName,
        string $itemKey,
        array $result = [],
    ): void {
        $now = now();
        RecoveryRunStep::query()->updateOrCreate(
            [
                'shop_id' => $shopId,
                'recovery_run_id' => $runId,
                'step_name' => $stepName->value,
                'item_key' => $itemKey,
            ],
            [
                'status' => RecoveryStepStatus::COMPLETED,
                'attempt_count' => 1,
                'result_json' => json_encode($result, JSON_THROW_ON_ERROR),
                'error_message' => null,
                'started_at' => $now,
                'completed_at' => $now,
            ]
        );
    }

    /**
     * @param  array<int, mixed>  $rows
     * @return list<int>
     */
    private function extractIdsFromRows(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if (is_array($row) && isset($row['id']) && is_numeric($row['id'])) {
                $ids[] = (int) $row['id'];
            }
        }

        return $ids;
    }
}
