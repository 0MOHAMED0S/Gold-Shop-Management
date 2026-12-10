<?php

namespace App\Http\Middleware;

use App\Exceptions\InactiveAccountException;
use App\Exceptions\TenantContextException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePlatformAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            abort(401, 'Unauthenticated.');
        }

        if (! $user->is_active) {
            throw new InactiveAccountException('Your administrator account is inactive.');
        }

        if (! $user->isPlatformAdmin()) {
            throw TenantContextException::platformAdminOnly();
        }

        return $next($request);
    }
}
