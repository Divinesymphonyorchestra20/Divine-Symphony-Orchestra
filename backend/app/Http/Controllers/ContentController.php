<?php

namespace App\Http\Controllers;

use App\Content\ContentStore;
use App\Content\ContentValidator;
use App\Http\Controllers\Concerns\ReadsJson;
use App\Support\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin and public access to the site's content documents.
 *
 * "Store" documents keep a draft and a published copy ({version, updatedAt, draft, published});
 * "plain" documents are saved and published in one step. When nothing has been saved yet the API
 * answers 404 with {missing: true} and the website falls back to its built-in default content.
 */
class ContentController extends Controller
{
    use ReadsJson;

    private const DOCUMENTS = [
        'homepage' => ['type' => 'homepage', 'slug' => 'homepage', 'title' => 'DSO Homepage', 'store' => true],
        'history' => ['type' => 'history', 'slug' => 'history', 'title' => 'DSO History and Media', 'store' => false],
        'institutional' => ['type' => 'institutional', 'slug' => 'institutional', 'title' => 'DSO Institutional Pages', 'store' => true],
        'site-content' => ['type' => 'site_content', 'slug' => 'site-content', 'title' => 'DSO Events, News, Gallery and Contact', 'store' => false],
        'patron-profile' => ['type' => 'patron_profile', 'slug' => 'patron-profile', 'title' => 'DSO Visionary Patron', 'store' => true],
    ];

    public function show(Request $request, string $document): JsonResponse
    {
        $this->requirePermission($request, 'content.read_drafts');
        $doc = $this->document($document);
        $payload = ContentStore::read($doc['type'], $doc['slug']);

        return $payload === null
            ? response()->json(['missing' => true, 'error' => 'No saved content yet.'], 404)
            : response()->json($payload);
    }

    public function update(Request $request, string $document): JsonResponse
    {
        $doc = $this->document($document);
        $body = $this->jsonObject($request, 2_500_000);

        if (! $doc['store']) {
            $identity = $this->requirePermission($request, 'content.publish');
            $payload = $document === 'history' ? ContentValidator::history($body) : ContentValidator::siteContent($body);
            ContentStore::write($doc['type'], $doc['slug'], $doc['title'], $payload, true, $identity->id,
                $document === 'history' ? 'Saved History, founding-member and media records' : 'Saved events, news, gallery and contact content');

            return response()->json(['ok' => true, 'updatedAt' => $payload['updatedAt']]);
        }

        $action = $body['action'] ?? 'draft';
        if (! in_array($action, ['draft', 'publish'], true) || ! array_key_exists('content', $body)) {
            throw new ApiException('The submitted content is not valid.');
        }
        // The patron biography lets editors save drafts; the other pages need publishing rights for any change.
        $permission = $document === 'patron-profile' && $action === 'draft' ? 'content.edit' : 'content.publish';
        $identity = $this->requirePermission($request, $permission);
        $content = match ($document) {
            'homepage' => ContentValidator::homepage($body['content']),
            'institutional' => ContentValidator::institutional($body['content']),
            'patron-profile' => ContentValidator::patron($body['content']),
        };
        $current = ContentStore::read($doc['type'], $doc['slug']);
        $updatedAt = now()->toIso8601ZuluString('millisecond');
        $store = [
            'version' => 1,
            'updatedAt' => $updatedAt,
            'draft' => $content,
            'published' => $action === 'publish' ? $content : ($current['published'] ?? null),
        ];
        ContentStore::write($doc['type'], $doc['slug'], $doc['title'], $store, $action === 'publish', $identity->id,
            $action === 'publish' ? 'Published from the admin dashboard' : 'Draft saved from the admin dashboard');

        return response()->json(['ok' => true, 'action' => $action, 'updatedAt' => $updatedAt]);
    }

    /** Published content only, for the public website. */
    public function published(string $document): JsonResponse
    {
        $doc = $this->document($document);
        $payload = ContentStore::read($doc['type'], $doc['slug']);
        if ($payload === null || ($doc['store'] && ($payload['published'] ?? null) === null)) {
            return response()->json(['missing' => true], 404, ['Cache-Control' => 'public, max-age=30']);
        }
        $public = match ($document) {
            'history' => $this->publishedHistory($payload),
            'site-content' => $this->publishedSiteContent($payload),
            default => $payload['published'],
        };

        return response()->json($public, 200, ['Cache-Control' => 'public, max-age=30, stale-while-revalidate=300']);
    }

    private function publishedHistory(array $c): array
    {
        $only = fn (string $key) => array_values(array_filter($c[$key] ?? [], fn ($item) => ($item['published'] ?? false) === true));
        foreach (['milestones', 'founders', 'media', 'videos', 'galleryEntries'] as $key) {
            $c[$key] = $only($key);
        }
        foreach ($c['milestones'] as &$milestone) {
            unset($milestone['editorialNote']);
        }

        return $c;
    }

    private function publishedSiteContent(array $c): array
    {
        foreach (['events', 'news', 'albums'] as $key) {
            $c[$key] = array_values(array_filter($c[$key] ?? [], fn ($item) => ($item['status'] ?? null) === 'published'));
        }

        return $c;
    }

    private function document(string $key): array
    {
        return self::DOCUMENTS[$key] ?? throw new ApiException('Unknown content document.', 404);
    }
}
