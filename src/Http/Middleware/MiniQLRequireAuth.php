<?php

namespace MiniQL\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Enforces `miniql.security.require_auth`. Uses whichever guard the route's
 * own middleware (e.g. auth:sanctum) resolved, falling back to the default.
 */
class MiniQLRequireAuth
{
    public function handle(Request $request, Closure $next): mixed
    {
        if (config('miniql.security.require_auth', false) && !$request->user()) {
            return response()->json([
                'data'   => null,
                'errors' => [['message' => 'Unauthenticated.']],
            ], 401);
        }

        return $next($request);
    }
}
