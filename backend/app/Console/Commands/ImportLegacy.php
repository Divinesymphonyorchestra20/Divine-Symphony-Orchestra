<?php

namespace App\Console\Commands;

use App\Content\ContentStore;
use App\Content\ContentValidator;
use App\Content\MediaTypes;
use App\Content\MediaUsage;
use App\Support\ApiException;
use App\Support\Audit;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * One-time import of an export made by scripts/export-legacy.mjs (old Supabase database + Vercel Blob).
 *
 * Everything is written in one database transaction as the schema owner: the import either completes or
 * changes nothing. Media files are verified against the export's checksums before anything is written.
 */
class ImportLegacy extends Command
{
    protected $signature = 'dso:import-legacy
        {path : Folder written by scripts/export-legacy.mjs}
        {--dry-run : Check and count everything, then roll back without writing}
        {--replace : Local only: clear previously imported data first}';

    protected $description = 'Import the old Supabase database and Vercel Blob export into MySQL';

    /** Blob JSON documents of the old site, and where each lives now (matches ContentController). */
    private const BLOB_DOCUMENTS = [
        'cms/homepage-content.json' => ['homepage', 'homepage', 'DSO Homepage', 'store'],
        'cms/history-content.json' => ['history', 'history', 'DSO History and Media', 'plain'],
        'cms/institutional-content.json' => ['institutional', 'institutional', 'DSO Institutional Pages', 'store'],
        'cms/site-content.json' => ['site_content', 'site-content', 'DSO Events, News, Gallery and Contact', 'plain'],
        'cms/patron-profile-content.json' => ['patron_profile', 'patron-profile', 'DSO Visionary Patron', 'store'],
    ];

    private const MEDIA_LIBRARY = 'cms/media-library.json';

    /** Parent tables first. roles/permissions are reference data created by the migrations and are matched by key. */
    private const COPY_ORDER = [
        'admin_users', 'user_roles', 'media_assets', 'content_entries', 'content_revisions',
        'people_instrument_groups', 'people_instruments', 'people_musicians', 'people_musician_instruments',
        'people_leadership_assignments', 'people_record_revisions', 'people_alumni', 'people_contributors',
        'site_settings', 'audit_events',
    ];

    /**
     * Tables that must be empty before an import. The instrument registry is not listed: the migrations seed it,
     * so the old groups and instruments are matched to it by slug instead.
     */
    private const MUST_BE_EMPTY = [
        'admin_users', 'content_entries', 'media_assets',
        'people_musicians', 'people_leadership_assignments', 'people_alumni', 'people_contributors', 'site_settings',
    ];

    /** Cleared by --replace, children first. audit_events is never deleted. */
    private const REPLACE_ORDER = [
        'media_usage', 'content_revisions', 'content_entries', 'people_record_revisions', 'people_musician_instruments',
        'people_leadership_assignments', 'people_musicians', 'people_alumni', 'people_contributors', 'media_assets', 'site_settings', 'admin_sessions', 'user_roles', 'admin_users',
    ];

    private string $dir;

    /** @var list<string> */
    private array $warnings = [];

    /** @var array<string, int> */
    private array $counts = [];

    /** @var array{groups: array<string, string>, instruments: array<string, string>} old id => new id */
    private array $registry = ['groups' => [], 'instruments' => []];

    /** @var list<string> media keys written by this run, removed again if the import fails */
    private array $writtenFiles = [];

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $replace = (bool) $this->option('replace');
        if ($replace && ! app()->environment(['local', 'testing'])) {
            $this->error('--replace is only allowed with APP_ENV=local. Import into an empty database instead.');

            return self::FAILURE;
        }

        try {
            $this->dir = $this->resolveDir((string) $this->argument('path'));
            $manifest = $this->readJson('manifest.json');
            if (($manifest['format'] ?? null) !== 'dso-legacy-export/1') {
                throw new RuntimeException('manifest.json is not a DSO legacy export.');
            }
            $tables = $this->readJson('database.json')['tables'] ?? null;
            if (! is_array($tables)) {
                throw new RuntimeException('database.json has no tables.');
            }
            $blobs = $this->verifyBlobs($manifest['blobs'] ?? []);
            foreach ($manifest['warnings'] ?? [] as $warning) {
                $this->warnings[] = 'Export: '.$warning;
            }
        } catch (Throwable $e) {
            $this->error('Import stopped before writing anything: '.$e->getMessage());

            return self::FAILURE;
        }

