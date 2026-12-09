<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PeopleAndMediaTest extends TestCase
{
    use RefreshDatabase;

    private function musician(array $overrides = []): array
    {
        return $overrides + [
            'firstName' => 'Ada', 'lastName' => 'Bello', 'displayName' => 'Ada Bello', 'profileSlug' => '', 'musicalRole' => 'Violin',
            'biography' => '', 'portraitMediaId' => null, 'portraitAltText' => '', 'imageCredit' => '', 'active' => true,
            'status' => 'draft', 'reviewRequired' => false, 'reviewReason' => '', 'displayOrder' => 0,
            'instrumentIds' => [DB::table('people_instruments')->where('slug', 'violin')->value('id')],
        ];
    }

    public function test_musician_lifecycle_with_review_and_revisions(): void
    {
        $admin = $this->actingAsAdmin();
        $id = $this->postJson('/api/admin/people/musicians', $this->musician(['reviewRequired' => true, 'reviewReason' => 'Check name']), $admin)
            ->assertOk()->json('id');
        $this->assertSame('ada-bello', DB::table('people_musicians')->where('id', $id)->value('profile_slug'));

        // Cannot publish while review is required.
        $this->patchJson("/api/admin/people/musicians?id=$id", $this->musician(['status' => 'published', 'reviewRequired' => true, 'reviewReason' => 'x']), $admin)->assertStatus(409);
        $this->getJson('/api/public/people/musicians')->assertJsonCount(0, 'items');

        // Publishing in the same save that clears the review flag is refused too: clear it as a draft first.
        $this->patchJson("/api/admin/people/musicians?id=$id", $this->musician(['status' => 'published']), $admin)->assertStatus(409);
        $this->patchJson("/api/admin/people/musicians?id=$id", $this->musician(), $admin)->assertOk();
        $this->patchJson("/api/admin/people/musicians?id=$id", $this->musician(['status' => 'published']), $admin)->assertOk();
        $this->getJson('/api/public/people/musicians')->assertJsonCount(1, 'items')->assertJsonMissingPath('items.0.reviewReason');
        $this->getJson('/api/public/people/musicians/ada-bello')->assertOk()->assertJsonPath('instruments.0.slug', 'violin');

        $preview = $this->getJson("/api/admin/people/preview?resource=musicians&id=$id", $admin)->assertOk();
        $this->assertSame([3, 2, 1], array_column($preview->json('revisions'), 'revisionNumber'));
        $this->assertSame(3, DB::table('audit_events')->where('resource_type', 'people_musician')->count());
    }

    public function test_leadership_needs_a_published_musician_and_editor_cannot_publish(): void
    {
        $owner = $this->actingAsAdmin();
        $musician = $this->postJson('/api/admin/people/musicians', $this->musician(), $owner)->json('id');
        $assignment = ['musicianId' => $musician, 'title' => 'Concertmaster', 'musicalRole' => '', 'description' => '', 'active' => true,
            'status' => 'published', 'reviewRequired' => false, 'reviewReason' => '', 'displayOrder' => 0];
        $this->postJson('/api/admin/people/leadership', $assignment, $owner)->assertStatus(409);
        $this->postJson('/api/admin/people/leadership', ['status' => 'draft'] + $assignment, $this->actingAsAdmin('editor'))->assertOk();
        $this->postJson('/api/admin/people/leadership', $assignment, $this->actingAsAdmin('editor'))->assertStatus(403);
        $this->postJson('/api/admin/people/musicians', $this->musician(['profileSlug' => 'ada-bello']), $owner)->assertStatus(409);
    }

    public function test_upload_checks_file_contents_and_keeps_new_media_private(): void
    {
        Storage::fake('media');
        $admin = $this->actingAsAdmin();
        $fake = UploadedFile::fake()->createWithContent('photo.png', '<?php echo "not an image"; ?>');
        $this->post('/api/admin/media', ['file' => $fake], $admin + ['Content-Length' => '2000'])->assertStatus(415);

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $upload = $this->post('/api/admin/media', ['file' => UploadedFile::fake()->createWithContent('../../evil name.jpg', $png), 'altText' => 'Dot'],
            $admin + ['Content-Length' => '2000'])->assertOk();
        $path = $upload->json('pathname');
        $this->assertMatchesRegularExpression('#^media/\d+-evil-name-[a-z0-9]{12}\.png$#', $path);
        $this->assertSame('image/png', $upload->json('contentType'));
        Storage::disk('media')->assertExists($path);

        $this->get("/api/media/$path")->assertStatus(404);
        $this->get("/api/media/$path", $admin)->assertOk();
        $this->get('/api/media/media/../.env')->assertStatus(404);
        $this->get('/api/media/media/%2e%2e/%2e%2e/.env')->assertStatus(404);

        // Publishing needs permission recorded; archiving is refused while a published page uses the file.
        $id = $upload->json('id');
        $meta = ['id' => $id, 'altText' => 'Dot', 'caption' => '', 'credit' => ''];
        $this->putJson('/api/admin/media-library', $meta + ['status' => 'published'], $admin)->assertStatus(400);
        $this->putJson('/api/admin/media-library', $meta + ['status' => 'published', 'permissionStatus' => 'approved'], $admin)->assertOk();
        $this->deleteJson('/api/admin/media-library', ['id' => $id], $admin)->assertStatus(409);
        Storage::disk('media')->assertExists($path);
    }

    public function test_application_form_validation_honeypot_and_rate_limit(): void
    {
        $form = ['fullName' => 'Tola Ade', 'email' => 'Tola@Example.com', 'telephone' => '0800', 'location' => 'Lagos', 'instrument' => 'Cello',
            'experienceLevel' => 'Intermediate', 'performanceExperience' => 'Church orchestra', 'availability' => 'Weekends',
            'motivation' => 'Serve through music', 'portfolioUrl' => '', 'consent' => true];
        $this->postJson('/api/orchestra-interest', ['consent' => false] + $form)->assertStatus(400);
        $this->postJson('/api/orchestra-interest', ['portfolioUrl' => 'javascript:alert(1)'] + $form)->assertStatus(400);
        $this->postJson('/api/orchestra-interest', ['website' => 'spam.example'] + $form)->assertStatus(201);
        $this->postJson('/api/orchestra-interest', $form)->assertStatus(201);
        $this->assertSame(1, DB::table('content_entries')->where('content_type', 'orchestra_application')->count());
        $this->assertSame('tola@example.com', json_decode(DB::table('content_entries')->value('payload'), true)['email']);
        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/orchestra-interest', $form);
        }
        $this->postJson('/api/orchestra-interest', $form)->assertStatus(429);

        $admin = $this->actingAsAdmin();
        $id = $this->getJson('/api/admin/orchestra-applications', $admin)->assertOk()->json('applications.0.id');
        $this->patchJson('/api/admin/orchestra-applications', ['id' => $id, 'status' => 'contacted'], $admin)->assertOk();
        $this->patchJson('/api/admin/orchestra-applications', ['id' => $id, 'status' => 'deleted'], $admin)->assertStatus(400);
    }
}
