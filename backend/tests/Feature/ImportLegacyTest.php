<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ImportLegacyTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private string $dir;

    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        // Run inside the test's own transaction so nothing outlives the test.
        config(['dso.import_connection' => 'mysql']);
        Storage::fake('media');
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dso-import-'.Str::uuid();
        $this->ids = array_map(fn () => (string) Str::uuid(), array_flip(['role', 'user', 'entry', 'revision', 'app', 'asset', 'group', 'instrument', 'musician']));
        $this->writeExport();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function writeExport(array $override = []): void
    {
        $id = $this->ids;
        $at = '2026-06-01T10:00:00.000Z';
        $homepage = fn (string $title) => ['version' => 1, 'updatedAt' => $at, 'draft' => ['hero' => ['title' => $title]], 'published' => ['hero' => ['title' => $title]]];
        $tables = [
            'roles' => [['id' => $id['role'], 'key' => 'owner', 'name' => 'Owner', 'description' => null, 'created_at' => $at]],
            'admin_users' => [[
                'id' => $id['user'], 'email' => 'owner@example.org', 'full_name' => 'Old Owner', 'password_hash' => 'scrypt$16384$8$1$c2FsdA$aGFzaA',
                'status' => 'active', 'last_login_at' => $at, 'failed_login_count' => 0, 'locked_until' => null,
                'password_changed_at' => $at, 'created_at' => $at, 'updated_at' => $at,
            ]],
            'user_roles' => [['user_id' => $id['user'], 'role_id' => $id['role'], 'assigned_by' => null, 'assigned_at' => $at]],
            'media_assets' => [[
                'id' => $id['asset'], 'blob_path' => 'media/db.png', 'original_filename' => 'db.png', 'content_type' => 'image/png',
                'byte_size' => 70, 'width' => null, 'height' => null, 'alt_text' => 'Database photo', 'caption' => '', 'credit' => '',
                'permission_status' => 'approved', 'permission_notes' => '', 'status' => 'published', 'uploaded_by' => $id['user'],
                'created_at' => $at, 'updated_at' => $at,
            ]],
            'content_entries' => [
                [
                    'id' => $id['entry'], 'content_type' => 'homepage', 'slug' => 'homepage', 'title' => 'DSO Homepage', 'status' => 'published',
                    'payload' => $homepage('From database'), 'sort_order' => 0, 'published_revision_id' => $id['revision'],
                    'created_by' => $id['user'], 'updated_by' => $id['user'], 'published_at' => $at, 'created_at' => $at, 'updated_at' => $at,
                ],
                [
                    'id' => $id['app'], 'content_type' => 'orchestra_application', 'slug' => $id['app'], 'title' => 'Application', 'status' => 'submitted',
                    'payload' => ['fullName' => 'Applicant'], 'sort_order' => 0, 'published_revision_id' => null,
                    'created_by' => null, 'updated_by' => null, 'published_at' => null, 'created_at' => $at, 'updated_at' => $at,
                ],
            ],
            'content_revisions' => [[
                'id' => $id['revision'], 'content_entry_id' => $id['entry'], 'revision_number' => 3, 'payload' => $homepage('From database'),
                'title' => 'DSO Homepage', 'status' => 'published', 'change_note' => null, 'created_by' => $id['user'], 'created_at' => $at,
            ]],
            // Same slugs as the seeded registry, different ids: must be matched, not duplicated.
            'people_instrument_groups' => [['id' => $id['group'], 'name' => 'Cellos', 'slug' => 'cellos', 'display_order' => 1, 'active' => true, 'created_at' => $at, 'updated_at' => $at]],
            'people_instruments' => [['id' => $id['instrument'], 'group_id' => $id['group'], 'name' => 'Cello', 'slug' => 'cello', 'display_order' => 3, 'active' => true, 'created_at' => $at, 'updated_at' => $at]],
            'people_musicians' => [[
                'id' => $id['musician'], 'first_name' => 'Ada', 'last_name' => 'Cellist', 'display_name' => 'Ada Cellist', 'musical_role' => 'Cellist',
                'profile_slug' => 'ada-cellist', 'biography' => '', 'portrait_media_id' => $id['asset'], 'portrait_alt_text' => 'Ada', 'image_credit' => '',
                'active' => true, 'status' => 'published', 'review_required' => false, 'review_reason' => '', 'display_order' => 0,
                'created_at' => $at, 'updated_at' => $at,
            ]],
            'people_musician_instruments' => [['musician_id' => $id['musician'], 'instrument_id' => $id['instrument'], 'display_order' => 0, 'created_at' => $at]],
            'people_record_revisions' => [[
                'id' => (string) Str::uuid(), 'resource' => 'instruments', 'record_id' => $id['instrument'], 'revision_number' => 1,
                'snapshot' => ['name' => 'Cello'], 'status' => null, 'created_by' => null, 'created_at' => $at,
            ]],
            'audit_events' => [['id' => (string) Str::uuid(), 'actor_user_id' => $id['user'], 'action' => 'content.published', 'resource_type' => 'homepage', 'resource_id' => 'homepage', 'metadata' => ['revisionNumber' => 3], 'created_at' => $at]],
        ];
        $blobs = [
            'media/db.png' => base64_decode(self::PNG),
            'media/hist.png' => base64_decode(self::PNG),
            'media/patron.png' => base64_decode(self::PNG),
            'cms/homepage-content.json' => json_encode($homepage('Stale blob copy')),
            'cms/history-content.json' => json_encode(['version' => 1, 'updatedAt' => $at, 'milestones' => [], 'founders' => [], 'videos' => [],
                'media' => [['id' => 'm1', 'page' => 'gallery', 'collection' => 'archive', 'pathname' => 'media/hist.png', 'alt' => '', 'caption' => '', 'credit' => '', 'published' => true]]]),
            'cms/patron-profile-content.json' => json_encode(['version' => 1, 'updatedAt' => $at,
                'draft' => ['portrait' => ['pathname' => 'media/patron.png', 'alt' => 'Patron', 'caption' => '', 'credit' => '', 'published' => true]],
                'published' => ['portrait' => ['pathname' => 'media/patron.png', 'alt' => 'Patron', 'caption' => '', 'credit' => '', 'published' => true]]]),
            'cms/media-library.json' => json_encode([['id' => (string) Str::uuid(), 'blob_path' => 'media/hist.png', 'original_filename' => 'Choir 1998.png', 'content_type' => 'image/png',
                'byte_size' => 70, 'alt_text' => 'Choir in 1998', 'caption' => 'Archive', 'credit' => 'DSO', 'permission_status' => 'approved', 'permission_notes' => '',
                'status' => 'published', 'created_at' => $at]]),
        ];
        $tables = array_merge($tables, $override['tables'] ?? []);
        $blobs = array_merge($blobs, $override['blobs'] ?? []);

        File::ensureDirectoryExists($this->dir);
        $manifest = ['format' => 'dso-legacy-export/1', 'exportedAt' => $at, 'tables' => [], 'blobs' => [], 'warnings' => []];
        foreach ($blobs as $path => $bytes) {
            $file = $this->dir.'/blobs/'.$path;
            File::ensureDirectoryExists(dirname($file));
            file_put_contents($file, $bytes);
            $manifest['blobs'][] = ['pathname' => $path, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'contentType' => str_ends_with($path, '.png') ? 'image/png' : 'application/json'];
        }
        $manifest['blobs'] = array_merge($manifest['blobs'], $override['manifestBlobs'] ?? []);
        file_put_contents($this->dir.'/database.json', json_encode(['tables' => $tables]));
        file_put_contents($this->dir.'/manifest.json', json_encode($manifest));
    }

    public function test_imports_database_blob_documents_and_media(): void
    {
        $this->artisan('dso:import-legacy', ['path' => $this->dir])
            ->expectsOutputToContain('Import complete.')
            ->expectsOutputToContain('kept the database version')
            ->assertSuccessful();

        // Accounts are kept as they were; roles are matched by key.
        $user = DB::table('admin_users')->where('id', $this->ids['user'])->first();
        $this->assertSame('scrypt$16384$8$1$c2FsdA$aGFzaA', $user->password_hash);
        $this->assertSame(DB::table('roles')->where('key', 'owner')->value('id'), DB::table('user_roles')->where('user_id', $user->id)->value('role_id'));

        // The database copy of a document wins over a stale Blob copy, and the published revision pointer survives.
        $entry = DB::table('content_entries')->where('content_type', 'homepage')->first();
        $this->assertSame('From database', json_decode($entry->payload, true)['published']['hero']['title']);
        $this->assertSame($this->ids['revision'], $entry->published_revision_id);
        $this->assertSame('2026-06-01 10:00:00', (string) $entry->created_at);
        $this->assertTrue(DB::table('content_entries')->where('content_type', 'orchestra_application')->exists());

        // Blob-only documents become published entries with a first revision.
        foreach (['patron_profile', 'history'] as $type) {
            $doc = DB::table('content_entries')->where('content_type', $type)->first();
            $this->assertSame('published', $doc->status);
            $this->assertSame(1, (int) DB::table('content_revisions')->where('content_entry_id', $doc->id)->max('revision_number'));
        }

        // The seeded instrument registry is reused; references are remapped to it.
        $this->assertSame(1, DB::table('people_instruments')->where('slug', 'cello')->count());
        $cello = DB::table('people_instruments')->where('slug', 'cello')->value('id');
        $this->assertSame($cello, DB::table('people_musician_instruments')->where('musician_id', $this->ids['musician'])->value('instrument_id'));
        $this->assertSame($cello, DB::table('people_record_revisions')->where('resource', 'instruments')->value('record_id'));

        // Files are copied, Blob-only media is catalogued from the old media list, and published uses are public.
        foreach (['media/db.png', 'media/hist.png', 'media/patron.png'] as $path) {
            Storage::disk('media')->assertExists($path);
        }
        $this->assertSame('Choir in 1998', DB::table('media_assets')->where('blob_path', 'media/hist.png')->value('alt_text'));
        $this->get('/api/media/media/hist.png')->assertOk();
        $this->get('/api/media/media/patron.png')->assertOk();
        $this->get('/api/media/media/db.png')->assertOk(); // used by a published musician
        $this->get('/api/public/content/patron-profile')->assertOk();

        $this->assertTrue(DB::table('audit_events')->where('action', 'legacy.imported')->exists());
        $this->assertTrue(DB::table('audit_events')->where('action', 'content.published')->where('actor_user_id', $this->ids['user'])->exists());
    }

    public function test_a_seeded_name_reused_by_a_new_instrument_does_not_collide(): void
    {
        // The old site renamed the seeded "Violin" to "Violin I" and added a new "Violin" (listed first).
        $at = '2026-06-01T10:00:00.000Z';
        $group = (string) Str::uuid();
        [$general, $first] = [(string) Str::uuid(), (string) Str::uuid()];
        $this->writeExport(['tables' => [
            'people_instrument_groups' => [['id' => $group, 'name' => 'Violins', 'slug' => 'violins', 'display_order' => 0, 'active' => true, 'created_at' => $at, 'updated_at' => $at]],
            'people_instruments' => [
                ['id' => $general, 'group_id' => $group, 'name' => 'Violin', 'slug' => 'violin-general', 'display_order' => 0, 'active' => true, 'created_at' => $at, 'updated_at' => $at],
                ['id' => $first, 'group_id' => $group, 'name' => 'Violin I', 'slug' => 'violin', 'display_order' => 1, 'active' => true, 'created_at' => $at, 'updated_at' => $at],
            ],
            'people_musician_instruments' => [], 'people_record_revisions' => [],
        ]]);

        $this->artisan('dso:import-legacy', ['path' => $this->dir])->assertSuccessful();

        $violins = DB::table('people_instruments')->whereIn('slug', ['violin', 'violin-general'])->orderBy('slug')->pluck('name', 'slug')->all();
        $this->assertSame(['violin' => 'Violin I', 'violin-general' => 'Violin'], $violins);
        $this->assertSame(0, DB::table('people_instruments')->where('name', 'like', '~import%')->count());
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->artisan('dso:import-legacy', ['path' => $this->dir, '--dry-run' => true])
            ->expectsOutputToContain('Dry run complete')
            ->assertSuccessful();

        $this->assertFalse(DB::table('admin_users')->exists());
        $this->assertFalse(DB::table('content_entries')->exists());
        $this->assertFalse(DB::table('audit_events')->where('action', 'legacy.imported')->exists());
        $this->assertSame([], Storage::disk('media')->allFiles());
    }

    public function test_refuses_a_tampered_export_before_writing(): void
    {
        file_put_contents($this->dir.'/blobs/media/hist.png', 'changed');

        $this->artisan('dso:import-legacy', ['path' => $this->dir])
            ->expectsOutputToContain('does not match its checksum')
            ->assertFailed();
        $this->assertFalse(DB::table('admin_users')->exists());
        $this->assertSame([], Storage::disk('media')->allFiles());
    }

    public function test_refuses_paths_outside_the_export(): void
    {
        File::deleteDirectory($this->dir);
        $this->writeExport(['manifestBlobs' => [['pathname' => 'media/../../.env', 'size' => 1, 'sha256' => 'x']]]);

        $this->artisan('dso:import-legacy', ['path' => $this->dir])
            ->expectsOutputToContain('unexpected Blob path')
            ->assertFailed();
    }

    public function test_refuses_a_database_that_already_has_data_and_removes_copied_files(): void
    {
        $this->makeAdmin();

        $this->artisan('dso:import-legacy', ['path' => $this->dir])
            ->expectsOutputToContain('already has data in admin_users')
            ->assertFailed();
        $this->assertSame(1, DB::table('admin_users')->count());
        $this->assertSame([], Storage::disk('media')->allFiles());
    }

    public function test_replace_is_refused_outside_local(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('dso:import-legacy', ['path' => $this->dir, '--replace' => true])
            ->expectsOutputToContain('only allowed with APP_ENV=local')
            ->assertFailed();
    }
}
