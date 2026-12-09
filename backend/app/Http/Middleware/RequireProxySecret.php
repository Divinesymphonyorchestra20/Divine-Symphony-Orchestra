<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * When DSO_PROXY_SECRET is set, only the website's own server (which adds the header) can reach the API.
 */
class RequireProxySecret
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = config('dso.proxy_secret');
        if ($secret !== '' && ! hash_equals($secret, (string) $request->header('X-DSO-Proxy-Secret'))) {
            return response()->json(['error' => 'Not found.'], 404);
        }

        return $next($request);
    }
}
