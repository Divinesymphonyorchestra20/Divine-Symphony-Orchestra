<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\RateLimiter;

/** Fixed-window limits from config('dso.rate_limits'), stored in the shared cache table. */
final class RateLimit
{
    /** Records an attempt. Returns null when allowed, or the seconds to wait when the limit is reached. */
    public static function hit(string $rule, string $subject): ?int
    {
        [$max, $window] = config("dso.rate_limits.$rule");
        $key = self::key($rule, $subject);
        if (RateLimiter::tooManyAttempts($key, $max)) {
            return max(1, RateLimiter::availableIn($key));
        }
        RateLimiter::hit($key, $window);

        return null;
    }

    public static function clear(string $rule, string $subject): void
    {
        RateLimiter::clear(self::key($rule, $subject));
    }

    public static function response(string $message, int $retryAfter): JsonResponse
    {
        return response()->json(['error' => $message], 429, ['Retry-After' => (string) $retryAfter]);
    }

    private static function key(string $rule, string $subject): string
    {
        return 'dso:'.$rule.':'.Audit::fingerprint($subject);
    }
}
