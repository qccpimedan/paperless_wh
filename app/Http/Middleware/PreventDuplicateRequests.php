<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class PreventDuplicateRequests
{
    public function handle(Request $request, Closure $next)
    {
        if (!in_array(strtoupper($request->method()), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $next($request);
        }

        $identity = $request->user()?->getAuthIdentifier() ?? $request->ip();
        $payload = $request->except(['_token', '_method']);
        $payloadJson = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        $key = 'anti-double-submit:' . sha1(implode('|', [
            $identity,
            strtoupper($request->method()),
            $request->fullUrl(),
            $payloadJson ?: '',
        ]));

        // Atomic add: request identik ditolak selama 5 detik.
        if (!Cache::add($key, true, now()->addSeconds(5))) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Permintaan yang sama sedang diproses. Mohon tunggu sebentar.',
                ], 429);
            }

            return back()->withInput()->with('warning', 'Permintaan yang sama sedang diproses. Mohon tunggu sebentar.');
        }

        return $next($request);
    }
}
