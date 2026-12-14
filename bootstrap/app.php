<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Percayai header reverse proxy (Traefik/Coolify) agar skema HTTPS, host, dan IP klien
        // dikenali secara akurat tanpa hardcode domain VPS, sementara localhost tetap HTTP.
        $middleware->trustProxies(
            at: env('TRUSTED_PROXIES', '*'),
            headers: \Illuminate\Http\Request::HEADER_X_FORWARDED_FOR
                | \Illuminate\Http\Request::HEADER_X_FORWARDED_HOST
                | \Illuminate\Http\Request::HEADER_X_FORWARDED_PORT
                | \Illuminate\Http\Request::HEADER_X_FORWARDED_PROTO
                | \Illuminate\Http\Request::HEADER_X_FORWARDED_PREFIX
                | \Illuminate\Http\Request::HEADER_X_FORWARDED_AWS_ELB
        );

        $middleware->alias([
            'auth.apikey'        => \App\Http\Middleware\AuthenticateApiKey::class,
            'role'               => \App\Http\Middleware\RoleMiddleware::class,
            'check_active'       => \App\Http\Middleware\CheckActive::class,
            'brute.force'        => \App\Http\Middleware\BruteForceProtectionMiddleware::class,
            'admin.access'       => \App\Http\Middleware\AdminAccessMiddleware::class,
            'waf'                => \App\Http\Middleware\WafMiddleware::class,
        ]);
        // WAF sebagai lapisan pertama (sebelum semua middleware lain)
        $middleware->prependToGroup('web', \App\Http\Middleware\WafMiddleware::class);
        $middleware->prependToGroup('api', \App\Http\Middleware\WafMiddleware::class);
        // Terapkan CheckActive ke semua web request yang sudah login
        $middleware->appendToGroup('web', \App\Http\Middleware\CheckActive::class);
        // Validasi ulang sesi yang memakai identitas persona (mode penguji) pada setiap request
        $middleware->appendToGroup('web', \App\Http\Middleware\ValidateTesterSession::class);
        // Terapkan input sanitization ke semua web request (anti-XSS di layer request)
        $middleware->appendToGroup('web', \App\Http\Middleware\SanitizeInputMiddleware::class);
        // Terapkan BSSN & OWASP HTTP Security Headers ke seluruh request
        $middleware->appendToGroup('web', \App\Http\Middleware\SecurityHeadersMiddleware::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\SecurityHeadersMiddleware::class);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(function (\Illuminate\Http\Exceptions\ThrottleRequestsException $e, \Illuminate\Http\Request $request) {
            if ($request->is('login') && ! $request->expectsJson()) {
                $retryAfter = max(1, (int) ($e->getHeaders()['Retry-After'] ?? 60));
                $message = "Terlalu banyak percobaan masuk. Silakan tunggu {$retryAfter} detik lalu coba lagi.";
                $errorBag = (new \Illuminate\Support\ViewErrorBag())
                    ->put('default', new \Illuminate\Support\MessageBag(['email' => [$message]]));

                return response()->view('auth.login', [
                    'errors' => $errorBag,
                    'locked' => true,
                ], 429)->withHeaders($e->getHeaders());
            }
        });
    })->create();
