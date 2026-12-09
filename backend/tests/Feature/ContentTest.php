<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ContentTest extends TestCase
{
    use RefreshDatabase;

    private function homepage(array $overrides = []): array
    {
        $image = ['src' => '/images/hero.jpg', 'alt' => 'Orchestra', 'position' => 'center', 'caption' => '', 'credit' => ''];
        $block = ['eyebrow' => 'e', 'title' => 't', 'text' => 'x', 'button' => 'b', 'href' => '/about'];

        return array_replace_recursive([
            'version' => 1, 'updatedAt' => '2026-12-01T00:00:00.000Z',
            'theme' => ['purple' => '#4B0758', 'plum' => '#310333', 'magenta' => '#B20A69', 'gold' => '#F4D000'],
            'hero' => $block + ['accent' => 'a', 'image' => $image],
            'links' => [['title' => 'Music', 'description' => 'd', 'href' => '/music', 'icon' => 'music']],
            'history' => $block, 'feature' => $block + ['accent' => 'a', 'image' => $image], 'event' => $block, 'news' => $block,
            'media' => ['eyebrow' => 'e', 'title' => 't', 'text' => 'x', 'items' => []],
            'sections' => [['id' => 'hero', 'visible' => true]],
        ], $overrides);
    }

    public function test_draft_is_private_until_published(): void
    {
        $admin = $this->actingAsAdmin();
        $this->putJson('/api/admin/homepage', ['action' => 'draft', 'content' => $this->homepage()], $admin)->assertOk();
        $this->getJson('/api/public/content/homepage')->assertStatus(404);
        $this->getJson('/api/admin/homepage', $admin)->assertOk()->assertJsonPath('published', null)->assertJsonPath('draft.hero.title', 't');

        $this->putJson('/api/admin/homepage', ['action' => 'publish', 'content' => $this->homepage(['hero' => ['title' => 'Live']])], $admin)->assertOk();
        $this->getJson('/api/public/content/homepage')->assertOk()->assertJsonPath('hero.title', 'Live');
        $this->assertSame(2, DB::table('content_revisions')->count());
        $this->assertSame(2, (int) DB::table('content_revisions')->max('revision_number'));
    }

    public function test_unsafe_links_and_images_are_rejected(): void
    {
        $admin = $this->actingAsAdmin();
        foreach (['javascript:alert(1)', '//evil.example/x', 'http://insecure.example', 'https://user:pw@evil.example'] as $bad) {
            $this->putJson('/api/admin/homepage', ['action' => 'draft', 'content' => $this->homepage(['hero' => ['href' => $bad]])], $admin)->assertStatus(400);
        }
        $this->putJson('/api/admin/homepage', ['action' => 'draft', 'content' => $this->homepage(['hero' => ['image' => ['src' => 'data:image/png;base64,AAA']]])], $admin)->assertStatus(400);
        $this->putJson('/api/admin/homepage', ['action' => 'draft', 'content' => $this->homepage(['theme' => ['gold' => 'red']])], $admin)->assertStatus(400);
        $this->assertSame(0, DB::table('content_entries')->count());
    }

    public function test_public_history_and_site_content_hide_unpublished_items(): void
    {
        $admin = $this->actingAsAdmin();
        $this->putJson('/api/admin/history', [
            'version' => 1, 'updatedAt' => '', 'media' => [], 'videos' => [],
            'milestones' => [
                ['id' => 'a', 'year' => '2007', 'title' => 'Founded', 'kind' => 'Foundation', 'text' => 'x', 'published' => true],
                ['id' => 'b', 'year' => '2006', 'title' => 'Draft', 'kind' => 'Concert', 'text' => 'x', 'published' => false, 'editorialNote' => 'internal'],
            ],
            'founders' => [],
        ], $admin)->assertOk();
        $this->getJson('/api/public/content/history')->assertOk()->assertJsonCount(1, 'milestones')->assertJsonPath('milestones.0.id', 'a');

        $event = fn ($title, $status) => ['id' => $title, 'title' => $title, 'slug' => '', 'status' => $status, 'startAt' => '2027-03-06T18:00:00Z',
            'endAt' => '', 'venue' => 'Lagos', 'description' => '', 'programme' => '', 'image' => '', 'imageAlt' => '', 'registrationUrl' => '', 'featured' => false];
        $this->putJson('/api/admin/site-content', [
            'version' => 1, 'events' => [$event('Gala Concert', 'published'), $event('Secret Plan', 'draft')], 'news' => [], 'albums' => [],
            'contact' => ['intro' => '', 'generalEmail' => 'info@dso.test', 'telephone' => '', 'address' => '', 'enquiryNote' => '', 'socialLinks' => []],
        ], $admin)->assertOk();
        $public = $this->getJson('/api/public/content/site-content')->assertOk();
        $public->assertJsonCount(1, 'events')->assertJsonPath('events.0.slug', 'gala-concert');
    }

    public function test_media_used_on_a_published_page_becomes_public(): void
    {
        $admin = $this->actingAsAdmin();
        \Illuminate\Support\Facades\Storage::fake('media');
        \Illuminate\Support\Facades\Storage::disk('media')->put('media/1-hero.png', "\x89PNG\r\n\x1A\nrest");
        $content = $this->homepage(['hero' => ['image' => ['src' => '/api/media/media/1-hero.png']]]);

        $this->putJson('/api/admin/homepage', ['action' => 'draft', 'content' => $content], $admin)->assertOk();
        $this->get('/api/media/media/1-hero.png')->assertStatus(404);
        $this->get('/api/media/media/1-hero.png', $admin)->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $this->putJson('/api/admin/homepage', ['action' => 'publish', 'content' => $content], $admin)->assertOk();
        $this->get('/api/media/media/1-hero.png')->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertSame(1, DB::table('media_assets')->count());
    }
}
