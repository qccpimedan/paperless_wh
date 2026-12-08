<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class AuthenticateDashboardApiToken
{
    public function handle(Request $request, Closure $next)
    {
        $expectedToken = (string) config('services.dashboard_api_token');
        $providedToken = (string) $request->bearerToken();

        if ($expectedToken === '' || $providedToken === '' || !hash_equals($expectedToken, $providedToken)) {
            return response()->json(['message' => 'Bearer token Dashboard API tidak valid.'], 401);
        }

        return $next($request);
    }
}
