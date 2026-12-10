<?php

namespace Tests\Unit\Recovery;

use App\Enums\DurableOperationType;
use App\Enums\RecoveryDiscrepancyCategory;
use App\Enums\RecoveryDiscrepancyStatus;
use App\Enums\RecoveryDiscrepancyType;
use App\Exceptions\RecoveryException;
use App\Services\Audit\AuditLogger;
use App\Services\Recovery\DurableStoreMaintenanceService;
use App\Services\Recovery\SqliteDurableOperationStore;
use App\Support\Recovery\DurableClosingRecord;
use App\Support\Recovery\DurableOperationRecord;
use App\Support\Recovery\IdRemapRegistry;
use Illuminate\Support\Str;
use PDO;
use Tests\TestCase;

class DurableStoreAndTopologyUnitTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = storage_path('framework/testing/phase5_step1_'.Str::uuid());
        mkdir($this->tempDir, 0775, true);
        config()->set('recovery.backups.path', $this->tempDir.DIRECTORY_SEPARATOR.'backups');
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
        parent::tearDown();
    }

    public function test_dr_q1_sqlite_durable_store_enforces_wal_full_sync_cross_shop_isolation_and_hmac(): void
    {
        $dbPath = $this->tempDir.DIRECTORY_SEPARATOR.'durable.sqlite';
        $hmacSecret = 'unit-test-secret-key-2026';
        $store = new SqliteDurableOperationStore($dbPath, 5000, $hmacSecret);
        $store->initialize();

        // 1. Verify WAL + synchronous=FULL (2) + foreign_keys=1 + busy_timeout >= 5000.
        $pragmas = $store->inspectDurabilityPragmas();
        $this->assertSame('wal', $pragmas['journal_mode']);
        $this->assertSame(2, $pragmas['synchronous']);
        $this->assertSame(1, $pragmas['foreign_keys']);
        $this->assertGreaterThanOrEqual(5000, $pragmas['busy_timeout']);

        // 2. Append identical operation_number ('OP-500') & invoice_number ('INV-000001') for Shop 1 & Shop 2.
        $opA = $this->sampleOperation(shopId: 1, branchId: 10, operationNumber: 'OP-500', invoiceNumber: 'INV-000001', totalPiasters: 1_200_000);
        $opB = $this->sampleOperation(shopId: 2, branchId: null, operationNumber: 'OP-500', invoiceNumber: 'INV-000001', totalPiasters: 1_800_000);

        $savedA = $store->appendOperation($opA);
        $savedB = $store->appendOperation($opB);

        $this->assertNotSame('', $savedA->checksumSha256);
        $this->assertNotNull($savedA->hmacSha256);
        $this->assertNotSame($savedA->checksumSha256, $savedB->checksumSha256);

        // 3. Idempotent re-append of identical operation returns existing record without error.
        $reappendedA = $store->appendOperation($opA);
        $this->assertSame($savedA->checksumSha256, $reappendedA->checksumSha256);

        // 4. Conflicting operation with same (shop_id, operation_number) fails closed!
        $conflictingA = $this->sampleOperation(shopId: 1, branchId: 10, operationNumber: 'OP-500', invoiceNumber: 'INV-000001', totalPiasters: 9_999_999);
        try {
            $store->appendOperation($conflictingA);
            $this->fail('Expected RecoveryException on conflicting durable operation.');
        } catch (RecoveryException $e) {
            $this->assertSame('DURABLE_LOG_CORRUPTED', $e->errorCode);
        }

        // 5. Append daily closing for Shop 1 & verify strict shop partitioning.
        $closingA = $this->sampleClosing(shopId: 1, periodId: 11, periodNumber: 1);
        $savedClosing = $store->appendDailyClosing($closingA);
        $this->assertNotSame('', $savedClosing->recordChecksumSha256);
        $this->assertNotNull($savedClosing->hmacSha256);

        $opsShop1 = $store->listOperationsForShop(1);
        $opsShop2 = $store->listOperationsForShop(2);
        $this->assertCount(1, $opsShop1);
        $this->assertCount(1, $opsShop2);
        $this->assertTrue($opsShop1[0]['checksum_valid']);
        $this->assertTrue($opsShop1[0]['hmac_valid']);
        $this->assertSame(1_200_000, $opsShop1[0]['record']->totalPiasters);
        $this->assertSame(1_800_000, $opsShop2[0]['record']->totalPiasters);
        $this->assertCount(1, $store->listDailyClosingsForShop(1));
        $this->assertCount(0, $store->listDailyClosingsForShop(2));

        // 6. Wrong HMAC key flags hmac_valid = false on verifyIntegrity()!
        $wrongKeyStore = new SqliteDurableOperationStore($dbPath, 5000, 'wrong-hmac-secret');
        $wrongKeyReport = $wrongKeyStore->verifyIntegrity();
        $this->assertFalse($wrongKeyReport['healthy']);
        $this->assertCount(2, $wrongKeyReport['corrupted_operations']);
        $this->assertCount(1, $wrongKeyReport['corrupted_closings']);

        // 7. Independent SQLite online backup & backup integrity verification (DR-Q1).
        $maintenance = new DurableStoreMaintenanceService($store, app(AuditLogger::class));
        $healthyReport = $maintenance->verify();
        $this->assertTrue($healthyReport['healthy']);
        $this->assertSame('ok', $healthyReport['integrity_check']);
        $this->assertSame(2, $healthyReport['checked_operations']);
        $this->assertSame(1, $healthyReport['checked_closings']);

        $backup = $maintenance->backup('unit-backup-01');
        $this->assertFileExists($backup['backup_file']);
        $this->assertFileExists($backup['manifest_file']);
        $backupCheck = $maintenance->verifyBackup(dirname($backup['backup_file']));
        $this->assertTrue($backupCheck['valid']);
        $this->assertTrue($backupCheck['sha256_match']);
        $this->assertSame('ok', $backupCheck['integrity_check']);

        // Tampering a single byte in the backed-up SQLite file invalidates verifyBackup()!
        file_put_contents($backup['backup_file'], 'CORRUPTED_BYTES', FILE_APPEND);
        $tamperedBackupCheck = $maintenance->verifyBackup(dirname($backup['backup_file']));
        $this->assertFalse($tamperedBackupCheck['valid']);
        $this->assertFalse($tamperedBackupCheck['sha256_match']);
    }

    public function test_dr_q1_missing_or_corrupted_durable_store_and_tampered_rows_fail_closed(): void
    {
        // 1. Missing file NEVER auto-creates an empty store on read/verify!
        $missingPath = $this->tempDir.DIRECTORY_SEPARATOR.'does_not_exist.sqlite';
        $missingStore = new SqliteDurableOperationStore($missingPath);

        $missingReport = $missingStore->verifyIntegrity();
        $this->assertFalse($missingReport['healthy']);
        $this->assertFalse($missingReport['exists']);
        $this->assertFileDoesNotExist($missingPath);

        try {
            $missingStore->listOperationsForShop(1);
            $this->fail('Expected RecoveryException when durable SQLite file is missing.');
        } catch (RecoveryException $e) {
            $this->assertSame('DURABLE_STORE_UNAVAILABLE_OR_CORRUPTED', $e->errorCode);
        }
        $this->assertFileDoesNotExist($missingPath);

        // 2. Physically corrupted SQLite file fails PRAGMA integrity_check & refuses backup!
        $corruptPath = $this->tempDir.DIRECTORY_SEPARATOR.'corrupt.sqlite';
        file_put_contents($corruptPath, str_repeat('NOT_A_VALID_SQLITE_DATABASE_HEADER_', 30));
        $corruptStore = new SqliteDurableOperationStore($corruptPath);

        $corruptReport = $corruptStore->verifyIntegrity();
        $this->assertFalse($corruptReport['healthy']);

        $maintenance = new DurableStoreMaintenanceService($corruptStore, app(AuditLogger::class));
        try {
            $maintenance->backup('should-fail');
            $this->fail('Expected RecoveryException refusing to back up corrupted SQLite store.');
        } catch (RecoveryException $e) {
            $this->assertSame('DURABLE_STORE_UNAVAILABLE_OR_CORRUPTED', $e->errorCode);
        }

        // 3. Direct row tampering in healthy SQLite file triggers checksum_valid = false!
        $tamperPath = $this->tempDir.DIRECTORY_SEPARATOR.'tamper.sqlite';
        $tamperStore = new SqliteDurableOperationStore($tamperPath);
        $tamperStore->appendOperation($this->sampleOperation(1, 10, 'OP-T1', 'INV-000010', 1_200_000));

        $rawPdo = new PDO('sqlite:'.$tamperPath);
        $rawPdo->exec('UPDATE durable_cashier_operations SET total_piasters = 9999999 WHERE operation_number = "OP-T1"');
        $rawPdo = null;

        $report = $tamperStore->verifyIntegrity(1);
        $this->assertFalse($report['healthy']);
        $this->assertCount(1, $report['corrupted_operations']);
        $this->assertFalse($report['corrupted_operations'][0]['checksum_valid']);

        $rows = $tamperStore->listOperationsForShop(1);
        $this->assertCount(1, $rows);
        $this->assertFalse($rows[0]['checksum_valid']);
    }

    public function test_dr_q3_id_remap_registry_and_dr_q5_status_and_category_invariants(): void
    {
        $registry = new IdRemapRegistry;
        $registry->record('invoices', 101, 101); // preserved unoccupied PK
        $registry->record('invoices', 102, 205); // remapped occupied PK
        $registry->record('journal_entries', 50, 88);

        $this->assertSame(101, $registry->resolve('invoices', 101));
        $this->assertFalse($registry->wasRemapped('invoices', 101));
        $this->assertSame(205, $registry->resolve('invoices', 102));
        $this->assertTrue($registry->wasRemapped('invoices', 102));
        $this->assertSame(999, $registry->resolve('invoices', 999));

        $this->assertSame([
            'invoices' => [102 => 205],
            'journal_entries' => [50 => 88],
        ], $registry->remappedOnly());

        // Round-trip through checkpoint JSON.
        $restored = IdRemapRegistry::fromCheckpoint(['id_map' => $registry->toArray()]);
        $this->assertSame(205, $restored->resolve('invoices', 102));
        $this->assertSame(88, $restored->resolve('journal_entries', 50));

        // Recording identical mapping is idempotent; conflicting mapping throws RECOVERY_ID_REMAP_CONFLICT.
        $restored->record('invoices', 102, 205);
        try {
            $restored->record('invoices', 102, 999);
            $this->fail('Expected RecoveryException on conflicting ID remap.');
        } catch (RecoveryException $e) {
            $this->assertSame('RECOVERY_ID_REMAP_CONFLICT', $e->errorCode);
        }

        // Verify DR-Q5 manual review state transitions.
        $this->assertTrue(RecoveryDiscrepancyStatus::MANUAL_REVIEW_REQUIRED->canTransitionTo(RecoveryDiscrepancyStatus::REVIEWED_ACKNOWLEDGED));
        $this->assertTrue(RecoveryDiscrepancyStatus::MANUAL_REVIEW_REQUIRED->canTransitionTo(RecoveryDiscrepancyStatus::RESOLVED));
        $this->assertTrue(RecoveryDiscrepancyStatus::REVIEWED_ACKNOWLEDGED->canTransitionTo(RecoveryDiscrepancyStatus::RESOLVED));
        $this->assertFalse(RecoveryDiscrepancyStatus::REVIEWED_ACKNOWLEDGED->canTransitionTo(RecoveryDiscrepancyStatus::MANUAL_REVIEW_REQUIRED));
        $this->assertFalse(RecoveryDiscrepancyStatus::RESOLVED->canTransitionTo(RecoveryDiscrepancyStatus::REVIEWED_ACKNOWLEDGED));
        $this->assertFalse(RecoveryDiscrepancyStatus::RESOLVED->canTransitionTo(RecoveryDiscrepancyStatus::MANUAL_REVIEW_REQUIRED));

        // Verify Mandatory Invariant #5: all 4 discrepancy categories covered.
        $this->assertSame(RecoveryDiscrepancyCategory::MISSING, RecoveryDiscrepancyType::ORPHANED_EXTERNAL_RECEIPT->category());
        $this->assertSame(RecoveryDiscrepancyCategory::DUPLICATED, RecoveryDiscrepancyType::DUPLICATE_EXTERNAL_RECEIPT_DELIVERY->category());
        $this->assertSame(RecoveryDiscrepancyCategory::CONFLICTING, RecoveryDiscrepancyType::CLOSING_STATEMENT_MISMATCH->category());
        $this->assertSame(RecoveryDiscrepancyCategory::UNVERIFIABLE, RecoveryDiscrepancyType::EXTERNAL_RECEIPT_SERVICE_UNVERIFIABLE->category());
    }

    private function sampleOperation(
        int $shopId,
        ?int $branchId,
        string $operationNumber,
        string $invoiceNumber,
        int $totalPiasters,
    ): DurableOperationRecord {
        return new DurableOperationRecord(
            shopId: $shopId,
            branchId: $branchId,
            operationNumber: $operationNumber,
            operationUuid: (string) Str::uuid(),
            operationType: DurableOperationType::SALE,
            sourceChannel: 'online_sale',
            idempotencyKey: 'idem-'.strtolower($operationNumber),
            requestHash: hash('sha256', $shopId.'|'.$operationNumber),
            originalInvoiceId: 100 + $shopId,
            invoiceNumber: $invoiceNumber,
            invoiceUuid: (string) Str::uuid(),
            receiptIdempotencyKey: "rcpt:v1:{$shopId}:{$invoiceNumber}",
            businessPeriodId: 1,
            businessDate: '2026-12-07',
            actorUserId: 5,
            treasuryId: 1,
            totalPiasters: $totalPiasters,
            totalWeightMg: 10_000,
            payload: ['item_codes' => ['P1'], 'payment_method' => 'cash'],
            committedAt: '2026-12-07T12:00:00+00:00',
        );
    }

    private function sampleClosing(int $shopId, int $periodId, int $periodNumber): DurableClosingRecord
    {
        return new DurableClosingRecord(
            shopId: $shopId,
            businessPeriodId: $periodId,
            periodNumber: $periodNumber,
            businessDate: '2026-12-07',
            closedBy: 5,
            closedAt: '2026-12-07T20:00:00+00:00',
            journalEntriesCount: 0,
            invoicesCount: 2,
            invoicesTotalPiasters: 3_000_000,
            totalMerchantPayableGoldMg: 0,
            totalMerchantPayableMoneyPiasters: 0,
            summaryPayload: ['period_number' => $periodNumber, 'invoices_count' => 2, 'invoices_total_piasters' => 3_000_000],
            merchantStatements: [],
            snapshotChecksum: hash('sha256', "closing:{$shopId}:{$periodId}"),
            notes: 'End of day close',
            committedAt: '2026-12-07T20:00:01+00:00',
        );
    }

    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir.DIRECTORY_SEPARATOR.$entry;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } elseif (is_file($path)) {
                @unlink($path);
            }
        }

        @rmdir($dir);
    }
}
