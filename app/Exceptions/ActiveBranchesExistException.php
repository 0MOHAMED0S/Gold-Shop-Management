<?php

namespace App\Exceptions;

final class ActiveBranchesExistException extends DomainException
{
    public function __construct()
    {
        parent::__construct(
            'Cannot convert shop to branchless mode while branches still exist.',
            'ACTIVE_BRANCHES_EXIST',
            422
        );
    }
}
