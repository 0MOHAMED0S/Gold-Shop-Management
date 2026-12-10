<?php

namespace App\Exceptions;

final class InactiveAccountException extends DomainException
{
    public function __construct(string $message = 'Account or shop is inactive.')
    {
        parent::__construct($message, 'ACCOUNT_INACTIVE', 403);
    }
}
