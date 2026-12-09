<?php

namespace App\People;

use App\Support\ApiException;
use App\Support\Audit;
use App\Support\Slug;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * People CMS: instrument registry, musicians, leadership assignments, alumni and contributors.
 * Ported from lib/people-cms.ts with the same rules, revision history and audit events.
 */
final class PeopleService
{
    public const RESOURCES = ['musicians', 'instrument-groups', 'instruments', 'leadership', 'alumni', 'contributors'];
    private const STATUSES = ['draft', 'published', 'unpublished', 'archived'];
    private const TABLES = [
        'musicians' => 'people_musicians',
        'instrument-groups' => 'people_instrument_groups',
        'instruments' => 'people_instruments',
        'leadership' => 'people_leadership_assignments',
        'alumni' => 'people_alumni',
        'contributors' => 'people_contributors',
    ];
    private const MEDIA_OK = ['approved', 'not_required'];

    // ---- input checks --------------------------------------------------------------------------

    private static function text(mixed $value, string $label, int $max, bool $required = false): string
    {
        if (! is_string($value) || mb_strlen($value) > $max || ($required && trim($value) === '')) {
            throw new ApiException("$label must be ".($required ? 'provided and ' : '')."no more than $max characters.");
        }

        return trim($value);
    }

    private static function order(mixed $value): int
    {
        if (! is_int($value) || $value < 0 || $value > 100000) {
            throw new ApiException('Display order must be a non-negative whole number.');
        }

        return $value;
    }

    private static function bool(mixed $value, string $message): bool
    {
        if (! is_bool($value)) {
            throw new ApiException($message);
        }

        return $value;
    }

    private static function status(mixed $value): string
    {
        if (! in_array($value, self::STATUSES, true)) {
            throw new ApiException('Choose Draft, Published, Unpublished or Archived.');
        }

        return $value;
    }

    private static function link(mixed $value, string $label): string
    {
        $link = self::text($value, $label, 2048);
        if ($link === '' || (str_starts_with($link, '/') && ! str_starts_with($link, '//'))) {
            return $link;
        }
        $parts = parse_url($link);
        if (is_array($parts) && strtolower($parts['scheme'] ?? '') === 'https' && ! empty($parts['host']) && ! preg_match('/\s/', $link)) {
            return $link;
        }
        throw new ApiException("$label must be a secure https URL or a local path.");
    }

