<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Append-only audit log. The application database user cannot update or delete these rows. */
final class Audit
{
    public static function record(string $action, string $resourceType, ?string $resourceId = null, array $metadata = [], ?string $actorId = null): void
    {
        DB::table('audit_events')->insert([
            'id' => (string) Str::uuid(),
            'actor_user_id' => $actorId,
            'action' => $action,
            'resource_type' => $resourceType,
            'resource_id' => $resourceId === null ? null : mb_substr($resourceId, 0, 180),
            'metadata' => json_encode((object) $metadata, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }

    /** Keyed hash of an IP address or email, so audit rows can be correlated without storing them. */
    public static function fingerprint(string $value): string
    {
        return substr(hash_hmac('sha256', strtolower($value), config('dso.fingerprint_pepper')), 0, 16);
    }
}
