<?php

namespace App\Content;

use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Versioned JSON documents (homepage, history, institutional pages, site content, patron profile).
 * Every save writes a numbered revision and an audit event, and refreshes the media usage index.
 */
final class ContentStore
{
    public static function read(string $contentType, string $slug): ?array
    {
        $payload = DB::table('content_entries')->where('content_type', $contentType)->where('slug', $slug)->value('payload');

        return $payload === null ? null : json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
    }

    public static function write(string $contentType, string $slug, string $title, array $payload, bool $publish, ?string $actorId, ?string $changeNote = null): int
    {
        return DB::transaction(function () use ($contentType, $slug, $title, $payload, $publish, $actorId, $changeNote) {
            $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $now = now();
            $entry = DB::table('content_entries')->where('content_type', $contentType)->where('slug', $slug)->lockForUpdate()->first();
            if (! $entry) {
                $id = (string) Str::uuid();
                DB::table('content_entries')->insert([
                    'id' => $id, 'content_type' => $contentType, 'slug' => $slug, 'title' => $title,
                    'status' => $publish ? 'published' : 'draft', 'payload' => $json,
                    'created_by' => $actorId, 'updated_by' => $actorId, 'created_at' => $now, 'updated_at' => $now,
                ]);
            } else {
                $id = $entry->id;
                DB::table('content_entries')->where('id', $id)->update([
                    'title' => $title, 'payload' => $json, 'updated_by' => $actorId, 'updated_at' => $now,
                    'status' => $publish ? 'published' : $entry->status,
                ]);
            }
            $revision = (int) DB::table('content_revisions')->where('content_entry_id', $id)->max('revision_number') + 1;
            $revisionId = (string) Str::uuid();
            DB::table('content_revisions')->insert([
                'id' => $revisionId, 'content_entry_id' => $id, 'revision_number' => $revision, 'payload' => $json,
                'title' => $title, 'status' => $publish ? 'published' : 'draft', 'change_note' => $changeNote,
                'created_by' => $actorId, 'created_at' => $now,
            ]);
            if ($publish) {
                DB::table('content_entries')->where('id', $id)->update(['published_revision_id' => $revisionId, 'published_at' => $now]);
            }
            Audit::record($publish ? 'content.published' : 'content.draft_saved', $contentType, $slug,
                ['revisionNumber' => $revision, 'changeNote' => $changeNote], $actorId);
            MediaUsage::sync($id, $payload);

            return $revision;
        });
    }
}
