<?php

namespace App\Exceptions;

final class InvalidDomainOperationException extends DomainException
{
    public static function inactiveTargetUser(string $message = 'Target user account is inactive.'): self
    {
        return new self($message, 'INACTIVE_TARGET_USER', 422);
    }

    public static function invalidRoleAssignment(string $role): self
    {
        return new self("Role '{$role}' cannot be assigned to a tenant employee.", 'INVALID_ROLE_ASSIGNMENT', 422);
    }
}
