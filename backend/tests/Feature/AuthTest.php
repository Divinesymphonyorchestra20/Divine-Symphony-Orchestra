<?php

namespace Tests\Feature;

use App\Auth\AdminSessions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    private function login(string $email, string $password, array $headers = [])
    {
        return $this->postJson('/api/admin/login', ['email' => $email, 'password' => $password], $headers);
    }

    public function test_correct_password_signs_in_with_an_http_only_cookie(): void
    {
        [, $email] = $this->makeAdmin();
        $response = $this->login(strtoupper($email), self::PASSWORD)->assertOk();
        $cookie = $response->getCookie(config('dso.session.cookie'), false);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertSame(1, DB::table('admin_sessions')->count());
        // Only the hash of the token is stored.
        $this->assertSame(hash('sha256', $cookie->getValue()), DB::table('admin_sessions')->value('token_hash'));
    }

    public function test_wrong_password_and_unknown_email_get_the_same_answer(): void
    {
        [, $email] = $this->makeAdmin();
        $wrong = $this->login($email, 'not-the-password-1')->assertStatus(401)->json('error');
        $unknown = $this->login('nobody@dso.test', 'not-the-password-1')->assertStatus(401)->json('error');
        $this->assertSame($wrong, $unknown);
        $this->assertSame(2, DB::table('audit_events')->where('action', 'admin.login_failed')->count());
    }

    public function test_account_locks_after_five_failures_even_for_the_right_password(): void
    {
        [$id, $email] = $this->makeAdmin();
        for ($i = 0; $i < 5; $i++) {
            $this->login($email, 'not-the-password-'.$i)->assertStatus(401);
        }
        $this->assertNotNull(DB::table('admin_users')->where('id', $id)->value('locked_until'));
        // Different IP so only the account lock applies, not the per-account rate limit.
        $this->login($email, self::PASSWORD, ['REMOTE_ADDR' => '10.0.0.9'])->assertStatus(429);
        \Illuminate\Support\Facades\RateLimiter::clear('dso:login_account:'.\App\Support\Audit::fingerprint($email));
        $this->login($email, self::PASSWORD)->assertStatus(401);
        $this->assertSame(0, DB::table('admin_sessions')->count());
    }

    public function test_login_is_rate_limited_per_ip(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->login("user$i@dso.test", 'not-the-password-1');
        }
        $this->login('other@dso.test', 'not-the-password-1')->assertStatus(429)->assertHeader('Retry-After');
    }

    public function test_inactive_and_legacy_hash_accounts_cannot_sign_in(): void
    {
        [, $disabled] = $this->makeAdmin('owner', 'disabled');
        $this->login($disabled, self::PASSWORD)->assertStatus(401);
        [, $legacy] = $this->makeAdmin('owner', 'active', 'scrypt$ln=17,r=8,p=1$c2FsdA$aGFzaA');
        $this->login($legacy, self::PASSWORD)->assertStatus(401);
        $this->assertSame(1, DB::table('audit_events')->whereJsonContains('metadata->reason', 'password_reset_required')->count());
    }

    public function test_logout_revokes_the_session(): void
    {
        $headers = $this->actingAsAdmin();
        $this->getJson('/api/admin/session', $headers)->assertOk()->assertJsonPath('authenticated', true);
        $this->postJson('/api/admin/logout', [], $headers)->assertOk()->assertHeader('Clear-Site-Data');
        $this->getJson('/api/admin/session', $headers)->assertStatus(401);
    }

    public function test_idle_and_expired_sessions_are_refused(): void
    {
        $headers = $this->actingAsAdmin();
        DB::table('admin_sessions')->update(['last_seen_at' => now()->subMinutes(config('dso.session.idle_minutes') + 1)]);
        $this->getJson('/api/admin/session', $headers)->assertStatus(401);

        $headers = $this->actingAsAdmin();
        DB::table('admin_sessions')->whereNull('revoked_at')->update(['expires_at' => now()->subMinute(), 'created_at' => now()->subHours(9)]);
        $this->getJson('/api/admin/session', $headers)->assertStatus(401);
    }

    public function test_disabling_an_account_ends_its_sessions(): void
    {
        [$id] = $this->makeAdmin();
        $headers = ['Authorization' => 'Bearer '.AdminSessions::create($id)];
        $this->getJson('/api/admin/session', $headers)->assertOk();
        DB::table('admin_users')->where('id', $id)->update(['status' => 'disabled']);
        $this->getJson('/api/admin/session', $headers)->assertStatus(401);
    }

    public function test_owner_activation_requires_the_setup_token_and_runs_once(): void
    {
        DB::table('admin_users')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'email' => 'owner@dso.test', 'full_name' => 'Owner',
            'status' => 'invited', 'created_at' => now(), 'updated_at' => now()]);
        $body = ['email' => 'owner@dso.test', 'fullName' => 'DSO Owner', 'password' => 'A-much-better-passphrase-7'];
        $this->postJson('/api/admin/owner-activation', $body + ['setupToken' => 'wrong'])->assertStatus(403);
        $this->postJson('/api/admin/owner-activation', ['password' => 'short'] + $body + ['setupToken' => config('dso.owner_setup_token')])->assertStatus(400);
        $this->postJson('/api/admin/owner-activation', $body + ['setupToken' => config('dso.owner_setup_token')])->assertOk();
        $this->postJson('/api/admin/owner-activation', $body + ['setupToken' => config('dso.owner_setup_token')])->assertStatus(409);
        $this->login('owner@dso.test', 'A-much-better-passphrase-7')->assertOk();
    }
}
