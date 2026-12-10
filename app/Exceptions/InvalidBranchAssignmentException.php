<?php

namespace App\Exceptions;

final class InvalidBranchAssignmentException extends DomainException
{
    public function __construct(string $message = 'Invalid branch assignment for employee or shop.')
    {
        parent::__construct($message, 'INVALID_BRANCH_ASSIGNMENT', 422);
    }
}
