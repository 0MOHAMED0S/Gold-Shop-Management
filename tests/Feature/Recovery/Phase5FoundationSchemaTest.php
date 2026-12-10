<?php

namespace Tests\Feature\Recovery;

use App\Enums\RecoveryDiscrepancyCategory;
use App\Enums\RecoveryDiscrepancyStatus;
use App\Enums\RecoveryDiscrepancyType;
use App\Enums\RecoveryRunStatus;
use App\Enums\RecoveryStepName;
use App\Enums\RecoveryStepStatus;
use App\Enums\RecoveryVerdict;
use App\Models\Branch;
use App\Models\Invoice;
use App\Models\RecoveryDiscrepancy;
use App\Models\RecoveryDiscrepancyReview;
use App\Models\RecoveryRun;
use App\Models\RecoveryRunStep;
use App\Models\Shop;
use App\Models\Treasury;
use App\Models\User;
use App\Support\Recovery\TenantTableTopology;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Support\TruncatesDatabaseTables;
use Tests\TestCase;

class Phase5FoundationSchemaTest extends TestCase
{
    use DatabaseTruncation;
    use TruncatesDatabaseTables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    protected function tearDown(): void
    {
        try {
            $this->truncateAllTables();
        } finally {
            parent::tearDown();
        }
    }

    public function test_phase_5_tables_use_innodb_without_implicit_on_update_timestamps(): void
    {
        $newTables = [
            'recovery_runs',
            'recovery_run_steps',
            'recovery_discrepancies',
            'recovery_discrepancy_reviews',
        ];

        foreach ($newTables as $table) {
            $row = DB::selectOne("SHOW CREATE TABLE `{$table}`");
            $ddl = (string) $row->{'Create Table'};

            $this->assertStringContainsString('ENGINE=InnoDB', $ddl, "Table {$table} must use InnoDB.");
            $this->assertStringNotContainsStringIgnoringCase(
                'ON UPDATE current_timestamp',
                $ddl,
                "Table {$table} must not contain implicit ON UPDATE CURRENT_TIMESTAMP."
            );
        }
    }

    public function test_dr_q4_invoices_operation_number_is_nullable_unique_per_shop_and_cross_shop_independent(): void
    {
        $shopA = Shop::factory()->branchless()->create(['code' => 'SHP-P5A']);
        $shopB = Shop::factory()->branchless()->create(['code' => 'SHP-P5B']);

        $trsA = Treasury::query()->create([
            'shop_id' => $shopA->id,
            'branch_id' => null,
            'code' => 'TRS-MAIN',
            'name' => 'Shop A Treasury',
            'currency_code' => 'EGP',
            'balance_piasters' => 0,
            'is_active' => true,
        ]);

        $trsB = Treasury::query()->create([
            'shop_id' => $shopB->id,
            'branch_id' => null,
            'code' => 'TRS-MAIN',
            'name' => 'Shop B Treasury',
            'currency_code' => 'EGP',
            'balance_piasters' => 0,
            'is_active' => true,
        ]);

        // Legacy/nullable backward compatibility: multiple NULL operation_number rows allowed.
        $legacy1 = Invoice::query()->create([
            'shop_id' => $shopA->id,
            'branch_id' => null,
            'treasury_id' => $trsA->id,
            'invoice_number' => 'INV-000001',
            'operation_number' => null,
            'subtotal_piasters' => 100_000,
            'total_piasters' => 100_000,
            'total_weight_mg' => 1_000,
            'sold_at' => now(),
        ]);
        $legacy2 = Invoice::query()->create([
            'shop_id' => $shopA->id,
            'branch_id' => null,
            'treasury_id' => $trsA->id,
            'invoice_number' => 'INV-000002',
            'operation_number' => null,
            'subtotal_piasters' => 100_000,
            'total_piasters' => 100_000,
            'total_weight_mg' => 1_000,
            'sold_at' => now(),
        ]);
        $this->assertNull($legacy1->operation_number);
        $this->assertNull($legacy2->operation_number);

        // Identical operation_number ('OP-500') succeeds across Shop A and Shop B independently!
        $invA = Invoice::query()->create([
            'shop_id' => $shopA->id,
            'branch_id' => null,
            'treasury_id' => $trsA->id,
            'invoice_number' => 'INV-000003',
            'operation_number' => 'OP-500',
            'subtotal_piasters' => 1_200_000,
            'total_piasters' => 1_200_000,
            'total_weight_mg' => 10_000,
            'sold_at' => now(),
        ]);
        $invB = Invoice::query()->create([
            'shop_id' => $shopB->id,
            'branch_id' => null,
            'treasury_id' => $trsB->id,
            'invoice_number' => 'INV-000003',
            'operation_number' => 'OP-500',
            'subtotal_piasters' => 1_800_000,
            'total_piasters' => 1_800_000,
            'total_weight_mg' => 15_000,
            'sold_at' => now(),
        ]);
        $this->assertSame('OP-500', $invA->operation_number);
        $this->assertSame('OP-500', $invB->operation_number);

        // Duplicate operation_number within SAME shop rejected by InnoDB UNIQUE(shop_id, operation_number)!
        $this->expectException(QueryException::class);
        Invoice::query()->create([
            'shop_id' => $shopA->id,
            'branch_id' => null,
            'treasury_id' => $trsA->id,
            'invoice_number' => 'INV-000004',
            'operation_number' => 'OP-500',
            'subtotal_piasters' => 500_000,
            'total_piasters' => 500_000,
            'total_weight_mg' => 5_000,
            'sold_at' => now(),
        ]);
    }

