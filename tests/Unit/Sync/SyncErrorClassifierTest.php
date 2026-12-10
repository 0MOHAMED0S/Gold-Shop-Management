<?php

namespace Tests\Unit\Sync;

use App\Enums\SyncOperationStatus;
use App\Enums\SyncResolutionType;
use App\Exceptions\InactiveAccountException;
use App\Exceptions\InventoryException;
use App\Exceptions\SaleException;
use App\Exceptions\SyncClosedPeriodException;
use App\Exceptions\SyncTransientException;
use App\Exceptions\TenantContextException;
use App\Services\Sync\SyncErrorClassifier;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class SyncErrorClassifierTest extends TestCase
{
    private SyncErrorClassifier $classifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classifier = new SyncErrorClassifier;
    }

    public function test_classifies_terminal_business_and_actor_revocation_errors_as_rejected(): void
    {
        $sold = $this->classifier->classify(InventoryException::itemNotAvailable('P1', 'Item already sold.'));
        $this->assertSame(SyncOperationStatus::REJECTED, $sold->targetStatus);
        $this->assertTrue($sold->advancesCursor());

        $inactiveActor = $this->classifier->classify(new InactiveAccountException('User deactivated.'));
        $this->assertSame(SyncOperationStatus::REJECTED, $inactiveActor->targetStatus);
        $this->assertSame('ACTOR_INACTIVE', $inactiveActor->errorCode);
        $this->assertTrue($inactiveActor->advancesCursor());

        $revokedBranch = $this->classifier->classify(TenantContextException::unauthorizedBranch());
        $this->assertSame(SyncOperationStatus::REJECTED, $revokedBranch->targetStatus);
        $this->assertSame('ACTOR_BRANCH_ACCESS_REVOKED', $revokedBranch->errorCode);
        $this->assertTrue($revokedBranch->advancesCursor());
    }

    public function test_classifies_inactive_vs_soft_deleted_treasury_separately(): void
    {
        $inactive = $this->classifier->classify(SaleException::treasuryInactive('TRS-B1', isRetired: false, treasuryId: 10));
        $this->assertSame(SyncOperationStatus::RETRY_WAIT, $inactive->targetStatus);
        $this->assertSame('TREASURY_INACTIVE', $inactive->errorCode);
        $this->assertNull($inactive->resolutionType);
        $this->assertFalse($inactive->advancesCursor());

        $retired = $this->classifier->classify(SaleException::treasuryInactive('TRS-B1', isRetired: true, treasuryId: 10));
        $this->assertSame(SyncOperationStatus::AWAITING_RESOLUTION, $retired->targetStatus);
        $this->assertSame(SyncResolutionType::TREASURY_RETIRED, $retired->resolutionType);
        $this->assertSame('TREASURY_RETIRED', $retired->errorCode);
        $this->assertSame(10, $retired->blockedTreasuryId);
        $this->assertFalse($retired->advancesCursor());
    }

    public function test_classifies_closed_period_and_transient_errors_accurately(): void
    {
        $closed = $this->classifier->classify(SyncClosedPeriodException::forDate('2026-12-07', 4));
        $this->assertSame(SyncOperationStatus::AWAITING_RESOLUTION, $closed->targetStatus);
        $this->assertSame(SyncResolutionType::CLOSED_PERIOD, $closed->resolutionType);
        $this->assertSame('ORIGINAL_BUSINESS_PERIOD_CLOSED', $closed->errorCode);
        $this->assertSame(4, $closed->blockedBusinessPeriodId);
        $this->assertFalse($closed->advancesCursor());

        $transient = $this->classifier->classify(new SyncTransientException('Temporary DB hiccup.'));
        $this->assertSame(SyncOperationStatus::RETRY_WAIT, $transient->targetStatus);
        $this->assertFalse($transient->advancesCursor());

        $generic = $this->classifier->classify(new RuntimeException('Unexpected I/O error'));
        $this->assertSame(SyncOperationStatus::RETRY_WAIT, $generic->targetStatus);
        $this->assertSame('SYNC_TRANSIENT_FAILURE', $generic->errorCode);
    }
}
