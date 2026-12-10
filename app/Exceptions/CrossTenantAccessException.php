<?php

namespace App\Exceptions;

final class CrossTenantAccessException extends DomainException
{
    public function __construct(string $message = 'Cross-tenant access is forbidden.')
    {
        parent::__construct($message, 'CROSS_TENANT_ACCESS_DENIED', 403);
    }
}
