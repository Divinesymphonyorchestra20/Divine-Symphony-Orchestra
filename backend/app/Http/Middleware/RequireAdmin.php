<?php

namespace App\Http\Middleware;

use App\Auth\AdminSessions;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Usage: ->middleware('admin') for any signed-in administrator,
 * or ->middleware('admin:content.publish') to also require a permission.
 */
class RequireAdmin
{
    public function handle(Request $request, Closure $next, ?string $permission = null): Response
    {
        $identity = AdminSessions::resolve($request);
        if (! $identity) {
            return response()->json(['error' => 'Sign in with an authorised administrator account.'], 401);
        }
        if ($permission && ! $identity->can($permission)) {
            return response()->json(['error' => 'Your administrator account does not have permission for this action.'], 403);
        }

        return $next($request);
    }
}
