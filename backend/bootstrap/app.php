<?php

use App\Http\Middleware\ApiSecurityHeaders;
use App\Http\Middleware\RejectCrossSiteWrites;
use App\Http\Middleware\RequireAdmin;
use App\Http\Middleware\RequireProxySecret;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Client IPs (for rate limits and audit fingerprints) are taken from X-Forwarded-For
        // only when the request comes from one of these proxies (the website's server).
        $middleware->trustProxies(
            at: array_values(array_filter(array_map('trim', explode(',', (string) env('DSO_TRUSTED_PROXIES', '127.0.0.1,::1'))))),
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_HOST,
        );
        $middleware->api(prepend: [
            ApiSecurityHeaders::class,
            RequireProxySecret::class,
            RejectCrossSiteWrites::class,
        ]);
        $middleware->alias(['admin' => RequireAdmin::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
        // Never send stack traces or internal messages to the browser, even with APP_DEBUG on.
        $exceptions->render(function (Throwable $error, Request $request) {
            if (! $request->is('api/*') || $error instanceof \App\Support\ApiException) {
                return null;
            }
            if ($error instanceof HttpExceptionInterface) {
                $status = $error->getStatusCode();
                $message = match ($status) {
                    404 => 'Not found.',
                    405 => 'Method not allowed.',
                    413 => 'The request is too large.',
                    429 => 'Too many requests. Try again later.',
                    default => 'The request could not be completed.',
                };

                return response()->json(['error' => $message], $status);
            }
            report($error);

            return response()->json(['error' => 'The server could not complete the request. Please try again.'], 503);
        });
    })->create();
