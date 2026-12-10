<?php

namespace App\Exceptions;

final class TenantContextException extends DomainException
{
    public static function missingTenantEmployee(): self
    {
        return new self(
            'A valid tenant employee context is required for this operation.',
            'TENANT_CONTEXT_REQUIRED',
            403
        );
    }

    public static function inactiveShop(): self
    {
        return new self(
            'Your shop account is currently inactive or suspended.',
            'SHOP_INACTIVE',
            403
        );
    }

    public static function branchNotAllowedForBranchlessShop(): self
    {
        return new self(
            'Branch selection is not permitted for a branchless shop.',
            'BRANCH_NOT_SUPPORTED',
            422
        );
    }

    public static function branchSelectionRequired(): self
    {
        return new self(
            'An authorized operating branch (X-Branch-Id) is required for this operation.',
            'BRANCH_CONTEXT_REQUIRED',
            422
        );
    }

    public static function unauthorizedBranch(): self
    {
        return new self(
            'You are not authorized to operate in the requested branch.',
            'BRANCH_ACCESS_DENIED',
            403
        );
    }

    public static function platformAdminOnly(): self
    {
        return new self(
            'Platform administrator privileges are required for this endpoint.',
            'PLATFORM_ADMIN_REQUIRED',
            403
        );
    }
}
