<?php

namespace App\Http\Controllers;

use App\Auth\AdminSessions;
use App\Auth\Passwords;
use App\Http\Controllers\Concerns\ReadsJson;
use App\Support\Audit;
use App\Support\RateLimit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AuthController extends Controller
{
    use ReadsJson;

    private const LOGIN_FAILED = 'The email address or password is incorrect.';

    public function login(Request $request): JsonResponse
    {
        $ip = (string) $request->ip();
        if ($wait = RateLimit::hit('login_ip', $ip)) {
            return RateLimit::response('Too many sign-in attempts. Try again later.', $wait);
        }
        $body = $this->jsonObject($request, 4_096);
        $email = strtolower(trim((string) ($body['email'] ?? '')));
        $password = (string) ($body['password'] ?? '');
        if ($email === '' || $password === '' || strlen($email) > 320 || strlen($password) > Passwords::MAX_LENGTH * 4) {
            return response()->json(['error' => 'Enter your email address and password.'], 400);
        }
        if ($wait = RateLimit::hit('login_account', $email)) {
            return RateLimit::response('Too many sign-in attempts. Try again later.', $wait);
        }

        $user = DB::table('admin_users')->where('email', $email)->first();
        $failure = function (string $reason) use ($user, $email, $ip): JsonResponse {
            Audit::record('admin.login_failed', 'admin_user', $user?->id, [
                'reason' => $reason, 'account' => Audit::fingerprint($email), 'ip' => Audit::fingerprint($ip),
            ], $user?->id);

            return response()->json(['error' => self::LOGIN_FAILED], 401);
        };

        if (! $user || $user->status !== 'active') {
            Passwords::verifyAgainstDummy($password);

            return $failure($user ? 'inactive' : 'unknown_account');
        }
        if ($user->locked_until && now()->lt($user->locked_until)) {
            Passwords::verifyAgainstDummy($password);

            return $failure('locked');
        }
        if (Passwords::isLegacy($user->password_hash)) {
            Passwords::verifyAgainstDummy($password);

            return $failure('password_reset_required');
        }

        $check = Passwords::verify($password, $user->password_hash);
        if (! $check['valid']) {
            $count = $user->failed_login_count + 1;
            $lock = $count >= config('dso.login.max_failures');
            DB::table('admin_users')->where('id', $user->id)->update([
                'failed_login_count' => $lock ? 0 : $count,
                'locked_until' => $lock ? now()->addMinutes(config('dso.login.lock_minutes')) : $user->locked_until,
            ]);
            if ($lock) {
                Audit::record('admin.account_locked', 'admin_user', $user->id, ['ip' => Audit::fingerprint($ip)], $user->id);
            }

            return $failure('wrong_password');
        }

        $update = ['failed_login_count' => 0, 'locked_until' => null, 'last_login_at' => now(), 'updated_at' => now()];
        if ($check['needsRehash']) {
            $update['password_hash'] = Passwords::hash($password);
        }
        DB::table('admin_users')->where('id', $user->id)->update($update);
        RateLimit::clear('login_account', $email);
        $token = AdminSessions::create($user->id);
        Audit::record('admin.login_succeeded', 'admin_user', $user->id, ['ip' => Audit::fingerprint($ip)], $user->id);

        return response()->json(['ok' => true])->withCookie(AdminSessions::cookie($token));
    }

    public function logout(Request $request): JsonResponse
    {
        $identity = AdminSessions::resolve($request);
        AdminSessions::revoke($request);
        if ($identity) {
            Audit::record('admin.logout', 'admin_user', $identity->id, [], $identity->id);
        }

        return response()->json(['ok' => true], 200, ['Clear-Site-Data' => '"cookies", "storage"'])
            ->withCookie(AdminSessions::forgetCookie());
    }

    public function session(Request $request): JsonResponse
    {
        $identity = AdminSessions::resolve($request);

        return $identity
            ? response()->json(['authenticated' => true, 'admin' => $identity->toArray()])
            : response()->json(['authenticated' => false], 401);
    }

    public function ownerActivationCheck(Request $request): JsonResponse
    {
        if ($wait = RateLimit::hit('owner_activation_ip', (string) $request->ip())) {
            return RateLimit::response('Too many activation attempts. Try again later.', $wait);
        }
        $body = $this->jsonObject($request, 2_048);
        if (! $this->validSetupToken((string) ($body['setupToken'] ?? ''))) {
            return response()->json(['error' => 'The setup token was not accepted.'], 403);
        }
        $owner = DB::table('admin_users')->where('email', config('dso.owner_email'))->first();
        if (! $owner || $owner->status !== 'invited' || $owner->password_hash) {
            return response()->json(['ok' => false, 'database' => 'connected', 'invitation' => 'not_available'], 409);
        }

        return response()->json(['ok' => true, 'database' => 'connected', 'invitation' => 'ready']);
    }

    public function ownerActivate(Request $request): JsonResponse
    {
        $ip = (string) $request->ip();
        if ($wait = RateLimit::hit('owner_activation_ip', $ip)) {
            return RateLimit::response('Too many activation attempts. Try again later.', $wait);
        }
        $body = $this->jsonObject($request, 4_096);
        $email = strtolower(trim((string) ($body['email'] ?? '')));
        $password = (string) ($body['password'] ?? '');
        $fullName = mb_substr(trim((string) ($body['fullName'] ?? '')), 0, 160);

        if (! $this->validSetupToken((string) ($body['setupToken'] ?? ''))) {
            Audit::record('admin.owner_activation_rejected', 'admin_user', null, ['ip' => Audit::fingerprint($ip)]);

            return response()->json(['error' => 'The setup link is invalid or has expired.'], 403);
        }
        if ($email === '' || $email !== config('dso.owner_email')) {
            return response()->json(['error' => 'This setup link is restricted to the invited Owner account.'], 403);
        }
        if ($error = Passwords::policyError($password, ['email' => $email])) {
            return response()->json(['error' => $error], 400);
        }
        if (mb_strlen($fullName) < 2) {
            return response()->json(['error' => "Enter the Owner's full name or approved display name."], 400);
        }

        $hash = Passwords::hash($password);
        $userId = DB::transaction(function () use ($email, $fullName, $hash, $ip) {
            $owner = DB::table('admin_users')->where('email', $email)->lockForUpdate()->first();
            if (! $owner || $owner->status !== 'invited' || $owner->password_hash) {
                return null;
            }
            DB::table('admin_users')->where('id', $owner->id)->update([
                'full_name' => $fullName, 'password_hash' => $hash, 'status' => 'active',
                'password_changed_at' => now(), 'updated_at' => now(),
            ]);
            Audit::record('admin.owner_activated', 'admin_user', $owner->id, ['ip' => Audit::fingerprint($ip)], $owner->id);

            return $owner->id;
        });
        if (! $userId) {
            return response()->json(['error' => 'This invitation has already been used or is no longer available.'], 409);
        }

        return response()->json(['ok' => true])->withCookie(AdminSessions::cookie(AdminSessions::create($userId)));
    }

    private function validSetupToken(string $supplied): bool
    {
        $expected = (string) config('dso.owner_setup_token');

        return strlen($expected) >= 32 && hash_equals($expected, $supplied);
    }
}
