<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin pages answer 404, not 403 or a login redirect, to everyone else, so
 * their existence is not revealed.
 */
class EnsureAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user() !== null && Gate::allows('view-admin-report'), 404);

        return $next($request);
    }
}