        // Everything below (ContentStore, MediaUsage, Audit) must use the same connection and transaction.
        DB::setDefaultConnection(config('dso.import_connection'));

        try {
            DB::beginTransaction();
            if ($replace) {
                foreach (self::REPLACE_ORDER as $table) {
                    DB::table($table)->delete();
                }
            }
            foreach (self::MUST_BE_EMPTY as $table) {
                if (DB::table($table)->exists()) {
                    throw new RuntimeException("The target database already has data in {$table}. Import only into a fresh database.");
                }
            }

            $this->copyDatabase($tables);
            $this->importMedia($blobs, $dryRun);
            $this->importBlobDocuments($blobs);
            $this->rebuildMediaUsage();
            $this->checkReferencedFiles($blobs);

            Audit::record('legacy.imported', 'system', null, ['counts' => $this->counts, 'warnings' => count($this->warnings)]);
            $dryRun ? DB::rollBack() : DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            $this->removeWrittenFiles();
            $this->error('Import failed and was rolled back: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->report($dryRun);

        return self::SUCCESS;
    }

    private function resolveDir(string $path): string
    {
        $dir = realpath($path);
        if ($dir === false || ! is_dir($dir)) {
            throw new RuntimeException("Export folder not found: {$path}");
        }

        return $dir;
    }

    private function readJson(string $relative): array
    {
        $file = $this->dir.DIRECTORY_SEPARATOR.$relative;
        if (! is_file($file)) {
            throw new RuntimeException("{$relative} is missing from the export.");
        }
        $data = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($data)) {
            throw new RuntimeException("{$relative} is not a JSON object.");
        }

        return $data;
    }

    /**
     * Checks every exported Blob file against the manifest before anything is imported.
     *
     * @return array<string, array{file: string, size: int, contentType: string}>
     */
    private function verifyBlobs(array $entries): array
    {
        $verified = [];
        foreach ($entries as $entry) {
            $path = (string) ($entry['pathname'] ?? '');
            if (! preg_match('#^(cms|media)/[A-Za-z0-9._-]+(/[A-Za-z0-9._-]+)*$#', $path) || str_contains($path, '..')) {
                throw new RuntimeException('The manifest lists an unexpected Blob path: '.Str::limit($path, 120));
            }
            $file = $this->dir.DIRECTORY_SEPARATOR.'blobs'.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path);
            if (! is_file($file)) {
                throw new RuntimeException("Exported file missing: {$path}");
            }
            if (filesize($file) !== (int) ($entry['size'] ?? -1) || hash_file('sha256', $file) !== ($entry['sha256'] ?? '')) {
                throw new RuntimeException("Exported file does not match its checksum: {$path}");
            }
            $verified[$path] = ['file' => $file, 'size' => (int) $entry['size'], 'contentType' => (string) ($entry['contentType'] ?? '')];
        }