    private static function optionalUuid(mixed $value, string $label): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_string($value) || ! Str::isUuid($value)) {
            throw new ApiException("$label is invalid.");
        }

        return strtolower($value);
    }

    /** @return list<string> */
    private static function instrumentIds(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) > 30) {
            throw new ApiException('Select valid instruments.');
        }
        foreach ($value as $id) {
            if (! is_string($id) || ! Str::isUuid($id)) {
                throw new ApiException('Select valid instruments.');
            }
        }
        $ids = array_map('strtolower', $value);
        if (count(array_unique($ids)) !== count($ids)) {
            throw new ApiException('An instrument can only be assigned once to a musician.');
        }

        return $ids;
    }

    private static function requireAltText(string $status, ?string $mediaId, string $alt): void
    {
        if ($status === 'published' && $mediaId && trim($alt) === '') {
            throw new ApiException('Add alternative text before publishing a portrait.');
        }
    }

    private static function checkMedia(?string $mediaId, bool $requireApproval): void
    {
        if (! $mediaId) {
            return;
        }
        $asset = DB::table('media_assets')->where('id', $mediaId)->sharedLock()->first(['status', 'permission_status']);
        if (! $asset) {
            throw new ApiException('The selected media asset does not exist.');
        }
        if ($requireApproval && ($asset->status !== 'published' || ! in_array($asset->permission_status, self::MEDIA_OK, true))) {
            throw new ApiException('Portraits and logos must be published and have approved image permission before the People record can be published.', 409);
        }
    }

    /** @return array{required: bool, reason: string} */
    private static function reviewState(string $resource, ?string $id, array $input, string $nextStatus): array
    {
        $current = $id ? DB::table(self::TABLES[$resource])->where('id', $id)->lockForUpdate()->first(['review_required', 'review_reason']) : null;
        if ($id && ! $current) {
            throw new ApiException('The record could not be found.', 404);
        }
        $required = array_key_exists('reviewRequired', $input)
            ? self::bool($input['reviewRequired'], 'Choose whether the record requires review.')
            : (bool) ($current->review_required ?? false);
        $reason = array_key_exists('reviewReason', $input)
            ? self::text($input['reviewReason'], 'Review reason', 2000)
            : (string) ($current->review_reason ?? '');
        if ($required && trim($reason) === '') {
            throw new ApiException('Add a reason when review is required.');
        }
        if ($nextStatus === 'published' && ($required || ($current->review_required ?? false))) {
            throw new ApiException('This record requires review. Save it as a draft and clear the review requirement before publishing.', 409);
        }

        return ['required' => $required, 'reason' => $reason];
    }

    // ---- revisions and audit -------------------------------------------------------------------

    private static function appendRevision(string $resource, string $recordId, ?string $actorId): void
    {
        $row = DB::table(self::TABLES[$resource])->where('id', $recordId)->lockForUpdate()->first();
        if (! $row) {
            throw new ApiException('The saved record could not be loaded for revision history.', 500);
        }
        $snapshot = (array) $row;
        foreach (['active', 'review_required'] as $flag) {
            if (array_key_exists($flag, $snapshot)) {
                $snapshot[$flag] = (bool) $snapshot[$flag];
            }
        }
        if ($resource === 'musicians') {
            $snapshot['instrumentAssignments'] = DB::table('people_musician_instruments')->where('musician_id', $recordId)
                ->orderBy('display_order')->orderBy('instrument_id')->get(['instrument_id', 'display_order'])
                ->map(fn ($a) => ['instrumentId' => $a->instrument_id, 'displayOrder' => (int) $a->display_order])->all();
        }
        $next = (int) DB::table('people_record_revisions')->where('resource', $resource)->where('record_id', $recordId)->max('revision_number') + 1;
        DB::table('people_record_revisions')->insert([
            'id' => (string) Str::uuid(), 'resource' => $resource, 'record_id' => $recordId, 'revision_number' => $next,
            'snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'status' => $snapshot['status'] ?? null, 'created_by' => $actorId, 'created_at' => now(),
        ]);
    }

    /** Records the state before the first change, so every edit can be compared with what it replaced. */
    private static function ensureBaseline(string $resource, string $recordId, ?string $actorId): void
    {
        if (! DB::table(self::TABLES[$resource])->where('id', $recordId)->lockForUpdate()->exists()) {
            throw new ApiException('The record could not be found.', 404);
        }
        if (! DB::table('people_record_revisions')->where('resource', $resource)->where('record_id', $recordId)->exists()) {
            self::appendRevision($resource, $recordId, $actorId);
        }
    }

    private static function audit(?string $actorId, string $action, string $resource, string $id, ?string $status = null): void
    {
        Audit::record($action, "people_$resource", $id, $status ? ['status' => $status] : [], $actorId);
    }

    public static function revisions(string $resource, string $recordId): array
    {
        if (! Str::isUuid($recordId)) {
            throw new ApiException('The record ID is invalid.');
        }

        return DB::table('people_record_revisions')->where('resource', $resource)->where('record_id', $recordId)
            ->orderByDesc('revision_number')->get()
            ->map(fn ($r) => [
                'id' => $r->id, 'revisionNumber' => (int) $r->revision_number,
                'snapshot' => json_decode($r->snapshot, true), 'status' => $r->status, 'createdAt' => (string) $r->created_at,
            ])->all();
    }

    // ---- listing -------------------------------------------------------------------------------

    private static function mediaPaths(bool $publicOnly): Collection
    {
        return DB::table('media_assets')
            ->when($publicOnly, fn ($q) => $q->where('status', 'published')->whereIn('permission_status', self::MEDIA_OK))
            ->pluck('blob_path', 'id');
    }

    public static function list(string $resource, bool $publicOnly = false): array
    {
        return match ($resource) {
            'instrument-groups' => DB::table('people_instrument_groups')->when($publicOnly, fn ($q) => $q->where('active', true))
                ->orderBy('display_order')->orderBy('name')->get()
                ->map(fn ($g) => ['id' => $g->id, 'name' => $g->name, 'slug' => $g->slug, 'displayOrder' => (int) $g->display_order, 'active' => (bool) $g->active])->all(),
            'instruments' => DB::table('people_instruments as i')->join('people_instrument_groups as g', 'g.id', '=', 'i.group_id')
                ->when($publicOnly, fn ($q) => $q->where('i.active', true)->where('g.active', true))
                ->orderBy('g.display_order')->orderBy('i.display_order')->orderBy('i.name')
                ->get(['i.*', 'g.name as group_name', 'g.slug as group_slug'])
                ->map(fn ($i) => [
                    'id' => $i->id, 'groupId' => $i->group_id, 'groupName' => $i->group_name, 'groupSlug' => $i->group_slug,
                    'name' => $i->name, 'slug' => $i->slug, 'displayOrder' => (int) $i->display_order, 'active' => (bool) $i->active,
                ])->all(),
            'musicians' => self::listMusicians($publicOnly),
            'leadership' => self::listLeadership($publicOnly),
            'alumni' => self::listAlumni($publicOnly),
            'contributors' => self::listContributors($publicOnly),
            default => throw new ApiException('Unknown People resource.', 404),
        };
    }

    private static function instrumentsByMusician(bool $publicOnly): Collection
    {
        return DB::table('people_musician_instruments as mi')
            ->join('people_instruments as i', 'i.id', '=', 'mi.instrument_id')
            ->join('people_instrument_groups as g', 'g.id', '=', 'i.group_id')
            ->when($publicOnly, fn ($q) => $q->where('i.active', true)->where('g.active', true))
            ->orderBy('g.display_order')->orderBy('mi.display_order')->orderBy('i.name')
            ->get(['mi.musician_id', 'mi.display_order', 'i.id', 'i.name', 'i.slug', 'g.id as group_id', 'g.name as group_name', 'g.slug as group_slug', 'g.display_order as group_order'])
            ->groupBy('musician_id')
            ->map(fn ($rows) => $rows->map(fn ($r) => [
                'id' => $r->id, 'name' => $r->name, 'slug' => $r->slug, 'groupId' => $r->group_id, 'groupName' => $r->group_name,
                'groupSlug' => $r->group_slug, 'groupOrder' => (int) $r->group_order, 'displayOrder' => (int) $r->display_order,
            ])->values()->all());
    }

    private static function listMusicians(bool $publicOnly): array
    {
        $paths = self::mediaPaths($publicOnly);
        $instruments = self::instrumentsByMusician($publicOnly);
        $leadership = DB::table('people_leadership_assignments')
            ->when($publicOnly, fn ($q) => $q->where('status', 'published')->where('active', true))
            ->orderBy('display_order')->orderBy('title')->get()->groupBy('musician_id');

        return DB::table('people_musicians')
            ->when($publicOnly, fn ($q) => $q->where('status', 'published')->where('active', true))
            ->orderBy('display_order')->orderBy('first_name')->orderBy('last_name')->get()
            ->map(function ($m) use ($paths, $instruments, $leadership, $publicOnly) {
                $row = [
                    'id' => $m->id, 'firstName' => $m->first_name, 'lastName' => $m->last_name, 'displayName' => $m->display_name,
                    'musicalRole' => $m->musical_role, 'profileSlug' => $m->profile_slug, 'biography' => $m->biography,
                    'portraitMediaId' => $m->portrait_media_id, 'portraitAltText' => $m->portrait_alt_text,
                    'portraitPath' => $m->portrait_media_id ? ($paths[$m->portrait_media_id] ?? null) : null,
                    'imageCredit' => $m->image_credit, 'active' => (bool) $m->active, 'status' => $m->status,
                    'reviewRequired' => (bool) $m->review_required, 'reviewReason' => $m->review_reason,
                    'displayOrder' => (int) $m->display_order, 'createdAt' => (string) $m->created_at, 'updatedAt' => (string) $m->updated_at,
                    'instruments' => $instruments[$m->id] ?? [],
                    'leadership' => ($leadership[$m->id] ?? collect())->map(fn ($l) => [
                        'id' => $l->id, 'title' => $l->title, 'description' => $l->description, 'musicalRole' => $l->musical_role,
                        'displayOrder' => (int) $l->display_order, 'status' => $l->status,
                        'reviewRequired' => (bool) $l->review_required, 'reviewReason' => $l->review_reason,
                    ])->values()->all(),
                ];
                if ($publicOnly) {
                    unset($row['reviewReason'], $row['portraitMediaId']);
                    $row['leadership'] = array_map(fn ($l) => array_diff_key($l, ['reviewReason' => 1]), $row['leadership']);
                }

                return $row;
            })->all();
    }

    private static function listLeadership(bool $publicOnly): array
    {
        $instrumentNames = DB::table('people_musician_instruments as mi')->join('people_instruments as i', 'i.id', '=', 'mi.instrument_id')
            ->orderBy('i.name')->get(['mi.musician_id', 'i.name'])->groupBy('musician_id')
            ->map(fn ($rows) => $rows->pluck('name')->unique()->implode(', '));

        return DB::table('people_leadership_assignments as l')->join('people_musicians as m', 'm.id', '=', 'l.musician_id')
            ->when($publicOnly, fn ($q) => $q->where('l.status', 'published')->where('l.active', true)->where('m.status', 'published')->where('m.active', true))
            ->orderBy('l.display_order')->orderBy('m.first_name')->orderBy('m.last_name')
            ->get(['l.*', 'm.display_name', 'm.profile_slug'])
            ->map(fn ($l) => [
                'id' => $l->id, 'musicianId' => $l->musician_id, 'musicianName' => $l->display_name, 'profileSlug' => $l->profile_slug,
                'title' => $l->title, 'musicalRole' => $l->musical_role, 'description' => $l->description, 'active' => (bool) $l->active,
                'status' => $l->status, 'reviewRequired' => (bool) $l->review_required, 'reviewReason' => $publicOnly ? '' : $l->review_reason,
                'displayOrder' => (int) $l->display_order, 'createdAt' => (string) $l->created_at, 'updatedAt' => (string) $l->updated_at,
                'instruments' => $instrumentNames[$l->musician_id] ?? '',
            ])->all();
    }

    private static function listAlumni(bool $publicOnly): array
    {
        $paths = self::mediaPaths(true);

        return DB::table('people_alumni')->when($publicOnly, fn ($q) => $q->where('status', 'published'))
            ->orderBy('display_order')->orderBy('name')->get()
            ->map(fn ($a) => [
                'id' => $a->id, 'name' => $a->name, 'formerLeadershipResponsibility' => $a->former_leadership_responsibility,
                'instrument' => $a->instrument, 'biography' => $a->biography, 'portraitMediaId' => $a->portrait_media_id,
                'portraitAltText' => $a->portrait_alt_text, 'portraitPath' => $a->portrait_media_id ? ($paths[$a->portrait_media_id] ?? null) : null,
                'imageCredit' => $a->image_credit, 'profileLink' => $a->profile_link, 'status' => $a->status,
                'displayOrder' => (int) $a->display_order, 'createdAt' => (string) $a->created_at, 'updatedAt' => (string) $a->updated_at,
            ])->all();
    }

    private static function listContributors(bool $publicOnly): array
    {
        $paths = self::mediaPaths(true);

        return DB::table('people_contributors')->when($publicOnly, fn ($q) => $q->where('status', 'published'))
            ->orderBy('display_order')->orderBy('name')->get()
            ->map(fn ($c) => [
                'id' => $c->id, 'name' => $c->name, 'contributorType' => $c->contributor_type, 'description' => $c->description,
                'imageMediaId' => $c->image_media_id, 'imageAltText' => $c->image_alt_text,
                'imagePath' => $c->image_media_id ? ($paths[$c->image_media_id] ?? null) : null,
                'imageCredit' => $c->image_credit, 'externalLink' => $c->external_link, 'status' => $c->status,
                'displayOrder' => (int) $c->display_order, 'createdAt' => (string) $c->created_at, 'updatedAt' => (string) $c->updated_at,
            ])->all();
    }

    public static function publicLeadershipDirectory(): array
    {
        $paths = self::mediaPaths(true);
        $rows = DB::table('people_leadership_assignments as l')->join('people_musicians as m', 'm.id', '=', 'l.musician_id')
            ->where('l.active', true)->where('l.status', 'published')->where('l.review_required', false)
            ->where('m.active', true)->where('m.status', 'published')->where('m.review_required', false)
            ->orderBy('l.display_order')->orderBy('l.title')
            ->get(['l.id as assignment_id', 'l.title', 'l.musical_role', 'l.description', 'l.display_order',
                'm.id', 'm.display_name', 'm.profile_slug', 'm.biography', 'm.portrait_media_id', 'm.portrait_alt_text', 'm.image_credit', 'm.first_name', 'm.last_name']);

        return $rows->groupBy('id')->map(function ($group) use ($paths) {
            $m = $group->first();
            $path = $m->portrait_media_id ? ($paths[$m->portrait_media_id] ?? null) : null;

            return [
                'id' => $m->id, 'displayName' => $m->display_name, 'profileSlug' => $m->profile_slug, 'biography' => $m->biography,
                'portraitAltText' => $path ? $m->portrait_alt_text : '', 'portraitPath' => $path, 'imageCredit' => $path ? $m->image_credit : '',
                'assignments' => $group->map(fn ($a) => [
                    'id' => $a->assignment_id, 'title' => $a->title, 'musicalRole' => $a->musical_role,
                    'description' => $a->description, 'displayOrder' => (int) $a->display_order,
                ])->values()->all(),
                '_sort' => [$group->min('display_order'), $m->first_name, $m->last_name],
            ];
        })->sortBy([fn ($a, $b) => $a['_sort'] <=> $b['_sort']])
            ->map(fn ($e) => array_diff_key($e, ['_sort' => 1]))->values()->all();
    }

    public static function publicMusician(string $slug): ?array
    {
        if (! Slug::valid($slug)) {
            return null;
        }
        $m = DB::table('people_musicians')->where('profile_slug', $slug)->where('status', 'published')->where('active', true)->first();
        if (! $m) {
            return null;
        }
        $paths = self::mediaPaths(true);
        $path = $m->portrait_media_id ? ($paths[$m->portrait_media_id] ?? null) : null;

        return [
            'id' => $m->id, 'firstName' => $m->first_name, 'lastName' => $m->last_name, 'displayName' => $m->display_name,
            'musicalRole' => $m->musical_role, 'profileSlug' => $m->profile_slug, 'biography' => $m->biography,
            'portraitAltText' => $m->portrait_alt_text, 'portraitPath' => $path, 'imageCredit' => $m->image_credit,
            'instruments' => self::instrumentsByMusician(true)[$m->id] ?? [],
            'leadership' => DB::table('people_leadership_assignments')->where('musician_id', $m->id)->where('active', true)->where('status', 'published')
                ->orderBy('display_order')->orderBy('title')->get()
                ->map(fn ($l) => ['id' => $l->id, 'title' => $l->title, 'musicalRole' => $l->musical_role, 'description' => $l->description, 'displayOrder' => (int) $l->display_order])->all(),
        ];
    }

    public static function leadershipPreview(string $id): ?array
    {
        if (! Str::isUuid($id)) {
            throw new ApiException('The record ID is invalid.');
        }
        $l = DB::table('people_leadership_assignments as l')->join('people_musicians as m', 'm.id', '=', 'l.musician_id')
            ->leftJoin('media_assets as ma', 'ma.id', '=', 'm.portrait_media_id')->where('l.id', $id)
            ->first(['l.*', 'm.display_name', 'm.profile_slug', 'm.status as m_status', 'm.active as m_active', 'm.review_required as m_review',
                'm.review_reason as m_reason', 'm.biography', 'm.portrait_media_id', 'm.portrait_alt_text', 'm.image_credit',
                'ma.blob_path', 'ma.status as ma_status', 'ma.permission_status']);
        if (! $l) {
            return null;
        }
        $usable = $l->blob_path && $l->ma_status === 'published' && in_array($l->permission_status, self::MEDIA_OK, true);
        $instruments = DB::table('people_musician_instruments as mi')->join('people_instruments as i', 'i.id', '=', 'mi.instrument_id')
            ->where('mi.musician_id', $l->musician_id)->orderBy('i.name')->pluck('i.name')->unique()->implode(', ');

        return [
            'id' => $l->id, 'musicianId' => $l->musician_id, 'musicianName' => $l->display_name, 'profileSlug' => $l->profile_slug,
            'title' => $l->title, 'musicalRole' => $l->musical_role, 'description' => $l->description, 'active' => (bool) $l->active,
            'status' => $l->status, 'reviewRequired' => (bool) $l->review_required, 'reviewReason' => $l->review_reason,
            'displayOrder' => (int) $l->display_order, 'instruments' => $instruments,
            'musicianStatus' => $l->m_status, 'musicianActive' => (bool) $l->m_active, 'musicianReviewRequired' => (bool) $l->m_review,
            'musicianReviewReason' => $l->m_reason, 'musicianBiography' => $l->biography,
            'musicianPortraitPath' => $usable ? $l->blob_path : null, 'musicianPortraitAltText' => $usable ? $l->portrait_alt_text : '',
            'musicianImageCredit' => $usable ? $l->image_credit : '', 'portraitSelected' => $l->portrait_media_id !== null,
            'portraitStatus' => $l->ma_status, 'portraitPermissionStatus' => $l->permission_status,
        ];
    }

    // ---- saving --------------------------------------------------------------------------------

    public static function save(string $resource, ?string $id, array $input, ?string $actorId): string
    {
        if (! in_array($resource, self::RESOURCES, true)) {
            throw new ApiException('Unknown People resource.', 404);
        }
        if ($id !== null && ! Str::isUuid($id)) {
            throw new ApiException('The record ID is invalid.');
        }

        try {
            return DB::transaction(fn () => match ($resource) {
                'instrument-groups' => self::saveGroup($id, $input, $actorId),
                'instruments' => self::saveInstrument($id, $input, $actorId),
                'musicians' => self::saveMusician($id, $input, $actorId),
                'leadership' => self::saveLeadership($id, $input, $actorId),
                'alumni' => self::saveAlumni($id, $input, $actorId),
                'contributors' => self::saveContributor($id, $input, $actorId),
            });
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            throw new ApiException('A record already uses that name or slug.', 409);
        }
    }

    /** Inserts or updates one row, keeping a baseline revision before the first edit. */
    private static function persist(string $resource, ?string $id, array $values, ?string $actorId): string
    {
        $table = self::TABLES[$resource];
        $now = now();
        if ($id) {
            self::ensureBaseline($resource, $id, $actorId);
            DB::table($table)->where('id', $id)->update($values + ['updated_at' => $now]);

            return $id;
        }
        $id = (string) Str::uuid();
        DB::table($table)->insert($values + ['id' => $id, 'created_at' => $now, 'updated_at' => $now]);

        return $id;
    }

    private static function slugFor(string $table, string $column, ?string $id, string $requested, string $name, string $fallback, string $message): string
    {
        $current = $id ? DB::table($table)->where('id', $id)->value($column) : null;
        if ($id && $current === null) {
            throw new ApiException('The record could not be found.', 404);
        }
        $slug = $requested ?: ($current ?: Slug::unique($name, DB::table($table)->when($id, fn ($q) => $q->where('id', '<>', $id))->pluck($column), $fallback));
        if (! Slug::valid($slug)) {
            throw new ApiException($message);
        }

        return $slug;
    }

    private static function saveGroup(?string $id, array $in, ?string $actorId): string
    {
        $name = self::text($in['name'] ?? null, 'Group name', 120, true);
        $slug = self::slugFor('people_instrument_groups', 'slug', $id, self::text($in['slug'] ?? '', 'Group slug', 140), $name, 'group',
            'Group slugs may contain lowercase letters, numbers and single hyphens.');
        $saved = self::persist('instrument-groups', $id, [
            'name' => $name, 'slug' => $slug, 'display_order' => self::order($in['displayOrder'] ?? null),
            'active' => self::bool($in['active'] ?? null, 'Choose whether the record is active.'),
        ], $actorId);
        self::appendRevision('instrument-groups', $saved, $actorId);
        self::audit($actorId, $id ? 'people.instrument_group.updated' : 'people.instrument_group.created', 'instrument_group', $saved);

        return $saved;
    }

    private static function saveInstrument(?string $id, array $in, ?string $actorId): string
    {
        $groupId = self::optionalUuid($in['groupId'] ?? null, 'Instrument group') ?? throw new ApiException('Choose an instrument group.');
        $name = self::text($in['name'] ?? null, 'Instrument name', 120, true);
        $slug = self::slugFor('people_instruments', 'slug', $id, self::text($in['slug'] ?? '', 'Instrument slug', 140), $name, 'instrument',
            'Instrument slugs may contain lowercase letters, numbers and single hyphens.');
        $order = self::order($in['displayOrder'] ?? null);
        $active = self::bool($in['active'] ?? null, 'Choose whether the record is active.');
        if (! DB::table('people_instrument_groups')->where('id', $groupId)->exists()) {
            throw new ApiException('The selected instrument group does not exist.');
        }
        $saved = self::persist('instruments', $id, ['group_id' => $groupId, 'name' => $name, 'slug' => $slug, 'display_order' => $order, 'active' => $active], $actorId);
        self::appendRevision('instruments', $saved, $actorId);
        self::audit($actorId, $id ? 'people.instrument.updated' : 'people.instrument.created', 'instrument', $saved);

        return $saved;
    }

    private static function saveMusician(?string $id, array $in, ?string $actorId): string
    {
        $status = self::status($in['status'] ?? null);
        $order = self::order($in['displayOrder'] ?? null);
        $review = self::reviewState('musicians', $id, $in, $status);
        $firstName = self::text($in['firstName'] ?? null, 'First name', 120, true);
        $lastName = self::text($in['lastName'] ?? '', 'Last name', 120);
        $displayName = self::text($in['displayName'] ?? null, 'Display name', 240, true);
        $musicalRole = self::text($in['musicalRole'] ?? '', 'Musical role', 180);
        $profileSlug = self::slugFor('people_musicians', 'profile_slug', $id, self::text($in['profileSlug'] ?? '', 'Profile slug', 180), $displayName, 'musician',
            'Profile slugs may contain lowercase letters, numbers and single hyphens.');
        $biography = self::text($in['biography'] ?? '', 'Biography', 20000);
        $portrait = self::optionalUuid($in['portraitMediaId'] ?? null, 'Portrait');
        $alt = self::text($in['portraitAltText'] ?? '', 'Portrait alt text', 1000);
        $credit = self::text($in['imageCredit'] ?? '', 'Image credit', 500);
        $active = self::bool($in['active'] ?? null, 'Choose whether the record is active.');
        $instruments = self::instrumentIds($in['instrumentIds'] ?? []);
        self::requireAltText($status, $portrait, $alt);
        if ($status === 'published' && ! $active) {
            throw new ApiException('An inactive musician cannot be published.');
        }
        self::checkMedia($portrait, $status === 'published');
        if ($instruments && DB::table('people_instruments')->whereIn('id', $instruments)->where('active', true)->count() !== count($instruments)) {
            throw new ApiException('One or more selected instruments do not exist or are inactive.');
        }
        $saved = self::persist('musicians', $id, [
            'first_name' => $firstName, 'last_name' => $lastName, 'display_name' => $displayName, 'musical_role' => $musicalRole,
            'profile_slug' => $profileSlug, 'biography' => $biography, 'portrait_media_id' => $portrait, 'portrait_alt_text' => $alt,
            'image_credit' => $credit, 'active' => $active, 'status' => $status, 'review_required' => $review['required'],
            'review_reason' => $review['reason'], 'display_order' => $order,
        ], $actorId);
        DB::table('people_musician_instruments')->where('musician_id', $saved)->delete();
        foreach ($instruments as $index => $instrumentId) {
            DB::table('people_musician_instruments')->insert(['musician_id' => $saved, 'instrument_id' => $instrumentId, 'display_order' => $index, 'created_at' => now()]);
        }
        self::appendRevision('musicians', $saved, $actorId);
        self::audit($actorId, $id ? 'people.musician.updated' : 'people.musician.created', 'musician', $saved, $status);

        return $saved;
    }

    private static function saveLeadership(?string $id, array $in, ?string $actorId): string
    {
        $status = self::status($in['status'] ?? null);
        $order = self::order($in['displayOrder'] ?? null);
        $review = self::reviewState('leadership', $id, $in, $status);
        $musicianId = self::optionalUuid($in['musicianId'] ?? null, 'Musician')
            ?? throw new ApiException('Select an existing musician. Leadership assignments cannot create musicians.');
        $title = self::text($in['title'] ?? null, 'Leadership responsibility', 180, true);
        $musicalRole = self::text($in['musicalRole'] ?? '', 'Musical role', 180);
        $description = self::text($in['description'] ?? '', 'Description', 8000);
        $active = self::bool($in['active'] ?? null, 'Choose whether the record is active.');
        $musician = DB::table('people_musicians')->where('id', $musicianId)->sharedLock()->first(['status', 'active']);
        if (! $musician) {
            throw new ApiException('The selected musician does not exist.', 404);
        }
        if ($status === 'published' && (! $active || ! $musician->active || $musician->status !== 'published')) {
            throw new ApiException('Publish and activate the linked musician before publishing this leadership assignment.', 409);
        }
        $saved = self::persist('leadership', $id, [
            'musician_id' => $musicianId, 'title' => $title, 'musical_role' => $musicalRole, 'description' => $description,
            'active' => $active, 'status' => $status, 'review_required' => $review['required'], 'review_reason' => $review['reason'], 'display_order' => $order,
        ], $actorId);
        self::appendRevision('leadership', $saved, $actorId);
        self::audit($actorId, $id ? 'people.leadership.updated' : 'people.leadership.created', 'leadership', $saved, $status);

        return $saved;
    }

    private static function saveAlumni(?string $id, array $in, ?string $actorId): string
    {
        $status = self::status($in['status'] ?? null);
        $order = self::order($in['displayOrder'] ?? null);
        $portrait = self::optionalUuid($in['portraitMediaId'] ?? null, 'Portrait');
        $alt = self::text($in['portraitAltText'] ?? '', 'Portrait alt text', 1000);
        $values = [
            'name' => self::text($in['name'] ?? null, 'Name', 240, true),
            'former_leadership_responsibility' => self::text($in['formerLeadershipResponsibility'] ?? '', 'Former leadership responsibility', 240),
            'instrument' => self::text($in['instrument'] ?? '', 'Instrument', 180),
            'biography' => self::text($in['biography'] ?? '', 'Biography or recognition', 20000),
            'portrait_media_id' => $portrait, 'portrait_alt_text' => $alt,
            'image_credit' => self::text($in['imageCredit'] ?? '', 'Image credit', 500),
            'profile_link' => self::link($in['profileLink'] ?? '', 'Profile link'),
            'status' => $status, 'display_order' => $order,
        ];
        self::requireAltText($status, $portrait, $alt);
        self::checkMedia($portrait, $status === 'published');
        $saved = self::persist('alumni', $id, $values, $actorId);
        self::appendRevision('alumni', $saved, $actorId);
        self::audit($actorId, $id ? 'people.alumni.updated' : 'people.alumni.created', 'alumni', $saved, $status);

        return $saved;
    }

    private static function saveContributor(?string $id, array $in, ?string $actorId): string
    {
        $status = self::status($in['status'] ?? null);
        $order = self::order($in['displayOrder'] ?? null);
        $type = $in['contributorType'] ?? null;
        if (! in_array($type, ['individual', 'organisation'], true)) {
            throw new ApiException('Choose an individual or organisation contributor type.');
        }
        $image = self::optionalUuid($in['imageMediaId'] ?? null, 'Image or logo');
        $alt = self::text($in['imageAltText'] ?? '', 'Image alt text', 1000);
        $values = [
            'name' => self::text($in['name'] ?? null, 'Contributor name', 240, true), 'contributor_type' => $type,
            'description' => self::text($in['description'] ?? '', 'Contribution description', 8000),
            'image_media_id' => $image, 'image_alt_text' => $alt,
            'image_credit' => self::text($in['imageCredit'] ?? '', 'Image credit', 500),
            'external_link' => self::link($in['externalLink'] ?? '', 'External link'),
            'status' => $status, 'display_order' => $order,
        ];
        self::requireAltText($status, $image, $alt);
        self::checkMedia($image, $status === 'published');
        $saved = self::persist('contributors', $id, $values, $actorId);
        self::appendRevision('contributors', $saved, $actorId);
        self::audit($actorId, $id ? 'people.contributor.updated' : 'people.contributor.created', 'contributor', $saved, $status);

        return $saved;
    }

    public static function assignInstrument(string $musicianId, string $instrumentId, ?string $actorId): void
    {
        if (! Str::isUuid($musicianId) || ! Str::isUuid($instrumentId)) {
            throw new ApiException('The assignment IDs are invalid.');
        }
        DB::transaction(function () use ($musicianId, $instrumentId, $actorId) {
            self::ensureBaseline('musicians', $musicianId, $actorId);
            if (! DB::table('people_instruments')->where('id', $instrumentId)->where('active', true)->sharedLock()->exists()) {
                throw new ApiException('The selected instrument does not exist or is inactive.', 404);
            }
            $inserted = DB::table('people_musician_instruments')->insertOrIgnore([
                'musician_id' => $musicianId, 'instrument_id' => $instrumentId, 'display_order' => 0, 'created_at' => now(),
            ]);
            if (! $inserted) {
                throw new ApiException('That musician is already assigned to this instrument.', 409);
            }
            self::appendRevision('musicians', $musicianId, $actorId);
            self::audit($actorId, 'people.musician_instrument.assigned', 'musician_instrument', "$musicianId:$instrumentId");
        });
    }

    public static function removeInstrument(string $musicianId, string $instrumentId, ?string $actorId): void
    {
        if (! Str::isUuid($musicianId) || ! Str::isUuid($instrumentId)) {
            throw new ApiException('The assignment IDs are invalid.');
        }
        DB::transaction(function () use ($musicianId, $instrumentId, $actorId) {
            self::ensureBaseline('musicians', $musicianId, $actorId);
            $deleted = DB::table('people_musician_instruments')->where('musician_id', $musicianId)->where('instrument_id', $instrumentId)->delete();
            if (! $deleted) {
                throw new ApiException('Instrument assignment not found.', 404);
            }
            self::appendRevision('musicians', $musicianId, $actorId);
            self::audit($actorId, 'people.musician_instrument.removed', 'musician_instrument', "$musicianId:$instrumentId");
        });
    }
}
