<?php

namespace App\Http\Middleware;

use App\Exceptions\TenantContextException;
use App\Support\Tenancy\OperatingContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureBranchContext
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var OperatingContext|null $context */
        $context = $request->attributes->get('operating_context')
            ?? (app()->bound(OperatingContext::class) ? app(OperatingContext::class) : null);

        if (! $context) {
            throw TenantContextException::missingTenantEmployee();
        }

        if ($context->hasBranches && ! $context->isBranchScoped()) {
            throw TenantContextException::branchSelectionRequired();
        }

        return $next($request);
    }
}
