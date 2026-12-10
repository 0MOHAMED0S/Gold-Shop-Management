<?php

namespace App\Exceptions;

final class IdempotencyConflictException extends DomainException
{
    public function __construct(
        string $message = 'Idempotency key has already been used with a different request payload.'
    ) {
        parent::__construct($message, 'IDEMPOTENCY_CONFLICT', 409);
    }
}
