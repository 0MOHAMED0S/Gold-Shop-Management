<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

final class SyncTransientException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $errorCode = 'SYNC_TRANSIENT_FAILURE',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
