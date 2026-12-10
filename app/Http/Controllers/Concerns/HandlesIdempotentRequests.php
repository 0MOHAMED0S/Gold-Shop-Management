<?php

namespace App\Http\Controllers\Concerns;

use App\Exceptions\DomainException;
use App\Exceptions\IdempotencyKeyMissingException;
use App\Services\Idempotency\IdempotencyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

trait HandlesIdempotentRequests
{
    protected function extractIdempotencyKey(Request $request): string
    {
        $raw = $request->header('Idempotency-Key');
        $key = is_string($raw) ? trim($raw) : '';

        if ($key === '') {
            throw new IdempotencyKeyMissingException;
        }

        if (mb_strlen($key) > 128) {
            throw new DomainException(
                'The Idempotency-Key header may not exceed 128 characters.',
                'INVALID_IDEMPOTENCY_KEY',
                422
            );
        }

        return $key;
    }

    /**
     * @param  array<string, mixed>  $canonicalPayload
     */
    protected function runIdempotent(
        IdempotencyService $idempotencyService,
        Request $request,
        int $shopId,
        string $operationType,
        array $canonicalPayload,
        callable $operation,
    ): JsonResponse {
        $idempotencyKey = $this->extractIdempotencyKey($request);

        $result = $idempotencyService->execute(
            shopId: $shopId,
            operationType: $operationType,
            idempotencyKey: $idempotencyKey,
            canonicalPayload: $canonicalPayload,
            operation: $operation,
        );

        return response()
            ->json($result['body'], $result['status'])
            ->header('X-Idempotency-Replayed', $result['replayed'] ? 'true' : 'false');
    }

    /**
     * Format standard API envelope payload for storage inside idempotency_keys.
     *
     * @return array<string, mixed>
     */
    protected function idempotentBody(mixed $data, string $message = 'Operation completed successfully.'): array
    {
        return [
            'success' => true,
            'message' => $message,
            'data' => $data,
        ];
    }
}
