<?php

namespace App\Services\Receipts;

use App\Contracts\Receipts\ExternalReceiptClient;
use App\Exceptions\ReceiptDeliveryException;
use App\Support\Receipts\ExternalReceiptRecord;
use App\Support\Receipts\ExternalReceiptResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class HttpExternalReceiptClient implements ExternalReceiptClient
{
    public function deliver(array $receiptPayload, string $idempotencyKey): ExternalReceiptResponse
    {
        $baseUrl = rtrim((string) config('receipts.http.base_url', ''), '/');
        if ($baseUrl === '') {
            throw ReceiptDeliveryException::externalTransientFailure(
                'External receipt HTTP base URL is not configured.',
                503
            );
        }

        $timeout = max(1, (int) config('receipts.http.timeout_seconds', 10));
        $request = Http::timeout($timeout)
            ->acceptJson()
            ->withHeaders([
                'X-Idempotency-Key' => $idempotencyKey,
            ]);

        $token = config('receipts.http.api_token');
        if (is_string($token) && $token !== '') {
            $request = $request->withToken($token);
        }

        try {
            $response = $request->post($baseUrl.'/receipts', $receiptPayload);
        } catch (ConnectionException $e) {
            throw ReceiptDeliveryException::externalTransientFailure(
                'External receipt service connection error: '.$e->getMessage(),
                504
            );
        }

        $status = $response->status();

        if ($response->successful()) {
            $body = $response->json();
            $ref = is_array($body)
                ? (string) ($body['external_receipt_ref'] ?? $body['receipt_ref'] ?? $body['id'] ?? $idempotencyKey)
                : $idempotencyKey;

            return new ExternalReceiptResponse(
                accepted: true,
                httpStatus: $status,
                externalReceiptRef: $ref,
                deduplicated: (bool) (is_array($body) ? ($body['deduplicated'] ?? ($status === 200)) : false),
            );
        }

        $message = mb_substr($response->body() ?: "External receipt service returned HTTP {$status}.", 0, 500);

        // F-P4-09: HTTP 408 Request Timeout, 425 Too Early, 429 Too Many Requests, and 5xx are transient retryable errors.
        if (in_array($status, [408, 425, 429], true) || $status >= 500) {
            throw ReceiptDeliveryException::externalTransientFailure($message, $status);
        }

        throw ReceiptDeliveryException::externalPermanentFailure($message, $status);
    }

    public function findByIdempotencyKey(int $shopId, string $idempotencyKey): ?ExternalReceiptRecord
    {
        $baseUrl = rtrim((string) config('receipts.http.base_url', ''), '/');
        if ($baseUrl === '') {
            throw ReceiptDeliveryException::externalTransientFailure(
                'External receipt HTTP base URL is not configured for lookup.',
                503
            );
        }

        $timeout = max(1, (int) config('receipts.http.timeout_seconds', 10));
        $request = Http::timeout($timeout)->acceptJson();

        $token = config('receipts.http.api_token');
        if (is_string($token) && $token !== '') {
            $request = $request->withToken($token);
        }

        try {
            $response = $request->get($baseUrl.'/receipts/lookup', [
                'shop_id' => $shopId,
                'idempotency_key' => $idempotencyKey,
            ]);
        } catch (ConnectionException $e) {
            throw ReceiptDeliveryException::externalTransientFailure(
                'External receipt service lookup connection error: '.$e->getMessage(),
                504
            );
        }

        $status = $response->status();

        if ($status === 404) {
            return null;
        }

        if (! $response->successful()) {
            $message = mb_substr($response->body() ?: "External receipt lookup returned HTTP {$status}.", 0, 500);
            if (in_array($status, [408, 425, 429], true) || $status >= 500) {
                throw ReceiptDeliveryException::externalTransientFailure($message, $status);
            }

            throw ReceiptDeliveryException::externalPermanentFailure($message, $status);
        }

        $body = $response->json();
        if (! is_array($body)) {
            throw ReceiptDeliveryException::externalTransientFailure(
                'External receipt lookup returned a malformed non-JSON response.',
                502
            );
        }

        return $this->hydrateExternalRecord($body, $shopId, $idempotencyKey);
    }

    public function listForShop(int $shopId): array
    {
        $baseUrl = rtrim((string) config('receipts.http.base_url', ''), '/');
        if ($baseUrl === '') {
            throw ReceiptDeliveryException::externalTransientFailure(
                'External receipt HTTP base URL is not configured for listing.',
                503
            );
        }

        $timeout = max(1, (int) config('receipts.http.timeout_seconds', 10));
        $request = Http::timeout($timeout)->acceptJson();

        $token = config('receipts.http.api_token');
        if (is_string($token) && $token !== '') {
            $request = $request->withToken($token);
        }

        try {
            $response = $request->get($baseUrl.'/receipts', ['shop_id' => $shopId]);
        } catch (ConnectionException $e) {
            throw ReceiptDeliveryException::externalTransientFailure(
                'External receipt service list connection error: '.$e->getMessage(),
                504
            );
        }

        $status = $response->status();
        if (! $response->successful()) {
            $message = mb_substr($response->body() ?: "External receipt list returned HTTP {$status}.", 0, 500);
            if (in_array($status, [408, 425, 429], true) || $status >= 500) {
                throw ReceiptDeliveryException::externalTransientFailure($message, $status);
            }

            throw ReceiptDeliveryException::externalPermanentFailure($message, $status);
        }

        $decoded = $response->json();
        if (! is_array($decoded)) {
            throw ReceiptDeliveryException::externalTransientFailure(
                'External receipt list returned a malformed non-JSON response.',
                502
            );
        }

        $rows = array_is_list($decoded)
            ? $decoded
            : (isset($decoded['data']) && is_array($decoded['data']) && array_is_list($decoded['data']) ? $decoded['data'] : null);

        if ($rows === null) {
            throw ReceiptDeliveryException::externalTransientFailure(
                'External receipt list response must be a JSON array or {data: [...]} envelope.',
                502
            );
        }

        $records = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                throw ReceiptDeliveryException::externalTransientFailure(
                    'External receipt list response contains a malformed non-object entry.',
                    502
                );
            }
            $records[] = $this->hydrateExternalRecord($row, $shopId);
        }

        return $records;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function hydrateExternalRecord(array $row, int $expectedShopId, ?string $expectedKey = null): ExternalReceiptRecord
    {
        $returnedShopId = isset($row['shop_id']) ? (int) $row['shop_id'] : $expectedShopId;
        $key = isset($row['idempotency_key']) && is_string($row['idempotency_key']) ? trim($row['idempotency_key']) : '';
        $ref = isset($row['external_receipt_ref']) && is_string($row['external_receipt_ref']) ? trim($row['external_receipt_ref']) : '';

        if ($returnedShopId !== $expectedShopId) {
            throw ReceiptDeliveryException::externalTransientFailure(
                "External receipt service returned mismatched shop_id #{$returnedShopId} for expected shop #{$expectedShopId}.",
                502
            );
        }

        if ($key === '' || $ref === '') {
            throw ReceiptDeliveryException::externalTransientFailure(
                'External receipt record is missing mandatory idempotency_key or external_receipt_ref.',
                502
            );
        }

        if ($expectedKey !== null && $key !== $expectedKey) {
            throw ReceiptDeliveryException::externalTransientFailure(
                "External receipt lookup returned mismatched idempotency_key '{$key}' for expected '{$expectedKey}'.",
                502
            );
        }

        return new ExternalReceiptRecord(
            shopId: $returnedShopId,
            idempotencyKey: $key,
            externalReceiptRef: $ref,
            invoiceNumber: isset($row['invoice_number']) ? (string) $row['invoice_number'] : '',
            payload: is_array($row['payload'] ?? null) ? $row['payload'] : [],
            receivedCount: max(1, (int) ($row['received_count'] ?? 1)),
            firstReceivedAt: isset($row['first_received_at']) ? (string) $row['first_received_at'] : '',
            lastReceivedAt: isset($row['last_received_at']) ? (string) $row['last_received_at'] : '',
        );
    }
}
