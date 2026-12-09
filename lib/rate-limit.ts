import "server-only";
import { createHash } from "node:crypto";
import { isDatabaseConfigured, isMissingSchemaError, queryDatabase } from "../db/client";

export type RateLimitRule = { scope: string; limit: number; windowSeconds: number };
export type RateLimitResult = { allowed: boolean; remaining: number; retryAfterSeconds: number };

export const rateLimits = {
  loginPerIp: { scope: "login:ip", limit: 10, windowSeconds: 15 * 60 },
  loginPerAccount: { scope: "login:account", limit: 5, windowSeconds: 15 * 60 },
  ownerActivationPerIp: { scope: "owner-activation:ip", limit: 5, windowSeconds: 60 * 60 },
  publicFormPerIp: { scope: "orchestra-interest:ip", limit: 5, windowSeconds: 60 * 60 },
  mediaUploadPerAdmin: { scope: "media-upload:admin", limit: 120, windowSeconds: 60 * 60 },
} satisfies Record<string, RateLimitRule>;

function bucketKey(rule: RateLimitRule, identifier: string) {
  return createHash("sha256").update(rule.scope + "\u0000" + identifier.toLowerCase()).digest("hex");
}

// Used only when no database is configured (legacy single-password mode).
// Per-instance memory is not a reliable control on serverless; it is a last resort.
const memory = new Map<string, { start: number; hits: number }>();
function consumeInMemory(rule: RateLimitRule, key: string): RateLimitResult {
  const now = Date.now();
  const current = memory.get(key);
  const fresh = !current || now - current.start >= rule.windowSeconds * 1000;
  const entry = fresh ? { start: now, hits: 1 } : { start: current.start, hits: current.hits + 1 };
  memory.set(key, entry);
  if (memory.size > 5000) memory.delete(memory.keys().next().value as string);
  const retry = Math.ceil((entry.start + rule.windowSeconds * 1000 - now) / 1000);
  return { allowed: entry.hits <= rule.limit, remaining: Math.max(0, rule.limit - entry.hits), retryAfterSeconds: Math.max(1, retry) };
}

let missingTableWarned = false;

/**
 * Count one attempt against a fixed-window bucket shared by every server instance.
 * The upsert is a single atomic statement, so concurrent requests cannot race past the limit.
 */
export async function consumeRateLimit(rule: RateLimitRule, identifier: string): Promise<RateLimitResult> {
  const key = bucketKey(rule, identifier);
  if (!isDatabaseConfigured()) return consumeInMemory(rule, key);
  try {
    const result = await queryDatabase<{ hit_count: number; retry_after: number }>(
      `INSERT INTO public.security_rate_limits AS b (bucket_key, window_started_at, hit_count, updated_at)
       VALUES ($1, now(), 1, now())
       ON CONFLICT (bucket_key) DO UPDATE SET
         hit_count = CASE WHEN b.window_started_at <= now() - make_interval(secs => $2) THEN 1 ELSE b.hit_count + 1 END,
         window_started_at = CASE WHEN b.window_started_at <= now() - make_interval(secs => $2) THEN now() ELSE b.window_started_at END,
         updated_at = now()
       RETURNING hit_count,
         GREATEST(1, CEIL(EXTRACT(EPOCH FROM (window_started_at + make_interval(secs => $2) - now()))))::int AS retry_after`,
      [key, rule.windowSeconds],
    );
    const row = result.rows[0];
    return { allowed: row.hit_count <= rule.limit, remaining: Math.max(0, rule.limit - row.hit_count), retryAfterSeconds: row.retry_after };
  } catch (error) {
    if (isMissingSchemaError(error)) {
      // Migration 0004 not applied yet: keep the site working, but say so loudly once.
      if (!missingTableWarned) console.error("SECURITY: security_rate_limits table is missing. Apply migration 0004; falling back to per-instance limits.");
      missingTableWarned = true;
      return consumeInMemory(rule, key);
    }
    throw error;
  }
}

/** Clear a bucket, e.g. the per-account login bucket after a successful sign-in. */
export async function resetRateLimit(rule: RateLimitRule, identifier: string) {
  const key = bucketKey(rule, identifier);
  memory.delete(key);
  if (!isDatabaseConfigured()) return;
  await queryDatabase("DELETE FROM public.security_rate_limits WHERE bucket_key = $1", [key]).catch(() => undefined);
}

export function tooManyRequestsHeaders(result: RateLimitResult): HeadersInit {
  return { "Retry-After": String(result.retryAfterSeconds), "Cache-Control": "no-store" };
}
