<?php

namespace App\Http\Controllers\Concerns;

use App\Auth\AdminIdentity;
use App\Auth\AdminSessions;
use App\Support\ApiException;
use Illuminate\Http\Request;

trait ReadsJson
{
    /** Reads a JSON object body, enforcing the content type and a byte limit. */
    protected function jsonObject(Request $request, int $maxBytes = 100_000): array
    {
        if (! str_contains(strtolower((string) $request->header('Content-Type')), 'application/json')) {
            throw new ApiException('Send the request as JSON.', 415);
        }
        $raw = $request->getContent();
        if (strlen($raw) > $maxBytes) {
            throw new ApiException('The request is too large.', 413);
        }
        try {
            $body = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ApiException('The request is not valid JSON.', 400);
        }
        if (! is_array($body) || array_is_list($body) && $body !== []) {
            throw new ApiException('The request must be a JSON object.', 400);
        }

        return $body;
    }

    protected function admin(Request $request): AdminIdentity
    {
        $identity = AdminSessions::resolve($request);
        if (! $identity) {
            throw new ApiException('Sign in with an authorised administrator account.', 401);
        }

        return $identity;
    }

    protected function requirePermission(Request $request, string $permission): AdminIdentity
    {
        $identity = $this->admin($request);
        if (! $identity->can($permission)) {
            throw new ApiException('Your administrator account does not have permission for this action.', 403);
        }

        return $identity;
    }
}
