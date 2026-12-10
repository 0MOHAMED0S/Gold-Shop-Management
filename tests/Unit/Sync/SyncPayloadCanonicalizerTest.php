<?php

namespace Tests\Unit\Sync;

use App\Enums\SyncOperationType;
use App\Exceptions\SyncException;
use App\Services\Sync\SyncPayloadCanonicalizer;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class SyncPayloadCanonicalizerTest extends TestCase
{
    private SyncPayloadCanonicalizer $canonicalizer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->canonicalizer = new SyncPayloadCanonicalizer;
    }

    public function test_item_order_and_case_normalization_produce_identical_payload_hash(): void
    {
        $ts = CarbonImmutable::parse('2026-12-07T14:00:00Z');

        $a = $this->canonicalizer->canonicalizeOperation(
            operationType: SyncOperationType::SALE,
            serverBranchId: 5,
            rawPayload: [
                'shop_id' => 999, // Forged tenant ID must be stripped!
                'branch_id' => 888, // Forged branch ID must be stripped!
                'item_codes' => [' p2 ', 'p1'],
                'payment_method' => ' CASH ',
                'customer_name' => '  Ahmed  ',
            ],
            clientCreatedAtUtc: $ts,
            intendedBusinessDate: '2026-12-07',
        );

        $b = $this->canonicalizer->canonicalizeOperation(
            operationType: SyncOperationType::SALE,
            serverBranchId: 5,
            rawPayload: [
                'customer_name' => 'Ahmed',
                'payment_method' => 'cash',
                'item_codes' => ['P1', 'P2'],
            ],
            clientCreatedAtUtc: $ts,
            intendedBusinessDate: '2026-12-07',
        );

        $this->assertSame($a['payload_hash'], $b['payload_hash']);
        $this->assertSame(['P1', 'P2'], $a['canonical_payload']['item_codes']);
        $this->assertSame(5, $a['canonical_payload']['branch_id']);
        $this->assertArrayNotHasKey('shop_id', $a['canonical_payload']);
    }

    public function test_semantic_changes_including_client_timestamp_produce_different_hashes(): void
    {
        $ts1 = CarbonImmutable::parse('2026-12-07T14:00:00Z');
        $ts2 = CarbonImmutable::parse('2026-12-07T14:01:00Z');

        $base = $this->canonicalizer->canonicalizeOperation(
            SyncOperationType::SALE,
            1,
            ['item_codes' => ['P1'], 'payment_method' => 'cash'],
            $ts1,
            '2026-12-07',
        );

        $differentItem = $this->canonicalizer->canonicalizeOperation(
            SyncOperationType::SALE,
            1,
            ['item_codes' => ['P2'], 'payment_method' => 'cash'],
            $ts1,
            '2026-12-07',
        );

        $differentTimestamp = $this->canonicalizer->canonicalizeOperation(
            SyncOperationType::SALE,
            1,
            ['item_codes' => ['P1'], 'payment_method' => 'cash'],
            $ts2,
            '2026-12-07',
        );

        $this->assertNotSame($base['payload_hash'], $differentItem['payload_hash']);
        $this->assertNotSame($base['payload_hash'], $differentTimestamp['payload_hash']);
    }

    public function test_parse_client_timestamp_enforces_strict_iso8601_and_future_skew_guard(): void
    {
        $valid = $this->canonicalizer->parseClientTimestamp('2026-12-07T10:30:00+02:00', 300);
        $this->assertSame('2026-12-07T08:30:00Z', $valid->format('Y-m-d\TH:i:s\Z'));

        $this->assertSame(
            '2026-12-08',
            $this->canonicalizer->deriveIntendedBusinessDate(
                CarbonImmutable::parse('2026-12-07T22:30:00Z'),
                'Africa/Cairo'
            )
        );

        try {
            $this->canonicalizer->parseClientTimestamp(
                CarbonImmutable::now('UTC')->addMinutes(10)->format('Y-m-d\TH:i:s\Z'),
                300
            );
            $this->fail('Expected SYNC_CLIENT_TIMESTAMP_IN_FUTURE exception.');
        } catch (SyncException $e) {
            $this->assertSame('SYNC_CLIENT_TIMESTAMP_IN_FUTURE', $e->errorCode);
            $this->assertSame(422, $e->statusCode);
        }

        try {
            $this->canonicalizer->parseClientTimestamp('2026-12-07 10:00:00', 300);
            $this->fail('Expected SYNC_PAYLOAD_INVALID for missing timezone.');
        } catch (SyncException $e) {
            $this->assertSame('SYNC_PAYLOAD_INVALID', $e->errorCode);
        }
    }

    public function test_batch_hash_is_order_independent_across_sequences(): void
    {
        $h1 = $this->canonicalizer->hashBatch(10, [
            ['sequence_number' => 2, 'payload_hash' => str_repeat('b', 64)],
            ['sequence_number' => 1, 'payload_hash' => str_repeat('a', 64)],
        ]);
        $h2 = $this->canonicalizer->hashBatch(10, [
            ['sequence_number' => 1, 'payload_hash' => str_repeat('a', 64)],
            ['sequence_number' => 2, 'payload_hash' => str_repeat('b', 64)],
        ]);

        $this->assertSame($h1, $h2);
    }
}
