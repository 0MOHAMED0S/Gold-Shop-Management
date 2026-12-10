<?php

namespace App\Services\Idempotency;

use App\Exceptions\IdempotencyConflictException;
use App\Models\IdempotencyKey;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class IdempotencyService
{
    /**
     * Execute an operation idempotently within a database transaction.
     *
     * Lock order inside transaction:
     * 1. shops (FOR UPDATE on $shopId) — acquired BEFORE inserting into idempotency_keys so the
     *    foreign key `idempotency_keys.shop_id -> shops.id` never acquires an implicit S-lock that
     *    later collides with domain services upgrading to an X-lock on `shops`.
     * 2. idempotency_keys (FOR UPDATE check + insert on unique (shop_id, operation_type, key)).
     * 3. Domain operation locks (branches -> users -> treasuries -> inventory -> gold_items).
     *
     * @param  array<string, mixed>  $canonicalPayload
     * @param  callable(): array{status: int, resource?: Model|null, body: array<string, mixed>}  $operation
     * @return array{status: int, body: array<string, mixed>, replayed: bool}
     */
    public function execute(
        int $shopId,
        string $operationType,
        string $idempotencyKey,
        array $canonicalPayload,
        callable $operation,
    ): array {
        $normalized = $this->canonicalize($canonicalPayload);
        $requestHash = hash('sha256', json_encode($normalized, JSON_THROW_ON_ERROR));

        // Lock-free fast path for already-committed replays (including after app restart).
        $existing = $this->findCompleted($shopId, $operationType, $idempotencyKey);
        if ($existing !== null) {
            return $this->replayOrConflict($existing, $requestHash);
        }

        try {
            return DB::transaction(function () use ($shopId, $operationType, $idempotencyKey, $requestHash, $operation): array {
                // Acquire parent Shop X-lock first to eliminate FK S->X lock-upgrade deadlocks (AUD-P2-01).
                Shop::query()->lockForUpdate()->findOrFail($shopId);

                // Locking read inside the transaction guarantees REPEATABLE READ sees any commit
                // that completed while this request was waiting on the Shop X-lock.
                $existingAfterLock = IdempotencyKey::query()
                    ->where('shop_id', $shopId)
                    ->where('operation_type', $operationType)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existingAfterLock !== null && $existingAfterLock->status === 'completed') {
                    return $this->replayOrConflict($existingAfterLock, $requestHash);
                }

                $record = IdempotencyKey::query()->create([
                    'shop_id' => $shopId,
                    'operation_type' => $operationType,
                    'idempotency_key' => $idempotencyKey,
                    'request_hash' => $requestHash,
                    'status' => 'processing',
                    'response_status' => 0,
                    'response_body' => '{}',
                ]);

                $result = $operation();

                $status = (int) $result['status'];
                $body = $result['body'];
                /** @var Model|null $resource */
                $resource = $result['resource'] ?? null;

                $record->update([
                    'status' => 'completed',
                    'resource_type' => $resource?->getMorphClass(),
                    'resource_id' => $resource?->getKey(),
                    'response_status' => $status,
                    'response_body' => json_encode($body, JSON_THROW_ON_ERROR),
                ]);

                return [
                    'status' => $status,
                    'body' => $body,
                    'replayed' => false,
                ];
            }, 5);
        } catch (UniqueConstraintViolationException $e) {
            // Defense-in-depth fallback: re-read outside the rolled-back transaction so REPEATABLE READ sees any winner.
            $committed = $this->findCompleted($shopId, $operationType, $idempotencyKey);
            if ($committed !== null) {
                return $this->replayOrConflict($committed, $requestHash);
            }

            throw $e;
        }
    }

    private function findCompleted(int $shopId, string $operationType, string $idempotencyKey): ?IdempotencyKey
    {
        return IdempotencyKey::query()
            ->where('shop_id', $shopId)
            ->where('operation_type', $operationType)
            ->where('idempotency_key', $idempotencyKey)
            ->where('status', 'completed')
            ->first();
    }

    /**
     * @return array{status: int, body: array<string, mixed>, replayed: bool}
     */
    private function replayOrConflict(IdempotencyKey $record, string $requestHash): array
    {
        if ($record->request_hash !== $requestHash) {
            throw new IdempotencyConflictException;
        }

        return [
            'status' => (int) $record->response_status,
            'body' => $record->decodedResponseBody(),
            'replayed' => true,
        ];
    }

    private function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map($this->canonicalize(...), $value);
        }

        ksort($value);
        foreach ($value as $key => $item) {
            $value[$key] = $this->canonicalize($item);
        }

        return $value;
    }
}
