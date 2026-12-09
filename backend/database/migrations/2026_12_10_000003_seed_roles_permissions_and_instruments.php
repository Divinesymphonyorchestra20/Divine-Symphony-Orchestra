<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reference data every environment needs: roles, permissions and the instrument registry.
 * Matches PostgreSQL migrations 0000–0002. Idempotent (insertOrIgnore on unique keys).
 */
return new class extends Migration
{
    private const ROLES = [
        'owner' => ['Owner / Super Admin', 'Full access to DSO website administration and configuration.'],
        'editor' => ['Editor', 'Creates and edits drafts and manages assigned media.'],
        'publisher' => ['Publisher', 'Reviews and publishes approved content.'],
    ];

    private const PERMISSIONS = [
        'users.manage' => 'Create, disable and assign administrator accounts and roles.',
        'settings.manage' => 'Manage approved site-wide settings.',
        'content.read_drafts' => 'Read unpublished content and previews.',
        'content.create' => 'Create content records.',
        'content.edit' => 'Edit content drafts.',
        'content.submit_review' => 'Submit content for review.',
        'content.publish' => 'Publish approved content revisions.',
        'content.unpublish' => 'Remove content from public publication.',
        'content.restore_revision' => 'Restore an earlier content revision.',
        'media.upload' => 'Upload approved media files.',
        'media.edit' => 'Edit media metadata and placement.',
        'media.publish' => 'Publish media assets.',
        'media.archive' => 'Archive media assets.',
    ];

    private const ROLE_PERMISSIONS = [
        'editor' => ['content.read_drafts', 'content.create', 'content.edit', 'content.submit_review', 'media.upload', 'media.edit'],
        'publisher' => ['content.read_drafts', 'content.submit_review', 'content.publish', 'content.unpublish', 'media.publish'],
    ];

    private const INSTRUMENT_GROUPS = [
        ['Violins', 'violins'], ['Violas', 'violas'], ['Cellos', 'cellos'], ['Woodwinds', 'woodwinds'],
        ['Brass', 'brass'], ['Percussion', 'percussion'], ['Harp', 'harp'],
    ];

    private const INSTRUMENTS = [
        ['violins', 'Violin', 'violin', 0], ['harp', 'Harp', 'harp', 0], ['violas', 'Viola', 'viola', 0],
        ['cellos', 'Cello', 'cello', 0], ['woodwinds', 'Clarinet', 'clarinet', 0], ['woodwinds', 'Flute', 'flute', 1],
        ['woodwinds', 'Oboe', 'oboe', 2], ['woodwinds', 'Bassoon', 'bassoon', 3], ['brass', 'Trumpet', 'trumpet', 0],
        ['brass', 'Trombone', 'trombone', 1], ['brass', 'Euphonium', 'euphonium', 2], ['percussion', 'Percussion', 'percussion', 0],
    ];

    public function up(): void
    {
        $now = now();
        foreach (self::ROLES as $key => [$name, $description]) {
            DB::table('roles')->insertOrIgnore(['id' => (string) Str::uuid(), 'key' => $key, 'name' => $name, 'description' => $description, 'created_at' => $now]);
        }
        foreach (self::PERMISSIONS as $key => $description) {
            [$resource, $action] = explode('.', $key, 2);
            DB::table('permissions')->insertOrIgnore(['id' => (string) Str::uuid(), 'key' => $key, 'resource' => $resource, 'action' => $action, 'description' => $description]);
        }
        $roles = DB::table('roles')->pluck('id', 'key');
        $permissions = DB::table('permissions')->pluck('id', 'key');
        $grants = ['owner' => array_keys(self::PERMISSIONS)] + self::ROLE_PERMISSIONS;
        foreach ($grants as $role => $keys) {
            foreach ($keys as $key) {
                DB::table('role_permissions')->insertOrIgnore(['role_id' => $roles[$role], 'permission_id' => $permissions[$key]]);
            }
        }

        foreach (self::INSTRUMENT_GROUPS as $order => [$name, $slug]) {
            DB::table('people_instrument_groups')->insertOrIgnore([
                'id' => (string) Str::uuid(), 'name' => $name, 'slug' => $slug, 'display_order' => $order,
                'active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $groups = DB::table('people_instrument_groups')->pluck('id', 'slug');
        foreach (self::INSTRUMENTS as [$group, $name, $slug, $order]) {
            DB::table('people_instruments')->insertOrIgnore([
                'id' => (string) Str::uuid(), 'group_id' => $groups[$group], 'name' => $name, 'slug' => $slug,
                'display_order' => $order, 'active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // Reference data is removed with its tables by the earlier migrations' down().
    }
};