        return $verified;
    }

    private function copyDatabase(array $tables): void
    {
        $roleIds = $this->roleMap($tables['roles'] ?? []);
        foreach (array_diff(array_keys($tables), self::COPY_ORDER, ['roles', 'permissions', 'role_permissions', 'media_usage']) as $unknown) {
            $this->warnings[] = "Source table {$unknown} is not imported.";
        }
        foreach (self::COPY_ORDER as $table) {
            $rows = $tables[$table] ?? [];
            if ($table === 'user_roles') {
                $rows = array_values(array_filter(array_map(function ($row) use ($roleIds) {
                    $row['role_id'] = $roleIds[$row['role_id']] ?? null;

                    return $row['role_id'] ? $row : null;
                }, $rows)));
            }
            if ($table === 'people_instrument_groups' || $table === 'people_instruments') {
                $this->counts[$table] = $table === 'people_instrument_groups' ? $this->mergeGroups($rows) : $this->mergeInstruments($rows);

                continue;
            }
            if ($table === 'people_musician_instruments') {
                $rows = array_map(fn ($row) => ['instrument_id' => $this->registry['instruments'][$row['instrument_id']] ?? $row['instrument_id']] + $row, $rows);
            }
            if ($table === 'people_record_revisions') {
                $rows = array_map(function ($row) {
                    $map = ['instrument-groups' => 'groups', 'instruments' => 'instruments'][$row['resource']] ?? null;
                    if ($map) {
                        $row['record_id'] = $this->registry[$map][$row['record_id']] ?? $row['record_id'];
                    }

                    return $row;
                }, $rows);
            }
            if ($table === 'content_entries') {
                // Revisions are inserted afterwards; the pointer is restored below.
                $published = array_column($rows, 'published_revision_id', 'id');
                foreach ($rows as &$row) {
                    $row['published_revision_id'] = null;
                }
                unset($row);
            }
            $this->counts[$table] = $this->insertRows($table, $rows, ignoreDuplicates: $table === 'audit_events');
            if ($table === 'content_revisions') {
                foreach (array_filter($published ?? []) as $entryId => $revisionId) {
                    DB::table('content_entries')->where('id', $entryId)->update(['published_revision_id' => $revisionId]);
                }
            }
        }
    }

    /** Matches old instrument groups to the seeded ones by slug (keeping the old names and order); adds the rest. */
    private function mergeGroups(array $rows): int
    {
        $existing = DB::table('people_instrument_groups')->pluck('id', 'slug')->all();

        return $this->mergeRegistry('people_instrument_groups', 'groups', $rows, fn (array $row) => $existing[$row['slug']] ?? null);
    }

    /** Matches old instruments to the seeded ones by group and slug (keeping the old names and order); adds the rest. */
    private function mergeInstruments(array $rows): int
    {
        $existing = [];
        foreach (DB::table('people_instruments')->get(['id', 'group_id', 'slug']) as $instrument) {
            $existing[$instrument->group_id.'|'.$instrument->slug] = $instrument->id;
        }
        $rows = array_map(fn (array $row) => ['group_id' => $this->registry['groups'][$row['group_id']] ?? $row['group_id']] + $row, $rows);

        return $this->mergeRegistry('people_instruments', 'instruments', $rows, fn (array $row) => $existing[$row['group_id'].'|'.$row['slug']] ?? null);
    }

    /**
     * Applies the old names to the matched seeded rows before adding the old-only rows, because names are unique
     * (per group for instruments): the old site may have renamed a seeded entry and reused its name for a new one,
     * e.g. "Violin" became "Violin I" and a new "Violin" was added. Matched rows first get a temporary unique name
     * so that names swapped between them cannot collide either.
     *
     * @param  callable(array): ?string  $match  the seeded row's id for an old row, or null when there is none
     */
    private function mergeRegistry(string $table, string $kind, array $rows, callable $match): int
    {
        $matched = [];
        foreach ($rows as $row) {
            if (($id = $match($row)) !== null) {
                $matched[$id] = $row;
                $this->registry[$kind][$row['id']] = $id;
                DB::table($table)->where('id', $id)->update(['name' => '~import '.$id]);
            }
        }
        foreach ($matched as $id => $row) {
            DB::table($table)->where('id', $id)->update([
                'name' => $row['name'], 'display_order' => $row['display_order'], 'active' => (int) $row['active'],
            ]);
        }
        foreach ($rows as $row) {
            if (! isset($this->registry[$kind][$row['id']])) {
                $this->insertRows($table, [$row]);
                $this->registry[$kind][$row['id']] = $row['id'];
            }
        }

        return count($rows);
    }

    /** @return array<string, string> old role id => new role id, matched by role key */
    private function roleMap(array $oldRoles): array
    {
        $newByKey = DB::table('roles')->pluck('id', 'key')->all();
        $map = [];
        foreach ($oldRoles as $role) {
            if (isset($newByKey[$role['key'] ?? ''])) {
                $map[$role['id']] = $newByKey[$role['key']];
            } else {
                $this->warnings[] = 'Role "'.($role['key'] ?? '?').'" does not exist in the new system; its assignments were skipped.';
            }
        }

        return $map;
    }

    private function insertRows(string $table, array $rows, bool $ignoreDuplicates = false): int
    {
        if (! $rows) {
            return 0;
        }
        $columns = [];
        foreach (Schema::getColumns($table) as $column) {
            $columns[$column['name']] = strtolower($column['type_name']);
        }
        $dropped = array_diff(array_keys($rows[0]), array_keys($columns));
        if ($dropped) {
            $this->warnings[] = "{$table}: source columns not kept: ".implode(', ', $dropped);
        }
        $prepared = array_map(function (array $row) use ($columns) {
            $out = [];
            foreach ($columns as $name => $type) {
                if (array_key_exists($name, $row)) {
                    $out[$name] = $this->convert($row[$name], $type);
                }
            }

            return $out;
        }, $rows);
        $inserted = 0;
        foreach (array_chunk($prepared, 200) as $chunk) {
            $inserted += $ignoreDuplicates ? DB::table($table)->insertOrIgnore($chunk) : (DB::table($table)->insert($chunk) ? count($chunk) : 0);
        }

        return $inserted;
    }

    private function convert(mixed $value, string $type): mixed
    {
        if ($value === null) {
            return null;
        }

        return match (true) {
            in_array($type, ['timestamp', 'datetime'], true) => Carbon::parse($value)->utc()->format('Y-m-d H:i:s'),
            $type === 'json' => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            $type === 'tinyint' && is_bool($value) => (int) $value,
            default => $value,
        };
    }

    /** Copies media files to the private disk and catalogues files the old database did not know about. */
    private function importMedia(array $blobs, bool $dryRun): void
    {
        $library = [];
        if (isset($blobs[self::MEDIA_LIBRARY])) {
            $items = json_decode((string) file_get_contents($blobs[self::MEDIA_LIBRARY]['file']), true);
            if (! is_array($items) || ! array_is_list($items)) {
                $this->warnings[] = self::MEDIA_LIBRARY.' is not a list; its descriptions were not imported.';
            } else {
                foreach ($items as $item) {
                    if (is_array($item) && isset($item['blob_path'])) {
                        $library[(string) $item['blob_path']] = $item;
                    }
                }
            }
        }

        $disk = Storage::disk(config('dso.media.disk'));
        $files = 0;
        $catalogued = 0;
        foreach ($blobs as $path => $blob) {
            if (! str_starts_with($path, 'media/')) {
                continue;
            }
            if (! MediaUsage::validKey($path)) {
                $this->warnings[] = "Skipped media file with an invalid name: {$path}";

                continue;
            }
            if ($disk->exists($path)) {
                if (hash('sha256', (string) $disk->get($path)) !== hash_file('sha256', $blob['file'])) {
                    throw new RuntimeException("A different file already exists at {$path}.");
                }
            } elseif (! $dryRun) {
                $stream = fopen($blob['file'], 'rb');
                try {
                    if (! $disk->writeStream($path, $stream)) {
                        throw new RuntimeException("Could not write {$path} to media storage.");
                    }
                } finally {
                    is_resource($stream) && fclose($stream);
                }
                $this->writtenFiles[] = $path;
            }
            $files++;

            if (! DB::table('media_assets')->where('blob_path', $path)->exists()) {
                $meta = $library[$path] ?? [];
                $id = isset($meta['id']) && Str::isUuid($meta['id']) && ! DB::table('media_assets')->where('id', $meta['id'])->exists() ? $meta['id'] : (string) Str::uuid();
                $name = basename($path);
                $created = isset($meta['created_at']) ? Carbon::parse($meta['created_at'])->utc() : now();
                DB::table('media_assets')->insert([
                    'id' => $id, 'blob_path' => $path,
                    'original_filename' => mb_substr((string) ($meta['original_filename'] ?? $name), 0, 255),
                    'content_type' => mb_substr((string) ($meta['content_type'] ?? ($blob['contentType'] ?: MediaTypes::fromExtension($name))), 0, 120),
                    'byte_size' => $blob['size'],
                    'alt_text' => (string) ($meta['alt_text'] ?? ''), 'caption' => (string) ($meta['caption'] ?? ''), 'credit' => (string) ($meta['credit'] ?? ''),
                    'permission_status' => in_array($meta['permission_status'] ?? null, ['not_recorded', 'pending', 'approved', 'denied', 'not_required'], true) ? $meta['permission_status'] : 'not_recorded',
                    'permission_notes' => (string) ($meta['permission_notes'] ?? ''),
                    'status' => in_array($meta['status'] ?? null, ['draft', 'published', 'archived'], true) ? $meta['status'] : 'draft',
                    'created_at' => $created, 'updated_at' => $created,
                ]);
                $catalogued++;
            }
        }
        foreach (array_diff(array_keys($library), array_keys($blobs)) as $missing) {
            $this->warnings[] = "The old media list mentions {$missing}, but that file is not in the export.";
        }
        $this->counts['media files'] = $files;
        $this->counts['media catalogued from Blob'] = $catalogued;
    }

    /** Documents kept only in Blob (always the patron page; the rest when the old site ran without the database). */
    private function importBlobDocuments(array $blobs): void
    {
        $imported = 0;
        foreach (self::BLOB_DOCUMENTS as $path => [$type, $slug, $title, $shape]) {
            if (! isset($blobs[$path])) {
                continue;
            }
            $payload = json_decode((string) file_get_contents($blobs[$path]['file']), true);
            if (! is_array($payload) || array_is_list($payload)) {
                $this->warnings[] = "{$path} is not a JSON object; skipped.";

                continue;
            }
            $existing = DB::table('content_entries')->where('content_type', $type)->where('slug', $slug)->value('payload');
            if ($existing !== null) {
                $dbUpdated = json_decode($existing, true)['updatedAt'] ?? '?';
                $this->warnings[] = "{$slug}: kept the database version (updated {$dbUpdated}); the Blob copy {$path} (updated ".($payload['updatedAt'] ?? '?').') was not used.';

                continue;
            }
            if ($shape === 'store' && ! array_key_exists('draft', $payload)) {
                $this->warnings[] = "{$path} has no draft/published versions; skipped.";

                continue;
            }
            ContentStore::write($type, $slug, $title, $payload, true, null, "Imported from the old Vercel Blob record {$path}");
            $imported++;
        }
        foreach (array_keys($blobs) as $path) {
            if (str_starts_with($path, 'cms/') && ! isset(self::BLOB_DOCUMENTS[$path]) && $path !== self::MEDIA_LIBRARY) {
                $this->warnings[] = "Unrecognised Blob record {$path} was not imported.";
            }
        }
        $this->counts['documents from Blob'] = $imported;
    }

    /** Rebuilds the usage index from the imported documents and reports content the new checks would refuse. */
    private function rebuildMediaUsage(): void
    {
        $types = array_column(self::BLOB_DOCUMENTS, 0, 1);
        $entries = DB::table('content_entries')->whereIn('content_type', array_values($types))->get(['id', 'content_type', 'slug', 'payload']);
        foreach ($entries as $entry) {
            $payload = json_decode($entry->payload, true);
            if (! is_array($payload)) {
                $this->warnings[] = "{$entry->slug}: stored content is not a JSON object.";

                continue;
            }
            MediaUsage::sync($entry->id, $payload);
            $this->validate($entry->content_type, $entry->slug, $payload);
        }
    }

    private function validate(string $type, string $slug, array $payload): void
    {
        $check = match ($type) {
            'homepage' => fn ($c) => ContentValidator::homepage($c),
            'institutional' => fn ($c) => ContentValidator::institutional($c),
            'patron_profile' => fn ($c) => ContentValidator::patron($c),
            'history' => fn ($c) => ContentValidator::history($c),
            'site_content' => fn ($c) => ContentValidator::siteContent($c),
            default => null,
        };
        $parts = in_array($type, ['history', 'site_content'], true)
            ? ['content' => $payload]
            : array_filter(['draft' => $payload['draft'] ?? null, 'published' => $payload['published'] ?? null], fn ($v) => $v !== null);
        foreach ($parts as $label => $content) {
            try {
                $check($content);
            } catch (ApiException $e) {
                $this->warnings[] = "{$slug} ({$label}) was imported as it was, but the editor will ask for a fix before the next save: {$e->getMessage()}";
            }
        }
    }

    private function checkReferencedFiles(array $blobs): void
    {
        $haveBlobs = (bool) array_filter(array_keys($blobs), fn ($p) => str_starts_with($p, 'media/'));
        $disk = Storage::disk(config('dso.media.disk'));
        $missing = DB::table('media_assets')->pluck('blob_path')->filter(fn ($p) => ! isset($blobs[$p]) && ! $disk->exists($p))->values();
        if ($missing->isNotEmpty()) {
            $this->warnings[] = $missing->count().' catalogued media file(s) are not in the export and will not display'
                .($haveBlobs ? ': '.$missing->take(10)->implode(', ').($missing->count() > 10 ? ', …' : '') : ' (the export has no Blob files).');
        }
    }

    private function removeWrittenFiles(): void
    {
        $disk = Storage::disk(config('dso.media.disk'));
        foreach ($this->writtenFiles as $path) {
            $disk->delete($path);
        }
    }

    private function report(bool $dryRun): void
    {
        $this->info($dryRun ? 'Dry run complete: nothing was written.' : 'Import complete.');
        $this->table(['What', 'Count'], collect($this->counts)->map(fn ($n, $k) => [$k, $n])->values()->all());
        foreach ($this->warnings as $warning) {
            $this->warn('! '.$warning);
        }
        if (! $dryRun && DB::table('admin_users')->whereNotNull('password_hash')->where('password_hash', 'not like', '$argon2id$%')->exists()) {
            $this->line('Administrators keep their accounts, but old passwords cannot be checked by Laravel.');
            $this->line('Set a new password for each with: php artisan dso:admin:password <email>');
        }
    }
}
