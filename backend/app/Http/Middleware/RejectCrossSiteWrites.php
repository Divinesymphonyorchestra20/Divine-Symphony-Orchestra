<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * CSRF defence for cookie-authenticated writes: refuse state-changing requests that a browser
 * reports as coming from another site. Server-to-server calls send neither header and pass.
 */
class RejectCrossSiteWrites
{
    public function handle(Request $request, Closure $next): Response
    {
        if (in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $next($request);
        }
        $fetchSite = strtolower((string) $request->header('Sec-Fetch-Site'));
        if ($fetchSite === 'cross-site') {
            return response()->json(['error' => 'Cross-site requests are not allowed.'], 403);
        }
        $origin = $request->header('Origin');
        if ($origin !== null && ! in_array(rtrim($origin, '/'), config('dso.allowed_origins'), true)) {
            return response()->json(['error' => 'Cross-site requests are not allowed.'], 403);
        }

        return $next($request);
    }
}
