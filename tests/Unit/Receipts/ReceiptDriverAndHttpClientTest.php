<?php

namespace Tests\Unit\Receipts;

use App\Contracts\Receipts\ExternalReceiptClient;
use App\Exceptions\ReceiptDeliveryException;
use App\Services\Receipts\FakeExternalReceiptClient;
use App\Services\Receipts\HttpExternalReceiptClient;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class ReceiptDriverAndHttpClientTest extends TestCase
{
    private string $originalEnv;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalEnv = (string) $this->app['env'];
    }

    protected function tearDown(): void
    {
        $this->app['env'] = $this->originalEnv;
        parent::tearDown();
    }

    /**
     * F-P4-01: Missing, empty, or non-string receipt driver must fail closed across all environments.
     */
    public function test_f_p4_01_missing_or_empty_receipt_driver_fails_closed(): void
    {
        foreach ([null, ''] as $unsetValue) {
            config()->set('receipts.driver', $unsetValue);
            $this->app['env'] = 'production';

            try {
                $this->app->make(ExternalReceiptClient::class);
                $this->fail('Expected RuntimeException for unset/empty receipt driver in production.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('not configured', $e->getMessage());
            }

            $this->app['env'] = 'testing';

            try {
                $this->app->make(ExternalReceiptClient::class);
                $this->fail('Expected RuntimeException for unset/empty receipt driver in testing.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('not configured', $e->getMessage());
            }
        }
    }

    /**
     * F-P4-01: Receipt driver validation is strictly case-sensitive and rejects typos or whitespace.
     */
    public function test_f_p4_01_receipt_driver_validation_is_strict_and_case_sensitive(): void
    {
        $this->app['env'] = 'testing';

        foreach (['HTTP', 'Http', 'Fake', 'FAKE', 'https', ' http', 'fake ', 'webhook'] as $invalidDriver) {
            config()->set('receipts.driver', $invalidDriver);

            try {
                $this->app->make(ExternalReceiptClient::class);
                $this->fail("Expected InvalidArgumentException for driver '{$invalidDriver}'.");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('case-sensitive', $e->getMessage());
            }
        }
    }

    /**
     * F-P4-01: Fake driver is strictly prohibited outside local/testing environments and never used in production/staging.
     */
    public function test_f_p4_01_fake_driver_is_rejected_in_production_and_staging_and_allowed_in_local_and_testing(): void
    {
        config()->set('receipts.driver', 'fake');

        foreach (['production', 'staging'] as $blockedEnv) {
            $this->app['env'] = $blockedEnv;

            try {
                $this->app->make(ExternalReceiptClient::class);
                $this->fail("Expected RuntimeException when resolving 'fake' receipt driver in '{$blockedEnv}'.");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('prohibited', $e->getMessage());
            }
        }

        foreach (['local', 'testing'] as $allowedEnv) {
            $this->app['env'] = $allowedEnv;
            $client = $this->app->make(ExternalReceiptClient::class);
            $this->assertInstanceOf(FakeExternalReceiptClient::class, $client);
        }
    }

    /**
     * F-P4-01: Production HTTP driver requires a valid http(s) base_url and fails closed if missing/invalid.
     */
    public function test_f_p4_01_production_http_driver_validates_base_url_and_resolves_http_client(): void
    {
        $this->app['env'] = 'production';
        config()->set('receipts.driver', 'http');

        foreach (['', 'not-a-url', 'ftp://receipts.example.com'] as $badUrl) {
            config()->set('receipts.http.base_url', $badUrl);

            try {
                $this->app->make(ExternalReceiptClient::class);
                $this->fail("Expected RuntimeException for invalid production RECEIPT_HTTP_BASE_URL '{$badUrl}'.");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('RECEIPT_HTTP_BASE_URL', $e->getMessage());
            }
        }

        config()->set('receipts.http.base_url', 'https://receipts.goldshop.example');
        $client = $this->app->make(ExternalReceiptClient::class);
        $this->assertInstanceOf(HttpExternalReceiptClient::class, $client);
    }

    /**
     * F-P4-09: HttpExternalReceiptClient classifies HTTP 408, 425, 429, and 5xx as transient retries,
     * while 400/401/422 remain permanent failures.
     */
    public function test_f_p4_09_http_client_classifies_408_425_429_5xx_as_transient_and_4xx_as_permanent(): void
    {
        config()->set('receipts.http.base_url', 'https://receipts.goldshop.example');
        config()->set('receipts.http.api_token', 'test-token');
        config()->set('receipts.http.timeout_seconds', 5);

        $client = new HttpExternalReceiptClient;
        $payload = ['shop_id' => 1, 'invoice_number' => 'INV-000001'];

        $sequence = Http::sequence()
            ->push(['error' => 'Timeout'], 408)
            ->push(['error' => 'Too Early'], 425)
            ->push(['error' => 'Rate Limited'], 429)
            ->push(['error' => 'Server Error'], 500)
            ->push(['error' => 'Unavailable'], 503)
            ->push(['error' => 'Bad Request'], 400)
            ->push(['error' => 'Unauthorized'], 401)
            ->push(['error' => 'Unprocessable'], 422)
            ->push([
                'external_receipt_ref' => 'EXT-LIVE-001',
                'deduplicated' => false,
            ], 201);

        Http::fake([
            'https://receipts.goldshop.example/receipts' => $sequence,
        ]);

        foreach ([408, 425, 429, 500, 503] as $transientStatus) {
            try {
                $client->deliver($payload, 'rcpt:v1:1:INV-000001');
                $this->fail("Expected transient ReceiptDeliveryException for HTTP {$transientStatus}.");
            } catch (ReceiptDeliveryException $e) {
                $this->assertSame('EXTERNAL_RECEIPT_TRANSIENT_FAILURE', $e->errorCode);
                $this->assertSame($transientStatus, $e->statusCode);
            }
        }

        foreach ([400, 401, 422] as $permanentStatus) {
            try {
                $client->deliver($payload, 'rcpt:v1:1:INV-000001');
                $this->fail("Expected permanent ReceiptDeliveryException for HTTP {$permanentStatus}.");
            } catch (ReceiptDeliveryException $e) {
                $this->assertSame('EXTERNAL_RECEIPT_PERMANENT_FAILURE', $e->errorCode);
                $this->assertSame($permanentStatus, $e->statusCode);
            }
        }

        $response = $client->deliver($payload, 'rcpt:v1:1:INV-000001');
        $this->assertTrue($response->accepted);
        $this->assertSame(201, $response->httpStatus);
        $this->assertSame('EXT-LIVE-001', $response->externalReceiptRef);
    }
}
