<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_proxy_secret_is_required_when_configured(): void
    {
        config(['dso.proxy_secret' => 'a-long-shared-secret-for-the-proxy']);
        $this->getJson('/api/public/content/homepage')->assertStatus(404)->assertJsonMissingPath('missing');
        $this->getJson('/api/public/content/homepage', ['X-DSO-Proxy-Secret' => 'wrong'])->assertStatus(404);
        $this->getJson('/api/public/content/homepage', ['X-DSO-Proxy-Secret' => 'a-long-shared-secret-for-the-proxy'])->assertJsonPath('missing', true);
    }

    public function test_cross_site_writes_are_refused(): void
    {
        $this->postJson('/api/admin/login', [], ['Origin' => 'https://evil.example'])->assertStatus(403);
        $this->postJson('/api/admin/login', [], ['Sec-Fetch-Site' => 'cross-site'])->assertStatus(403);
        $this->postJson('/api/admin/login', ['email' => 'x@dso.test', 'password' => 'y'], ['Origin' => 'http://localhost:3000'])->assertStatus(401);
    }

    public function test_admin_endpoints_need_a_session(): void
    {
        foreach (['/api/admin/homepage', '/api/admin/history', '/api/admin/media-library', '/api/admin/people/musicians', '/api/admin/orchestra-applications'] as $url) {
            $this->getJson($url)->assertStatus(401);
        }
        $this->getJson('/api/admin/homepage', ['Authorization' => 'Bearer not-a-real-token-but-long-enough-000000'])->assertStatus(401);
    }

    public function test_roles_limit_what_an_admin_can_do(): void
    {
        $editor = $this->actingAsAdmin('editor');
        $this->getJson('/api/admin/people/musicians', $editor)->assertOk();
        $this->putJson('/api/admin/patron-profile', ['action' => 'publish', 'content' => []], $editor)->assertStatus(403);
        $this->putJson('/api/admin/site-content', ['events' => [], 'news' => []], $editor)->assertStatus(403);
        $publisher = $this->actingAsAdmin('publisher');
        $this->getJson('/api/admin/media-library', $publisher)->assertStatus(403);
    }

    public function test_responses_carry_security_headers_and_hide_internals(): void
    {
        $response = $this->getJson('/api/admin/homepage', $this->actingAsAdmin());
        $response->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('X-Frame-Options', 'DENY');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->getJson('/api/does-not-exist')->assertStatus(404)->assertExactJson(['error' => 'Not found.']);
        $this->call('PUT', '/api/admin/homepage', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => $this->actingAsAdmin()['Authorization']], '{bad json')
            ->assertStatus(400)->assertJsonMissingPath('trace');
    }
}
