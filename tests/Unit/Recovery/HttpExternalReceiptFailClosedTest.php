<?php

namespace Tests\Unit\Recovery;

use App\Exceptions\ReceiptDeliveryException;
use App\Services\Receipts\HttpExternalReceiptClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HttpExternalReceiptFailClosedTest extends TestCase
{
    public function test_lookup_and_list_fail_closed_on_missing_base_url_and_connection_errors(): void
    {
        $client = new HttpExternalReceiptClient;

        // 1. Missing base_url -> 503 transient failure (never returns null or []).
        config()->set('receipts.http.base_url', '');

        try {
            $client->findByIdempotencyKey(1, 'rcpt:v1:1:INV-000001');
            $this->fail('Expected ReceiptDeliveryException when base_url is missing on lookup.');
        } catch (ReceiptDeliveryException $e) {
            $this->assertSame('EXTERNAL_RECEIPT_TRANSIENT_FAILURE', $e->errorCode);
            $this->assertSame(503, $e->statusCode);
        }

        try {
            $client->listForShop(1);
            $this->fail('Expected ReceiptDeliveryException when base_url is missing on list.');
        } catch (ReceiptDeliveryException $e) {
            $this->assertSame('EXTERNAL_RECEIPT_TRANSIENT_FAILURE', $e->errorCode);
            $this->assertSame(503, $e->statusCode);
        }

        // 2. Network ConnectionException -> 504 transient failure.
        config()->set('receipts.http.base_url', 'https://receipts.goldshop.example');
        Http::fake([
            'https://receipts.goldshop.example/*' => static function (): never {
                throw new ConnectionException('Connection timed out');
            },
        ]);

        try {
            $client->findByIdempotencyKey(1, 'rcpt:v1:1:INV-000001');
            $this->fail('Expected ReceiptDeliveryException on lookup ConnectionException.');
        } catch (ReceiptDeliveryException $e) {
            $this->assertSame('EXTERNAL_RECEIPT_TRANSIENT_FAILURE', $e->errorCode);
            $this->assertSame(504, $e->statusCode);
        }

        try {
            $client->listForShop(1);
            $this->fail('Expected ReceiptDeliveryException on list ConnectionException.');
        } catch (ReceiptDeliveryException $e) {
            $this->assertSame('EXTERNAL_RECEIPT_TRANSIENT_FAILURE', $e->errorCode);
            $this->assertSame(504, $e->statusCode);
        }
    }

    public function test_lookup_and_list_fail_closed_on_5xx_4xx_malformed_json_and_shop_mismatch(): void
    {
        config()->set('receipts.http.base_url', 'https://receipts.goldshop.example');
        config()->set('receipts.http.api_token', 'secret');

        $client = new HttpExternalReceiptClient;

        $lookupSequence = Http::sequence()
            ->push(['error' => 'Not Found'], 404)
            ->push(['error' => 'Server Error'], 500)
            ->push(['error' => 'Unavailable'], 503)
            ->push(['error' => 'Unauthorized'], 401)
            ->push('NOT_JSON_BODY', 200, ['Content-Type' => 'text/plain'])
            ->push(['shop_id' => 999, 'idempotency_key' => 'rcpt:v1:1:INV-000001', 'external_receipt_ref' => 'EXT-1'], 200)
            ->push(['shop_id' => 1, 'idempotency_key' => 'rcpt:v1:1:INV-000001'], 200) // missing external_receipt_ref
            ->push([
                'shop_id' => 1,
                'idempotency_key' => 'rcpt:v1:1:INV-000001',
                'external_receipt_ref' => 'EXT-OK-01',
                'invoice_number' => 'INV-000001',
                'payload' => ['operation_number' => 'OP-500'],
                'received_count' => 1,
            ], 200);

        $listSequence = Http::sequence()
            ->push(['error' => 'Service Unavailable'], 503)
            ->push(['error' => 'Not Found'], 404)
            ->push('<html>broken</html>', 200, ['Content-Type' => 'text/html'])
            ->push(['unexpected' => 'object'], 200)
            ->push([['shop_id' => 2, 'idempotency_key' => 'rcpt:v1:2:INV-1', 'external_receipt_ref' => 'EXT-2']], 200)
            ->push([
                'data' => [
                    [
                        'shop_id' => 1,
                        'idempotency_key' => 'rcpt:v1:1:INV-000001',
                        'external_receipt_ref' => 'EXT-OK-01',
                        'invoice_number' => 'INV-000001',
                        'payload' => ['operation_number' => 'OP-500'],
                        'received_count' => 1,
                    ],
                ],
            ], 200);

        Http::fake([
            'https://receipts.goldshop.example/receipts/lookup*' => $lookupSequence,
            'https://receipts.goldshop.example/receipts?*' => $listSequence,
        ]);

        // Lookup 404 is the ONLY legitimate null outcome!
        $this->assertNull($client->findByIdempotencyKey(1, 'rcpt:v1:1:INV-000001'));

        foreach ([500, 503] as $status) {
            try {
                $client->findByIdempotencyKey(1, 'rcpt:v1:1:INV-000001');
                $this->fail("Expected transient failure for lookup HTTP {$status}.");
            } catch (ReceiptDeliveryException $e) {
                $this->assertSame('EXTERNAL_RECEIPT_TRANSIENT_FAILURE', $e->errorCode);
                $this->assertSame($status, $e->statusCode);
            }
        }

        try {
            $client->findByIdempotencyKey(1, 'rcpt:v1:1:INV-000001');
            $this->fail('Expected permanent failure for lookup HTTP 401.');
        } catch (ReceiptDeliveryException $e) {
            $this->assertSame('EXTERNAL_RECEIPT_PERMANENT_FAILURE', $e->errorCode);
            $this->assertSame(401, $e->statusCode);
        }

        // Malformed non-JSON, shop mismatch, missing ref -> all fail closed with 502!
        for ($i = 0; $i < 3; $i++) {
            try {
                $client->findByIdempotencyKey(1, 'rcpt:v1:1:INV-000001');
                $this->fail("Expected fail-closed 502 on malformed lookup response #{$i}.");
            } catch (ReceiptDeliveryException $e) {
                $this->assertSame('EXTERNAL_RECEIPT_TRANSIENT_FAILURE', $e->errorCode);
                $this->assertSame(502, $e->statusCode);
            }
        }

        $found = $client->findByIdempotencyKey(1, 'rcpt:v1:1:INV-000001');
        $this->assertNotNull($found);
        $this->assertSame('EXT-OK-01', $found->externalReceiptRef);
        $this->assertSame('OP-500', $found->payload['operation_number']);

        // List: 503, 404, non-JSON, non-list object, wrong shop_id -> ALL fail closed (never return [])!
        foreach ([503, 404, 502, 502, 502] as $expectedStatus) {
            try {
                $client->listForShop(1);
                $this->fail("Expected fail-closed exception with status {$expectedStatus} on list.");
            } catch (ReceiptDeliveryException $e) {
                $this->assertSame($expectedStatus, $e->statusCode);
            }
        }

        $listed = $client->listForShop(1);
        $this->assertCount(1, $listed);
        $this->assertSame('EXT-OK-01', $listed[0]->externalReceiptRef);
    }
}
