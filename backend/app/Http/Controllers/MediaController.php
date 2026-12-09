<?php

namespace App\Http\Controllers;

use App\Auth\AdminSessions;
use App\Content\MediaTypes;
use App\Content\MediaUsage;
use App\Http\Controllers\Concerns\ReadsJson;
use App\Support\ApiException;
use App\Support\Audit;
use App\Support\RateLimit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class MediaController extends Controller
{
    use ReadsJson;

    private const PERMISSION_OK = ['approved', 'not_required'];

    public function upload(Request $request): JsonResponse
    {
        $identity = $this->requirePermission($request, 'media.upload');
        $max = config('dso.media.max_bytes');
        $declared = (int) $request->header('Content-Length', 0);
        if (! $declared || $declared > $max + 64 * 1024) {
            throw new ApiException('Each image must be 12 MB or smaller.', 413);
        }
        if ($wait = RateLimit::hit('media_upload_admin', $identity->id)) {
            return RateLimit::response('Too many uploads in the last hour. Try again later.', $wait);
        }
        $file = $request->file('file');
        if (! $file || ! $file->isValid()) {
            throw new ApiException('Choose an image file to upload.');
        }
        if ($file->getSize() > $max) {
            throw new ApiException('Each image must be 12 MB or smaller.', 413);
        }
        $bytes = file_get_contents($file->getRealPath());
        $contentType = MediaTypes::detect($bytes);
        if (! $contentType) {
            throw new ApiException('Use a JPG, PNG, WebP or GIF image.', 415);
        }
        $size = @getimagesizefromstring($bytes) ?: [null, null];
        $original = mb_substr($file->getClientOriginalName(), 0, 255);
        $base = substr(preg_replace('/[^a-zA-Z0-9_-]/', '-', pathinfo($original, PATHINFO_FILENAME)), -80) ?: 'dso-image';
        $key = sprintf('media/%d-%s-%s.%s', (int) (microtime(true) * 1000), $base, Str::lower(Str::random(12)), MediaTypes::EXTENSIONS[$contentType]);

        Storage::disk(config('dso.media.disk'))->put($key, $bytes);
        $id = (string) Str::uuid();
        try {
            DB::transaction(function () use ($id, $key, $original, $contentType, $bytes, $size, $request, $identity) {
                DB::table('media_assets')->insert([
                    'id' => $id, 'blob_path' => $key, 'original_filename' => $original, 'content_type' => $contentType,
                    'byte_size' => strlen($bytes), 'width' => $size[0], 'height' => $size[1],
                    'alt_text' => mb_substr((string) $request->input('altText', ''), 0, 1000),
                    'caption' => mb_substr((string) $request->input('caption', ''), 0, 1000),
                    'credit' => mb_substr((string) $request->input('credit', ''), 0, 500),
                    'permission_status' => 'not_recorded', 'permission_notes' => '', 'status' => 'draft',
                    'uploaded_by' => $identity->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
                Audit::record('media.uploaded', 'media_asset', $id, ['contentType' => $contentType, 'byteSize' => strlen($bytes)], $identity->id);
            });
        } catch (\Throwable $error) {
            Storage::disk(config('dso.media.disk'))->delete($key);
            throw $error;
        }

        return response()->json(['id' => $id, 'pathname' => $key, 'filename' => $original, 'contentType' => $contentType, 'size' => strlen($bytes)]);
    }

    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, 'media.edit');
        $assets = DB::table('media_assets')->orderByDesc('created_at')->limit(500)->get();
        $ids = $assets->pluck('id');
        $usages = DB::table('media_usage as mu')
            ->join('content_entries as ce', 'ce.id', '=', 'mu.content_entry_id')
            ->whereIn('mu.media_asset_id', $ids)
            ->orderBy('mu.sort_order')
            ->get(['mu.media_asset_id', 'ce.content_type', 'ce.slug', 'mu.field_key', 'mu.placement'])
            ->groupBy('media_asset_id');
        $people = $this->peopleUsage()->groupBy('media_id');

        return response()->json(['assets' => $assets->map(fn ($a) => [
            'id' => $a->id, 'blob_path' => $a->blob_path, 'original_filename' => $a->original_filename,
            'content_type' => $a->content_type, 'byte_size' => (int) $a->byte_size,
            'alt_text' => $a->alt_text, 'caption' => $a->caption, 'credit' => $a->credit,
            'permission_status' => $a->permission_status, 'permission_notes' => $a->permission_notes,
            'status' => $a->status, 'created_at' => (string) $a->created_at,
            'usages' => [
                ...($usages[$a->id] ?? collect())->map(fn ($u) => ['contentType' => $u->content_type, 'slug' => $u->slug, 'fieldKey' => $u->field_key, 'placement' => $u->placement])->all(),
                ...($people[$a->id] ?? collect())->map(fn ($u) => ['contentType' => $u->resource, 'slug' => $u->record_name, 'fieldKey' => 'portrait', 'placement' => $u->status])->all(),
            ],
        ])->values()]);
    }

    public function update(Request $request): JsonResponse
    {
        $body = $this->jsonObject($request, 10_000);
        $status = $body['status'] ?? null;
        $permissionStatus = $body['permissionStatus'] ?? null;
        $notes = $body['permissionNotes'] ?? null;
        if (! Str::isUuid((string) ($body['id'] ?? '')) || ! is_string($body['altText'] ?? null) || mb_strlen($body['altText']) > 1000
            || ! is_string($body['caption'] ?? null) || mb_strlen($body['caption']) > 1000
            || ! is_string($body['credit'] ?? null) || mb_strlen($body['credit']) > 500
            || ! in_array($status, ['draft', 'published', 'archived'], true)
            || ($permissionStatus !== null && ! in_array($permissionStatus, ['not_recorded', 'pending', 'approved', 'denied', 'not_required'], true))
            || ($notes !== null && (! is_string($notes) || mb_strlen($notes) > 2000))) {
            throw new ApiException('The media details are incomplete or invalid.');
        }
        $identity = $this->requirePermission($request, match ($status) {
            'published' => 'media.publish', 'archived' => 'media.archive', default => 'media.edit',
        });

        DB::transaction(function () use ($body, $status, $permissionStatus, $notes, $identity) {
            $asset = DB::table('media_assets')->where('id', $body['id'])->lockForUpdate()->first();
            if (! $asset) {
                throw new ApiException('That media record could not be found.', 404);
            }
            $nextPermission = $permissionStatus ?? $asset->permission_status;
            if ($status === 'published' && trim($body['altText']) === '') {
                throw new ApiException('Add alternative text before publishing this image.');
            }
            if ($status === 'published' && ! in_array($nextPermission, self::PERMISSION_OK, true)) {
                throw new ApiException('Confirm that DSO has permission to publish this image, or mark permission as not required, before publishing it.');
            }
            if ($status === 'archived' && DB::table('media_usage')->where('media_asset_id', $asset->id)->where('placement', 'like', 'published%')->exists()) {
                throw new ApiException('This file is still used by published pages. Replace or remove it from those pages before archiving it.', 409);
            }
            $publishedPeople = $this->peopleUsage(onlyPublished: true)->where('media_id', $asset->id)->isNotEmpty();
            if ($publishedPeople && ($status !== 'published' || ! in_array($nextPermission, self::PERMISSION_OK, true))) {
                throw new ApiException('This image is used by published People content. Keep it published and its permission approved, or replace it on those records first.', 409);
            }
            DB::table('media_assets')->where('id', $asset->id)->update([
                'alt_text' => $body['altText'], 'caption' => $body['caption'], 'credit' => $body['credit'], 'status' => $status,
                'permission_status' => $nextPermission, 'permission_notes' => $notes ?? $asset->permission_notes, 'updated_at' => now(),
            ]);
            Audit::record(match ($status) { 'published' => 'media.published', 'archived' => 'media.archived', default => 'media.metadata_updated' },
                'media_asset', $asset->id, ['status' => $status, 'permissionStatus' => $nextPermission], $identity->id);
        });

        return response()->json(['ok' => true]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $this->requirePermission($request, 'media.archive');

        // Media is never deleted automatically or from the dashboard; archive unused files instead.
        return response()->json(['error' => 'Permanent deletion is disabled. Archive unused media instead.'], 409);
    }

    /** Serves a media file: published files to everyone, anything else only to signed-in administrators. */
    public function file(Request $request, string $path): Response
    {
        if (! MediaUsage::validKey($path)) {
            return response()->json(['error' => 'Not found.'], 404);
        }
        $asset = DB::table('media_assets')->where('blob_path', $path)->first();
        $public = $asset && $asset->status !== 'archived' && (
            DB::table('media_usage')->where('media_asset_id', $asset->id)->where('placement', 'like', 'published%')->exists()
            || ($asset->status === 'published' && in_array($asset->permission_status, self::PERMISSION_OK, true)
                && $this->peopleUsage(onlyPublished: true)->where('media_id', $asset->id)->isNotEmpty())
        );
        if (! $public && ! AdminSessions::resolve($request)) {
            return response()->json(['error' => 'Not found.'], 404);
        }
        $disk = Storage::disk(config('dso.media.disk'));
        try {
            if (! $disk->exists($path)) {
                return response()->json(['error' => 'Not found.'], 404);
            }
            $stream = $disk->readStream($path);
        } catch (\Throwable $error) {
            Log::warning('Media file could not be read', ['error' => $error::class]);

            return response()->json(['error' => 'Not found.'], 404);
        }

        return response()->stream(function () use ($stream) {
            fpassthru($stream);
            fclose($stream);
        }, 200, [
            'Content-Type' => $asset?->content_type ?: MediaTypes::fromExtension($path),
            'Cache-Control' => $public ? 'public, max-age=3600, s-maxage=86400' : 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox",
            'Content-Disposition' => 'inline',
        ]);
    }

    private function peopleUsage(bool $onlyPublished = false)
    {
        $musicians = DB::table('people_musicians')->whereNotNull('portrait_media_id')
            ->when($onlyPublished, fn ($q) => $q->where('status', 'published')->where('active', true))
            ->selectRaw("portrait_media_id as media_id, 'People · musician' as resource, display_name as record_name, status");
        $alumni = DB::table('people_alumni')->whereNotNull('portrait_media_id')
            ->when($onlyPublished, fn ($q) => $q->where('status', 'published'))
            ->selectRaw("portrait_media_id as media_id, 'People · alumni' as resource, name as record_name, status");
        $contributors = DB::table('people_contributors')->whereNotNull('image_media_id')
            ->when($onlyPublished, fn ($q) => $q->where('status', 'published'))
            ->selectRaw("image_media_id as media_id, 'People · contributor' as resource, name as record_name, status");

        return $musicians->unionAll($alumni)->unionAll($contributors)->get();
    }
}
