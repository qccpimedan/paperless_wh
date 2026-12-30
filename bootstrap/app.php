<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
            api: __DIR__ . '/../routes/api.php',

        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->appendToGroup('web', \App\Http\Middleware\SetPlantTimezone::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\CheckForceLogout::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\CheckMedanSubArea::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\PreventDuplicateRequests::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\SetPlantTimezone::class);
        $middleware->alias([
            'dashboard.api' => \App\Http\Middleware\AuthenticateDashboardApiToken::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->respond(function ($response, $exception, Request $request) {
            if ($response->getStatusCode() === 419) {
                $sent = (string) ($request->input('_token') ?? $request->header('X-CSRF-TOKEN'));
                $expected = $request->hasSession() ? (string) $request->session()->token() : '';
                $hasCookie = $request->hasCookie(config('session.cookie'));
                $xsrfOnly = $request->hasHeader('X-XSRF-TOKEN') && ! $request->hasHeader('X-CSRF-TOKEN');

                [$cause, $check] = match (true) {
                    ! $hasCookie => ['Session cookie missing or unreadable', 'Check session cookie configuration and APP_KEY'],
                    $sent === '' && $xsrfOnly => ['Only X-XSRF-TOKEN was sent', 'Send X-CSRF-TOKEN from the meta tag'],
                    $sent === '' => ['No CSRF token sent', 'Check @csrf or X-CSRF-TOKEN on AJAX'],
                    $sent !== $expected && ! Auth::id() => ['Session expired or was not found', 'Check the sessions table and session configuration'],
                    $sent !== $expected => ['Old CSRF token on the page', 'Refresh the page or inspect stale tabs/cache'],
                    default => ['Token matches; inspect custom middleware or abort(419)', 'Review route middleware'],
                };

                Log::warning('419 CSRF diagnostic', [
                    'url' => $request->fullUrl(),
                    'method' => $request->method(),
                    'referer' => $request->header('referer'),
                    'ip' => $request->ip(),
                    'user_id' => Auth::id(),
                    'session_cookie' => config('session.cookie'),
                    'session_path' => config('session.path'),
                    'has_cookie' => $hasCookie,
                    'sent' => substr($sent, 0, 8),
                    'expected' => substr($expected, 0, 8),
                    'xsrf_only' => $xsrfOnly,
                    'cause' => $cause,
                    'check' => $check,
                ]);
            }

            return $response;
        });

        $exceptions->render(function (\Illuminate\Session\TokenMismatchException $e, $request) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'CSRF token mismatch. Sesi telah diperbarui, silakan coba lagi.',
                    'csrf_token' => csrf_token()
                ], 419);
            }

            return redirect()->back()
                ->withInput($request->except('_token'))
                ->with('error', 'Halaman sempat tidak aktif (CSRF Expired). Data isian Anda telah kami selamatkan! Silakan tekan tombol Simpan sekali lagi.');
        });
    })->create();
