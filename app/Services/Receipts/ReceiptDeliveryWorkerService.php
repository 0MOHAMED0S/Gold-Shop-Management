<?php

namespace App\Services\Receipts;

use App\Contracts\Receipts\ExternalReceiptClient;
use App\Enums\ReceiptDeliveryStatus;
use App\Exceptions\ReceiptDeliveryException;
use App\Models\ReceiptDelivery;
use App\Models\Shop;
use App\Services\Audit\AuditLogger;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

class ReceiptDeliveryWorkerService
{
    public function __construct(
        private readonly ExternalReceiptClient $externalClient,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Process up to $maxJobs eligible receipt deliveries using portable InnoDB leases (no SKIP LOCKED).
     *
     * @return array{claimed: int, delivered: int, retried: int, failed_permanent: int, fenced_out: int}
     */
    public function processBatch(
        ?int $shopId = null,
        int $maxJobs = 50,
        ?int $leaseSeconds = null,
    ): array {
        $stats = [
            'claimed' => 0,
            'delivered' => 0,
            'retried' => 0,
            'failed_permanent' => 0,
            'fenced_out' => 0,
        ];

        for ($i = 0; $i < $maxJobs; $i++) {
            $result = $this->processOne(shopId: $shopId, leaseSeconds: $leaseSeconds);
            if ($result === null) {
                break;
            }

            $stats['claimed']++;
            $outcome = $result['outcome'];
            if (isset($stats[$outcome])) {
                $stats[$outcome]++;
            }
        }

        return $stats;
    }

    /**
     * Claim one eligible receipt delivery, call the external service STRICTLY OUTSIDE any DB transaction,
     * and finalize in a separate fenced short transaction.
     *
     * @param  (Closure(ReceiptDelivery, string): void)|null  $afterClaimHook  Optional test hook invoked AFTER Claim TX commits and BEFORE external call.
     * @return array{delivery_id: int, shop_id: int, idempotency_key: string, outcome: string, external_receipt_ref: ?string}|null
     */
    public function processOne(
        ?int $shopId = null,
        ?int $leaseSeconds = null,
        ?Closure $afterClaimHook = null,
    ): ?array {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('ReceiptDeliveryWorkerService::processOne() must never run inside an active database transaction.');
        }

        $effectiveLeaseSeconds = max(1, $leaseSeconds ?? (int) config('receipts.lease_seconds', 30));

        $claimed = $this->claimNextDelivery($shopId, $effectiveLeaseSeconds);
        if ($claimed === null) {
            return null;
        }

        /** @var ReceiptDelivery $delivery */
        $delivery = $claimed['delivery'];
        /** @var string $leaseToken */
        $leaseToken = $claimed['lease_token'];

        if ($afterClaimHook !== null) {
            $afterClaimHook($delivery, $leaseToken);
        }

        // Strict guarantee: external network/IO call happens OUTSIDE any DB transaction!
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('External receipt delivery call must execute outside any database transaction.');
        }

