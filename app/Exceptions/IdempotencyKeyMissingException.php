<?php

namespace App\Exceptions;

final class IdempotencyKeyMissingException extends DomainException
{
    public function __construct(string $message = 'An Idempotency-Key header is required for this operation.')
    {
        parent::__construct($message, 'IDEMPOTENCY_KEY_REQUIRED', 422);
    }
}
