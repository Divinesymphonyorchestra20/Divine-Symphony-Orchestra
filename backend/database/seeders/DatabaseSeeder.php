<?php

namespace Database\Seeders;

use App\Auth\Passwords;
use App\People\PeopleService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Local development data only: an Owner test account and the first-stage People roster (all drafts).
 * Refuses to run outside APP_ENV=local so it can never touch a real database.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local')) {
            throw new RuntimeException('The development seeder only runs with APP_ENV=local.');
        }
        $ownerId = $this->owner();
        $this->peopleRoster($ownerId);
    }

    private function owner(): string
    {
        $email = 'owner@dso.test';
        $password = (string) env('DSO_LOCAL_OWNER_PASSWORD', '');
        if (strlen($password) < Passwords::MIN_LENGTH) {
            throw new RuntimeException('Set DSO_LOCAL_OWNER_PASSWORD (12+ characters) in backend/.env first.');
        }
        $existing = DB::table('admin_users')->where('email', $email)->value('id');
        $id = $existing ?: (string) Str::uuid();
        DB::table('admin_users')->updateOrInsert(['email' => $email], [
            'id' => $id, 'full_name' => 'Local Owner (test)', 'password_hash' => Passwords::hash($password), 'status' => 'active',
            'failed_login_count' => 0, 'locked_until' => null, 'password_changed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $role = DB::table('roles')->where('key', 'owner')->value('id');
        DB::table('user_roles')->insertOrIgnore(['user_id' => $id, 'role_id' => $role, 'assigned_at' => now()]);
        $this->command?->info("Local Owner account: $email (password is DSO_LOCAL_OWNER_PASSWORD in backend/.env)");

        return $id;
    }

    private function peopleRoster(string $actorId): void
    {
        if (DB::table('people_musicians')->exists()) {
            $this->command?->info('People records already exist; roster import skipped.');

            return;
        }
        $file = base_path('../db/seeds/people-first-stage-review.json');
        if (! is_file($file)) {
            $this->command?->warn('People roster file not found; skipped.');

            return;
        }
        $roster = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        $instruments = DB::table('people_instruments')->pluck('id', 'slug');
        $order = 0;
        foreach ([...$roster['musicians'], ...$roster['reviewRequiredMusicians']] as $m) {
            PeopleService::save('musicians', null, [
                'firstName' => $m['firstName'], 'lastName' => $m['lastName'] ?? '', 'displayName' => $m['displayName'],
                'profileSlug' => $m['profileSlug'], 'musicalRole' => $m['musicalRole'] ?? '', 'biography' => $m['biography'] ?? '',
                'portraitMediaId' => null, 'portraitAltText' => '', 'imageCredit' => '', 'active' => (bool) ($m['active'] ?? true),
                'status' => 'draft', 'reviewRequired' => (bool) ($m['reviewRequired'] ?? false), 'reviewReason' => $m['reviewReason'] ?? '',
                'displayOrder' => $order++,
                'instrumentIds' => array_values(array_filter(array_map(fn ($slug) => $instruments[$slug] ?? null, $m['instrumentSlugs'] ?? []))),
            ], $actorId);
        }
        $musicians = DB::table('people_musicians')->pluck('id', 'profile_slug');
        foreach ($roster['leadershipAssignments'] as $index => $l) {
            PeopleService::save('leadership', null, [
                'musicianId' => $musicians[$l['musicianProfileSlug']], 'title' => $l['title'], 'musicalRole' => $l['musicalRole'] ?? '',
                'description' => $l['description'] ?? '', 'active' => (bool) ($l['active'] ?? true), 'status' => 'draft',
                'reviewRequired' => (bool) ($l['reviewRequired'] ?? false), 'reviewReason' => $l['reviewReason'] ?? '', 'displayOrder' => $index,
            ], $actorId);
        }
        foreach ($roster['alumni'] as $index => $a) {
            PeopleService::save('alumni', null, [
                'name' => $a['name'], 'formerLeadershipResponsibility' => $a['formerLeadershipResponsibility'] ?? '',
                'instrument' => $a['instrument'] ?? '', 'biography' => $a['biography'] ?? '', 'portraitMediaId' => null,
                'portraitAltText' => '', 'imageCredit' => $a['imageCredit'] ?? '', 'profileLink' => $a['profileLink'] ?? '',
                'status' => 'draft', 'displayOrder' => $index,
            ], $actorId);
        }
        $this->command?->info('Imported the first-stage People roster (all records are drafts).');
    }
}