        try {
            $response = $this->externalClient->deliver(
                receiptPayload: $delivery->decodedPayload(),
                idempotencyKey: (string) $delivery->idempotency_key,
            );

            $outcome = $this->finalizeDelivered(
                deliveryId: (int) $delivery->id,
                shopId: (int) $delivery->shop_id,
                leaseToken: $leaseToken,
                externalReceiptRef: (string) ($response->externalReceiptRef ?? ''),
                httpStatus: $response->httpStatus,
            );

            return [
                'delivery_id' => (int) $delivery->id,
                'shop_id' => (int) $delivery->shop_id,
                'idempotency_key' => (string) $delivery->idempotency_key,
                'outcome' => $outcome,
                'external_receipt_ref' => $response->externalReceiptRef,
            ];
        } catch (ReceiptDeliveryException $e) {
            $isPermanent = $e->errorCode === 'EXTERNAL_RECEIPT_PERMANENT_FAILURE';
            $outcome = $this->finalizeFailure(
                deliveryId: (int) $delivery->id,
                shopId: (int) $delivery->shop_id,
                leaseToken: $leaseToken,
                httpStatus: $e->statusCode,
                errorMessage: $e->getMessage(),
                permanent: $isPermanent,
            );

            return [
                'delivery_id' => (int) $delivery->id,
                'shop_id' => (int) $delivery->shop_id,
                'idempotency_key' => (string) $delivery->idempotency_key,
                'outcome' => $outcome,
                'external_receipt_ref' => null,
            ];
        } catch (Throwable $e) {
            $outcome = $this->finalizeFailure(
                deliveryId: (int) $delivery->id,
                shopId: (int) $delivery->shop_id,
                leaseToken: $leaseToken,
                httpStatus: null,
                errorMessage: $e->getMessage(),
                permanent: false,
            );

            return [
                'delivery_id' => (int) $delivery->id,
                'shop_id' => (int) $delivery->shop_id,
                'idempotency_key' => (string) $delivery->idempotency_key,
                'outcome' => $outcome,
                'external_receipt_ref' => null,
            ];
        }
    }

    /**
     * Claim a single eligible receipt delivery in a short single-table transaction (no SKIP LOCKED, no FK updates).
     *
     * @return array{delivery: ReceiptDelivery, lease_token: string}|null
     */
    private function claimNextDelivery(?int $shopId, int $leaseSeconds): ?array
    {
        $now = now();

        $candidateQuery = ReceiptDelivery::query()
            ->where(function ($query) use ($now): void {
                $query->where(function ($pending) use ($now): void {
                    $pending->where('status', ReceiptDeliveryStatus::PENDING->value)
                        ->where(function ($due) use ($now): void {
                            $due->whereNull('next_retry_at')
                                ->orWhere('next_retry_at', '<=', $now);
                        });
                })->orWhere(function ($stale) use ($now): void {
                    $stale->where('status', ReceiptDeliveryStatus::SENDING->value)
                        ->whereNotNull('leased_until')
                        ->where('leased_until', '<=', $now);
                });
            })
            ->orderBy('id')
            ->limit(20);

        if ($shopId !== null) {
            $candidateQuery->where('shop_id', $shopId);
        }

        $candidateIds = $candidateQuery->pluck('id')->all();

        foreach ($candidateIds as $candidateId) {
            $claimed = DB::transaction(function () use ($candidateId, $leaseSeconds): ?array {
                /** @var ReceiptDelivery|null $locked */
                $locked = ReceiptDelivery::query()
                    ->where('id', (int) $candidateId)
                    ->lockForUpdate()
                    ->first();

                if ($locked === null) {
                    return null;
                }

                $nowTx = now();
                $eligiblePending = $locked->status === ReceiptDeliveryStatus::PENDING
                    && ($locked->next_retry_at === null || $locked->next_retry_at->lte($nowTx));
                $eligibleExpiredLease = $locked->status === ReceiptDeliveryStatus::SENDING
                    && $locked->leased_until !== null
                    && $locked->leased_until->lte($nowTx);

                if (! $eligiblePending && ! $eligibleExpiredLease) {
                    return null;
                }

                $leaseToken = (string) Str::uuid();

                $locked->update([
                    'status' => ReceiptDeliveryStatus::SENDING,
                    'attempt_count' => (int) $locked->attempt_count + 1,
                    'lease_token' => $leaseToken,
                    'leased_until' => $nowTx->copy()->addSeconds($leaseSeconds),
                ]);

                return [
                    'delivery' => $locked->fresh(),
                    'lease_token' => $leaseToken,
                ];
            }, 5);

            if ($claimed !== null) {
                return $claimed;
            }
        }

        return null;
    }

    private function finalizeDelivered(
        int $deliveryId,
        int $shopId,
        string $leaseToken,
        string $externalReceiptRef,
        int $httpStatus,
    ): string {
        return DB::transaction(function () use ($deliveryId, $shopId, $leaseToken, $externalReceiptRef, $httpStatus): string {
            // Canonical lock order: shops -> receipt_deliveries.
            Shop::query()->lockForUpdate()->findOrFail($shopId);

            /** @var ReceiptDelivery|null $locked */
            $locked = ReceiptDelivery::query()
                ->where('shop_id', $shopId)
                ->where('id', $deliveryId)
                ->lockForUpdate()
                ->first();

            if (
                $locked === null
                || $locked->status !== ReceiptDeliveryStatus::SENDING
                || $locked->lease_token !== $leaseToken
            ) {
                return 'fenced_out';
            }

            $deliveredAt = now();

            $locked->update([
                'status' => ReceiptDeliveryStatus::DELIVERED,
                'external_receipt_ref' => mb_substr($externalReceiptRef, 0, 128),
                'last_http_status' => $httpStatus,
                'last_error' => null,
                'lease_token' => null,
                'leased_until' => null,
                'next_retry_at' => null,
                'delivered_at' => $deliveredAt,
            ]);

            $this->auditLogger->log(
                action: 'receipt.delivery.delivered',
                auditable: $locked,
                shopId: $shopId,
                branchId: $locked->branch_id,
                newValues: [
                    'invoice_id' => (int) $locked->invoice_id,
                    'idempotency_key' => $locked->idempotency_key,
                    'external_receipt_ref' => $locked->external_receipt_ref,
                    'attempt_count' => (int) $locked->attempt_count,
                    'http_status' => $httpStatus,
                ],
            );

            return 'delivered';
        }, 5);
    }

    private function finalizeFailure(
        int $deliveryId,
        int $shopId,
        string $leaseToken,
        ?int $httpStatus,
        string $errorMessage,
        bool $permanent,
    ): string {
        return DB::transaction(function () use ($deliveryId, $shopId, $leaseToken, $httpStatus, $errorMessage, $permanent): string {
            // Canonical lock order: shops -> receipt_deliveries.
            Shop::query()->lockForUpdate()->findOrFail($shopId);

            /** @var ReceiptDelivery|null $locked */
            $locked = ReceiptDelivery::query()
                ->where('shop_id', $shopId)
                ->where('id', $deliveryId)
                ->lockForUpdate()
                ->first();

            if (
                $locked === null
                || $locked->status !== ReceiptDeliveryStatus::SENDING
                || $locked->lease_token !== $leaseToken
            ) {
                return 'fenced_out';
            }

            $safeError = mb_substr($errorMessage, 0, 1000);
            $exhausted = (int) $locked->attempt_count >= (int) $locked->max_attempts;

            if ($permanent || $exhausted) {
                $locked->update([
                    'status' => ReceiptDeliveryStatus::FAILED_PERMANENT,
                    'last_http_status' => $httpStatus,
                    'last_error' => $safeError,
                    'lease_token' => null,
                    'leased_until' => null,
                    'next_retry_at' => null,
                ]);

                $this->auditLogger->log(
                    action: 'receipt.delivery.failed_permanent',
                    auditable: $locked,
                    shopId: $shopId,
                    branchId: $locked->branch_id,
                    newValues: [
                        'invoice_id' => (int) $locked->invoice_id,
                        'idempotency_key' => $locked->idempotency_key,
                        'attempt_count' => (int) $locked->attempt_count,
                        'max_attempts' => (int) $locked->max_attempts,
                        'http_status' => $httpStatus,
                        'error' => $safeError,
                    ],
                );

                return 'failed_permanent';
            }

            $baseBackoff = max(0, (int) config('receipts.retry_base_backoff_seconds', 5));
            $maxBackoff = max($baseBackoff, (int) config('receipts.retry_max_backoff_seconds', 300));
            $delaySeconds = $baseBackoff === 0
                ? 0
                : min($maxBackoff, $baseBackoff * (2 ** min(max(0, (int) $locked->attempt_count - 1), 8)));

            $locked->update([
                'status' => ReceiptDeliveryStatus::PENDING,
                'last_http_status' => $httpStatus,
                'last_error' => $safeError,
                'lease_token' => null,
                'leased_until' => null,
                'next_retry_at' => now()->addSeconds($delaySeconds),
            ]);

            return 'retried';
        }, 5);
    }
}
