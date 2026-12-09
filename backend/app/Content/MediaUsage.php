<?php

namespace App\Content;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Index of which documents use which media files, and whether that use is public.
 * The media endpoint serves a file to visitors only when a published use exists here.
 */
final class MediaUsage
{
    private const URL_PREFIX = '/api/media/';

    /** Rebuilds the usage rows for one content entry from its payload. */
    public static function sync(string $entryId, array $payload): void
    {
        $references = self::references($payload);
        DB::table('media_usage')->where('content_entry_id', $entryId)->delete();
        $now = now();
        foreach (array_values($references) as $order => $ref) {
            $assetId = self::ensureAsset($ref);
            DB::table('media_usage')->insert([
                'id' => (string) Str::uuid(), 'media_asset_id' => $assetId, 'content_entry_id' => $entryId,
                'field_key' => mb_substr($ref['field'], 0, 120), 'placement' => mb_substr($ref['state'].':'.$ref['field'], 0, 120),
                'sort_order' => $order, 'created_at' => $now,
            ]);
        }
    }

    /** Converts "/api/media/media/x.jpg" or a bare "media/x.jpg" into the storage key, or null. */
    public static function pathFrom(mixed $value, bool $allowBare = false): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        if (str_starts_with($value, self::URL_PREFIX)) {
            $value = implode('/', array_map('rawurldecode', explode('/', substr($value, strlen(self::URL_PREFIX)))));
        } elseif (! $allowBare) {
            return null;
        }

        return self::validKey($value) ? $value : null;
    }

    public static function validKey(string $key): bool
    {
        if (! str_starts_with($key, 'media/') || strlen($key) > 500 || str_contains($key, '\\')) {
            return false;
        }
        foreach (explode('/', $key) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return false;
            }
        }

        return true;
    }

    /**
     * Walks a document and returns each media reference with its visibility. A reference is public when it is
     * under a top-level "published" key, or carries/inherits published=true or status="published";
     * a "draft" top-level key, published=false or any other status makes it a draft.
     *
     * @return array<string, array{path: string, field: string, state: string, alt: string, caption: string, credit: string}>
     */
    public static function references(array $payload): array
    {
        $found = [];
        $walk = function (array $node, string $path, ?bool $state) use (&$walk, &$found) {
            if (array_key_exists('published', $node) && is_bool($node['published'])) {
                $state = $state === false ? false : $node['published'];
            }
            if (isset($node['status']) && is_string($node['status'])) {
                $state = $state === false ? false : $node['status'] === 'published';
            }
            foreach ($node as $key => $value) {
                $childPath = $path === '' ? (string) $key : $path.'.'.$key;
                if (is_array($value)) {
                    $childState = $state;
                    if ($path === '' && ($key === 'draft' || $key === 'published')) {
                        $childState = $key === 'published';
                    }
                    $walk($value, $childPath, $childState);

                    continue;
                }
                $media = self::pathFrom($value, $key === 'pathname');
                if ($media === null) {
                    continue;
                }
                $visible = $state ?? true;
                $id = $media.'|'.$childPath;
                $found[$id] = [
                    'path' => $media, 'field' => $childPath, 'state' => $visible ? 'published' : 'draft',
                    'alt' => (string) ($node['alt'] ?? $node['imageAlt'] ?? $node['coverAlt'] ?? $node['heroImageAlt'] ?? ''),
                    'caption' => (string) ($node['caption'] ?? ''),
                    'credit' => (string) ($node['credit'] ?? ''),
                ];
            }
        };
        $walk($payload, '', null);

        return $found;
    }

    private static function ensureAsset(array $ref): string
    {
        $asset = DB::table('media_assets')->where('blob_path', $ref['path'])->lockForUpdate()->first();
        if ($asset) {
            $updates = [];
            foreach (['alt' => 'alt_text', 'caption' => 'caption', 'credit' => 'credit'] as $from => $column) {
                if ($asset->{$column} === '' && $ref[$from] !== '') {
                    $updates[$column] = mb_substr($ref[$from], 0, 1000);
                }
            }
            if ($updates) {
                DB::table('media_assets')->where('id', $asset->id)->update($updates + ['updated_at' => now()]);
            }

            return $asset->id;
        }
        // A file referenced by content but not yet catalogued (e.g. imported content).
        $id = (string) Str::uuid();
        $name = basename($ref['path']);
        DB::table('media_assets')->insert([
            'id' => $id, 'blob_path' => $ref['path'], 'original_filename' => mb_substr($name, 0, 255),
            'content_type' => MediaTypes::fromExtension($name), 'byte_size' => 0,
            'alt_text' => mb_substr($ref['alt'], 0, 1000), 'caption' => mb_substr($ref['caption'], 0, 1000),
            'credit' => mb_substr($ref['credit'], 0, 500), 'permission_status' => 'not_recorded', 'permission_notes' => '',
            'status' => $ref['state'] === 'published' ? 'published' : 'draft', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }
}
