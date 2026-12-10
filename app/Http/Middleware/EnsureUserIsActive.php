<?php

namespace App\Http\Middleware;

use App\Exceptions\InactiveAccountException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            abort(401, 'Unauthenticated.');
        }

        if (! $user->is_active) {
            throw new InactiveAccountException('Your user account is inactive.');
        }

        return $next($request);
    }
}
