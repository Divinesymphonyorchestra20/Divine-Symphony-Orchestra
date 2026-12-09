<?php

namespace App\Auth;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Opaque administrator sessions. The browser holds a random token; the database stores only its SHA-256.
 * Sessions end after an absolute lifetime, after an idle period, on sign-out, or when the account is disabled.
 */
final class AdminSessions
{
    public static function create(string $userId): string
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now = now();
        DB::table('admin_sessions')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $userId,
            'token_hash' => hash('sha256', $token),
            'expires_at' => $now->copy()->addMinutes(config('dso.session.absolute_minutes')),
            'last_seen_at' => $now,
            'created_at' => $now,
        ]);

        return $token;
    }

    public static function tokenFrom(Request $request): ?string
    {
        $token = $request->cookies->get(config('dso.session.cookie')) ?: $request->bearerToken();

        return is_string($token) && preg_match('/^[A-Za-z0-9_-]{32,128}$/', $token) ? $token : null;
    }

    public static function resolve(Request $request): ?AdminIdentity
    {
        if ($request->attributes->has('dso.admin')) {
            return $request->attributes->get('dso.admin');
        }
        $identity = null;
        $token = self::tokenFrom($request);
        if ($token) {
            $now = now();
            $row = DB::table('admin_sessions as s')
                ->join('admin_users as u', 'u.id', '=', 's.user_id')
                ->where('s.token_hash', hash('sha256', $token))
                ->whereNull('s.revoked_at')
                ->where('s.expires_at', '>', $now)
                ->where('s.last_seen_at', '>', $now->copy()->subMinutes(config('dso.session.idle_minutes')))
                ->where('u.status', 'active')
                ->select('s.id as session_id', 's.last_seen_at', 'u.id', 'u.email', 'u.full_name')
                ->first();
            if ($row) {
                $grants = DB::table('user_roles as ur')
                    ->join('roles as r', 'r.id', '=', 'ur.role_id')
                    ->leftJoin('role_permissions as rp', 'rp.role_id', '=', 'r.id')
                    ->leftJoin('permissions as p', 'p.id', '=', 'rp.permission_id')
                    ->where('ur.user_id', $row->id)
                    ->select('r.key as role', 'p.key as permission')
                    ->get();
                // Refresh the idle timer at most once a minute.
                if (now()->diffInSeconds($row->last_seen_at, true) > 60) {
                    DB::table('admin_sessions')->where('id', $row->session_id)->update(['last_seen_at' => $now]);
                }
                $identity = new AdminIdentity(
                    $row->id, $row->session_id, $row->email, $row->full_name,
                    $grants->pluck('role')->unique()->sort()->values()->all(),
                    $grants->pluck('permission')->filter()->unique()->sort()->values()->all(),
                );
            }
        }
        $request->attributes->set('dso.admin', $identity);

        return $identity;
    }

    public static function revoke(Request $request): void
    {
        $token = self::tokenFrom($request);
        if ($token) {
            DB::table('admin_sessions')->where('token_hash', hash('sha256', $token))->whereNull('revoked_at')->update(['revoked_at' => now()]);
        }
    }

    public static function revokeAllFor(string $userId): void
    {
        DB::table('admin_sessions')->where('user_id', $userId)->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }

    public static function cookie(string $token): Cookie
    {
        return Cookie::create(config('dso.session.cookie'), $token)
            ->withExpires(now()->addMinutes(config('dso.session.absolute_minutes')))
            ->withPath('/')
            ->withSecure(config('dso.session.secure'))
            ->withHttpOnly(true)
            ->withSameSite('lax');
    }

    public static function forgetCookie(): Cookie
    {
        return Cookie::create(config('dso.session.cookie'), '')
            ->withExpires(1)
            ->withPath('/')
            ->withSecure(config('dso.session.secure'))
            ->withHttpOnly(true)
            ->withSameSite('lax');
    }
}