    public function test_recovery_runs_single_active_slot_composite_fks_and_review_immutability(): void
    {
        $shopA = Shop::factory()->branched()->create(['code' => 'SHP-R5A']);
        $shopB = Shop::factory()->branched()->create(['code' => 'SHP-R5B']);
        $branchA = Branch::factory()->create(['shop_id' => $shopA->id, 'code' => 'BR-01']);
        $branchB = Branch::factory()->create(['shop_id' => $shopB->id, 'code' => 'BR-01']);
        $ownerA = User::factory()->forShop($shopA)->allBranches()->create();

        // 1. Active run on Shop A AND active run on Shop B coexist concurrently (no cross-shop blocking!).
        $runA1 = RecoveryRun::query()->create([
            'shop_id' => $shopA->id,
            'run_key' => 'run-a-1',
            'status' => RecoveryRunStatus::STARTED,
            'verdict' => RecoveryVerdict::PENDING,
            'checkpoint_json' => json_encode(['step' => 'started', 'id_map' => []], JSON_THROW_ON_ERROR),
            'triggered_by' => $ownerA->id,
        ]);

        $runB1 = RecoveryRun::query()->create([
            'shop_id' => $shopB->id,
            'run_key' => 'run-b-1',
            'status' => RecoveryRunStatus::REPLAYING_OPS,
            'verdict' => RecoveryVerdict::PENDING,
            'checkpoint_json' => json_encode(['step' => 'replaying_ops', 'id_map' => []], JSON_THROW_ON_ERROR),
        ]);

        $this->assertSame(1, (int) $runA1->fresh()->active_slot);
        $this->assertSame(1, (int) $runB1->fresh()->active_slot);

        // 2. Second concurrent active run on Shop A is rejected by InnoDB UNIQUE(shop_id, active_slot)!
        try {
            RecoveryRun::query()->create([
                'shop_id' => $shopA->id,
                'run_key' => 'run-a-2-concurrent',
                'status' => RecoveryRunStatus::VALIDATING_SOURCES,
                'verdict' => RecoveryVerdict::PENDING,
                'checkpoint_json' => '{}',
            ]);
            $this->fail('Expected QueryException on second active recovery_run for same shop.');
        } catch (QueryException) {
            // expected
        }

        // 3. Completing runA1 clears active_slot to NULL so Shop A can run a subsequent recovery!
        $runA1->update([
            'status' => RecoveryRunStatus::COMPLETED_WITH_DISCREPANCIES,
            'verdict' => RecoveryVerdict::DISCREPANCIES_DETECTED,
            'completed_at' => now(),
        ]);
        $this->assertNull($runA1->fresh()->active_slot);

        $runA2 = RecoveryRun::query()->create([
            'shop_id' => $shopA->id,
            'run_key' => 'run-a-2-sequential',
            'status' => RecoveryRunStatus::COMPLETED,
            'verdict' => RecoveryVerdict::MATCHED,
            'checkpoint_json' => '{}',
            'completed_at' => now(),
        ]);
        $this->assertNull($runA2->fresh()->active_slot);

        // 4. Composite same-shop FK blocks cross-shop recovery_run_steps & recovery_discrepancies!
        try {
            DB::table('recovery_run_steps')->insert([
                'shop_id' => $shopB->id,
                'recovery_run_id' => $runA1->id,
                'step_name' => RecoveryStepName::REPLAY_OP->value,
                'item_key' => 'OP-500',
                'status' => RecoveryStepStatus::COMPLETED->value,
                'attempt_count' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('Expected QueryException on cross-shop recovery_run_steps insert.');
        } catch (QueryException) {
            // expected
        }

        try {
            DB::table('recovery_discrepancies')->insert([
                'uuid' => (string) str()->uuid(),
                'shop_id' => $shopA->id,
                'recovery_run_id' => $runA1->id,
                'branch_id' => $branchB->id, // foreign shop's branch!
                'category' => RecoveryDiscrepancyCategory::MISSING->value,
                'discrepancy_type' => RecoveryDiscrepancyType::ORPHANED_EXTERNAL_RECEIPT->value,
                'status' => RecoveryDiscrepancyStatus::MANUAL_REVIEW_REQUIRED->value,
                'discrepancy_fingerprint' => hash('sha256', 'cross-branch-attempt'),
                'details_json' => '{}',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('Expected QueryException on cross-shop discrepancy branch_id.');
        } catch (QueryException) {
            // expected
        }

        // 5. Same-shop step, discrepancy, and immutable RecoveryDiscrepancyReview succeed & protect against delete!
        RecoveryRunStep::query()->create([
            'shop_id' => $shopA->id,
            'recovery_run_id' => $runA1->id,
            'step_name' => RecoveryStepName::REPLAY_OP,
            'item_key' => 'OP-500',
            'status' => RecoveryStepStatus::COMPLETED,
            'attempt_count' => 1,
        ]);

        $disc = RecoveryDiscrepancy::query()->create([
            'shop_id' => $shopA->id,
            'recovery_run_id' => $runA1->id,
            'branch_id' => $branchA->id,
            'category' => RecoveryDiscrepancyCategory::MISSING,
            'discrepancy_type' => RecoveryDiscrepancyType::ORPHANED_EXTERNAL_RECEIPT,
            'status' => RecoveryDiscrepancyStatus::MANUAL_REVIEW_REQUIRED,
            'discrepancy_fingerprint' => RecoveryDiscrepancy::buildFingerprint(
                $shopA->id,
                RecoveryDiscrepancyType::ORPHANED_EXTERNAL_RECEIPT,
                'OP-500',
                'INV-000001',
                "rcpt:v1:{$shopA->id}:INV-000001",
                'EXT-RCPT-1'
            ),
            'operation_number' => 'OP-500',
            'invoice_number' => 'INV-000001',
            'details_json' => json_encode(['note' => 'orphan'], JSON_THROW_ON_ERROR),
        ]);

        $review = RecoveryDiscrepancyReview::query()->create([
            'shop_id' => $shopA->id,
            'recovery_discrepancy_id' => $disc->id,
            'previous_status' => RecoveryDiscrepancyStatus::MANUAL_REVIEW_REQUIRED,
            'new_status' => RecoveryDiscrepancyStatus::REVIEWED_ACKNOWLEDGED,
            'reason' => 'Investigating missing cashier record against physical slip.',
            'notes' => 'Checked Branch 1 paper binder.',
            'actor_user_id' => $ownerA->id,
        ]);

        // Immutability check on RecoveryDiscrepancyReview (DR-Q5 & Invariant #7).
        try {
            $review->update(['reason' => 'Tampered reason']);
            $this->fail('Expected LogicException on RecoveryDiscrepancyReview update.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('immutable', $e->getMessage());
        }

        try {
            $review->delete();
            $this->fail('Expected LogicException on RecoveryDiscrepancyReview delete.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('immutable', $e->getMessage());
        }

        // ON DELETE RESTRICT prevents hard-deleting recovery_runs with children!
        $this->expectException(QueryException::class);
        DB::table('recovery_runs')->where('id', $runA1->id)->delete();
    }

    public function test_t_rec_07_tenant_table_topology_covers_100_percent_of_live_schema_and_respects_fk_dag(): void
    {
        $rawTables = DB::select('SHOW TABLES');
        $liveTables = [];
        foreach ($rawTables as $row) {
            $values = array_values((array) $row);
            $liveTables[] = (string) $values[0];
        }
        sort($liveTables);

        $restoreOrder = TenantTableTopology::restoreOrder();
        $controlPlane = TenantTableTopology::controlPlaneTables();
        $globalAndRoot = TenantTableTopology::globalAndRootTables();

        // 1. Disjointness & exact partition of every single live DB table!
        $this->assertSame([], array_values(array_intersect($restoreOrder, $controlPlane)));
        $this->assertSame([], array_values(array_intersect($restoreOrder, $globalAndRoot)));
        $this->assertSame([], array_values(array_intersect($controlPlane, $globalAndRoot)));

        $allRegistered = array_merge($restoreOrder, $controlPlane, $globalAndRoot);
        sort($allRegistered);
        $this->assertSame($liveTables, $allRegistered, 'Every live DB table must be explicitly classified in TenantTableTopology.');

        // 2. Verify every shop_id-bearing table is in restoreOrder ∪ controlPlane, and every STORED generated column is registered!
        $liveShopTables = [];
        $liveGeneratedCols = [];
        $orderIndex = array_flip($restoreOrder);

        foreach ($liveTables as $table) {
            $ddl = (string) DB::selectOne("SHOW CREATE TABLE `{$table}`")->{'Create Table'};
            $hasShopId = preg_match('/^\s*`shop_id`\s/m', $ddl) === 1;
            if ($hasShopId) {
                $liveShopTables[] = $table;
            }

            if (preg_match_all('/^\s*`([^`]+)`[^,\n]+GENERATED ALWAYS AS.+STORED/im', $ddl, $genMatches)) {
                $cols = $genMatches[1];
                sort($cols);
                $liveGeneratedCols[$table] = $cols;
            }

            // 3. Mathematical FK-DAG proof for restoreOrder(): every parent referenced by a table in restoreOrder
            //    must appear strictly BEFORE the child (except documented cycles & global/root tables).
            if (isset($orderIndex[$table])) {
                if (preg_match_all('/FOREIGN KEY\s+\(([^)]+)\)\s+REFERENCES\s+`([^`]+)`/i', $ddl, $fkMatches, PREG_SET_ORDER)) {
                    foreach ($fkMatches as $fk) {
                        $fkCols = str_replace('`', '', $fk[1]);
                        $parent = $fk[2];

                        if (in_array($parent, $globalAndRoot, true)) {
                            continue;
                        }
                        if ($table === 'gold_items' && $parent === 'branch_transfers' && str_contains($fkCols, 'in_transit_transfer_id')) {
                            continue; // Documented Cycle 2
                        }
                        if ($table === 'journal_entries' && $parent === 'journal_entries' && str_contains($fkCols, 'reversed_entry_id')) {
                            continue; // Documented Self-FK 3
                        }

                        $this->assertArrayHasKey($parent, $orderIndex, "Parent '{$parent}' of '{$table}' must be in restoreOrder().");
                        $this->assertLessThan(
                            $orderIndex[$table],
                            $orderIndex[$parent],
                            "FK order violation: parent '{$parent}' (idx {$orderIndex[$parent]}) must precede child '{$table}' (idx {$orderIndex[$table]})."
                        );
                    }
                }
            }
        }

        $expectedShopTables = array_merge($restoreOrder, $controlPlane);
        sort($expectedShopTables);
        sort($liveShopTables);
        $this->assertSame($liveShopTables, $expectedShopTables);

        $registeredGenerated = TenantTableTopology::generatedColumns();
        foreach ($registeredGenerated as $t => $cols) {
            sort($cols);
            $registeredGenerated[$t] = $cols;
        }
        ksort($registeredGenerated);
        ksort($liveGeneratedCols);
        $this->assertSame($liveGeneratedCols, $registeredGenerated, 'All STORED generated columns in live schema must match TenantTableTopology::generatedColumns().');
    }
}
