<?php

namespace App\Http\Middleware;

use App\Services\Tenancy\OperatingContextResolver;
use App\Support\Tenancy\OperatingContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTenantContext
{
    public function __construct(
        private readonly OperatingContextResolver $resolver,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            abort(401, 'Unauthenticated.');
        }

        $context = $this->resolver->resolveForRequest($user, $request);

        app()->instance(OperatingContext::class, $context);
        $request->attributes->set('operating_context', $context);

        return $next($request);
    }
}
