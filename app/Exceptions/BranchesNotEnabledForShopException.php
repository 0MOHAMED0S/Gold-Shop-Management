<?php

namespace App\Exceptions;

final class BranchesNotEnabledForShopException extends DomainException
{
    public function __construct()
    {
        parent::__construct(
            'This shop is configured as branchless. Enable branches on the shop configuration before creating branches.',
            'BRANCHES_NOT_ENABLED',
            422
        );
    }
}
