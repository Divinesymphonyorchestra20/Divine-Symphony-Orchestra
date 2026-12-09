<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ReadsJson;
use App\People\PeopleService;
use App\Support\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PeopleController extends Controller
{
    use ReadsJson;

    public function index(Request $request, string $resource): JsonResponse
    {
        $this->requirePermission($request, 'content.read_drafts');

        return response()->json(['items' => PeopleService::list($this->resource($resource))]);
    }

    public function store(Request $request, string $resource): JsonResponse
    {
        return $this->write($request, $this->resource($resource), null);
    }

    public function update(Request $request, string $resource): JsonResponse
    {
        $id = (string) $request->query('id', '');
        if ($id === '') {
            throw new ApiException('A record ID is required.');
        }

        return $this->write($request, $this->resource($resource), $id);
    }

    private function write(Request $request, string $resource, ?string $id): JsonResponse
    {
        $body = $this->jsonObject($request, 100_000);
        $permission = match ($body['status'] ?? null) {
            'published' => 'content.publish',
            'unpublished', 'archived' => 'content.unpublish',
            default => $id ? 'content.edit' : 'content.create',
        };
        $identity = $this->requirePermission($request, $permission);

        return response()->json(['ok' => true, 'id' => PeopleService::save($resource, $id, $body, $identity->id)]);
    }

    public function assign(Request $request): JsonResponse
    {
        $identity = $this->requirePermission($request, 'content.create');
        $body = $this->jsonObject($request, 2_000);
        if (! is_string($body['musicianId'] ?? null) || ! is_string($body['instrumentId'] ?? null)) {
            throw new ApiException('Provide a musician and instrument ID.');
        }
        PeopleService::assignInstrument($body['musicianId'], $body['instrumentId'], $identity->id);

        return response()->json(['ok' => true]);
    }

    public function unassign(Request $request): JsonResponse
    {
        $identity = $this->requirePermission($request, 'content.edit');
        PeopleService::removeInstrument((string) $request->query('musicianId', ''), (string) $request->query('instrumentId', ''), $identity->id);

        return response()->json(['ok' => true]);
    }

    public function preview(Request $request): JsonResponse
    {
        $this->requirePermission($request, 'content.read_drafts');
        $resource = (string) $request->query('resource', '');
        $id = (string) $request->query('id', '');
        if (! in_array($resource, PeopleService::RESOURCES, true) || $id === '') {
            throw new ApiException('Select a valid record to preview.');
        }
        $record = $resource === 'leadership'
            ? PeopleService::leadershipPreview($id)
            : collect(PeopleService::list($resource))->firstWhere('id', strtolower($id));
        if (! $record) {
            throw new ApiException('That People record was not found.', 404);
        }

        return response()->json(['resource' => $resource, 'record' => $record, 'revisions' => PeopleService::revisions($resource, $id)]);
    }

    // ---- public ------------------------------------------------------------------------------

    public function publicIndex(string $resource): JsonResponse
    {
        return $this->cached(['items' => PeopleService::list($this->resource($resource), true)]);
    }

    public function publicMusician(string $slug): JsonResponse
    {
        $profile = PeopleService::publicMusician($slug);

        return $profile ? $this->cached($profile) : response()->json(['error' => 'Not found.'], 404);
    }

    public function publicLeadership(): JsonResponse
    {
        return $this->cached(['items' => PeopleService::publicLeadershipDirectory()]);
    }

    private function cached(array $data): JsonResponse
    {
        return response()->json($data, 200, ['Cache-Control' => 'public, max-age=30, stale-while-revalidate=300']);
    }

    private function resource(string $resource): string
    {
        return in_array($resource, PeopleService::RESOURCES, true) ? $resource : throw new ApiException('Unknown People resource.', 404);
    }
}
