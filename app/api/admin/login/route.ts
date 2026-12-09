import { NextRequest, NextResponse } from "next/server";
import {
  adminCookieName,
  adminCookieOptions,
  createAdminSession,
  createLegacyAdminSession,
  isLegacyPasswordModeEnabled,
  verifyLegacyPassword,
} from "../../../../lib/admin-auth";
import { hashPassword, PASSWORD_MAX_LENGTH, verifyAgainstDummy, verifyPassword } from "../../../../lib/password";
import { consumeRateLimit, rateLimits, resetRateLimit, tooManyRequestsHeaders } from "../../../../lib/rate-limit";
import { clientIp, EMAIL_PATTERN, fingerprint, jsonError, readJsonObject, RequestBodyError } from "../../../../lib/request";
import { isDatabaseConfigured, isMissingSchemaError, queryDatabase } from "../../../../db/client";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";

const INVALID = "The email or password is not correct.";
const LOCKED = "Too many sign-in attempts. Wait a few minutes and try again.";
const MAX_FAILURES = 5;
const LOCK_MINUTES = 15;

type UserRow = { id: string; password_hash: string | null; status: string; locked: boolean };

async function findUser(email: string): Promise<UserRow | undefined> {
  try {
    const result = await queryDatabase<UserRow>(
      "SELECT id, password_hash, status, COALESCE(locked_until > now(), false) AS locked FROM public.admin_users WHERE lower(email) = lower($1) LIMIT 1",
      [email],
    );
    return result.rows[0];
  } catch (error) {
    if (!isMissingSchemaError(error)) throw error;
    // Before migration 0004 there is no locked_until column.
    const result = await queryDatabase<UserRow>(
      "SELECT id, password_hash, status, false AS locked FROM public.admin_users WHERE lower(email) = lower($1) LIMIT 1",
      [email],
    );
    return result.rows[0];
  }
}

async function recordFailure(userId: string | null, ip: string, email: string, reason: string) {
  if (userId) {
    await queryDatabase(
      `UPDATE public.admin_users
       SET failed_login_count = failed_login_count + 1,
           locked_until = CASE WHEN failed_login_count + 1 >= $2 THEN now() + make_interval(mins => $3) ELSE locked_until END
       WHERE id = $1`,
      [userId, MAX_FAILURES, LOCK_MINUTES],
    ).catch(error => { if (!isMissingSchemaError(error)) throw error; });
  }
  await queryDatabase(
    "INSERT INTO public.audit_events (actor_user_id, action, resource_type, resource_id, metadata) VALUES ($1, 'admin.login_failed', 'admin_login', NULL, $2::jsonb)",
    [userId, JSON.stringify({ reason, ip: fingerprint(ip), account: fingerprint(email) })],
  );
}

export async function POST(request: NextRequest) {
  let body: Record<string, unknown>;
  try {
    body = await readJsonObject(request, 4_096);
  } catch (error) {
    return jsonError(error instanceof RequestBodyError ? error.message : "The sign-in request is not valid.", error instanceof RequestBodyError ? error.status : 400);
  }
  const email = String(body.email || "").trim().toLowerCase();
  const password = String(body.password || "");
  const ip = clientIp(request);

  try {
    const ipLimit = await consumeRateLimit(rateLimits.loginPerIp, ip);
    if (!ipLimit.allowed) return jsonError(LOCKED, 429, tooManyRequestsHeaders(ipLimit));

    // Legacy shared-password mode exists only until a database is configured.
    if (!isDatabaseConfigured()) {
      if (!isLegacyPasswordModeEnabled()) return jsonError("Administrator sign-in is not configured.", 503);
      if (!verifyLegacyPassword(password)) return jsonError(INVALID, 401);
      const response = NextResponse.json({ ok: true, legacy: true }, { headers: { "Cache-Control": "no-store" } });
      response.cookies.set(adminCookieName(), createLegacyAdminSession(), adminCookieOptions());
      return response;
    }

    if (!EMAIL_PATTERN.test(email) || email.length > 320 || password.length < 1 || password.length > PASSWORD_MAX_LENGTH) {
      return jsonError("Enter a valid email address and password.", 400);
    }

    // Per-account limit applies to unknown emails too, so it does not reveal which accounts exist.
    const accountLimit = await consumeRateLimit(rateLimits.loginPerAccount, email);
    if (!accountLimit.allowed) return jsonError(LOCKED, 429, tooManyRequestsHeaders(accountLimit));

    const user = await findUser(email);
    if (!user || !user.password_hash || user.status !== "active") {
      await verifyAgainstDummy(password);
      await recordFailure(user?.id ?? null, ip, email, user ? "inactive_account" : "unknown_account");
      return jsonError(INVALID, 401);
    }
    if (user.locked) {
      await verifyAgainstDummy(password);
      await recordFailure(user.id, ip, email, "account_locked");
      return jsonError(LOCKED, 429, { "Retry-After": String(LOCK_MINUTES * 60) });
    }

    const { valid, needsRehash } = await verifyPassword(password, user.password_hash);
    if (!valid) {
      await recordFailure(user.id, ip, email, "wrong_password");
      return jsonError(INVALID, 401);
    }

    if (needsRehash) {
      // Upgrade older hashes to the current scrypt cost now that we have the plaintext.
      await queryDatabase("UPDATE public.admin_users SET password_hash = $2 WHERE id = $1", [user.id, await hashPassword(password)]);
    }
    await queryDatabase("UPDATE public.admin_users SET failed_login_count = 0, locked_until = NULL WHERE id = $1", [user.id])
      .catch(error => { if (!isMissingSchemaError(error)) throw error; });
    await resetRateLimit(rateLimits.loginPerAccount, email);

    const token = await createAdminSession(user.id);
    await queryDatabase(
      "INSERT INTO public.audit_events (actor_user_id, action, resource_type, resource_id, metadata) VALUES ($1::uuid, 'admin.login_succeeded', 'admin_user', $1::text, $2::jsonb)",
      [user.id, JSON.stringify({ ip: fingerprint(ip), passwordRehashed: needsRehash })],
    );
    const response = NextResponse.json({ ok: true }, { headers: { "Cache-Control": "no-store" } });
    response.cookies.set(adminCookieName(), token, adminCookieOptions());
    return response;
  } catch (error) {
    console.error("Administrator sign-in failed", { code: (error as { code?: string }).code ?? "unknown" });
    return jsonError("Administrator sign-in could not reach the secure account database.", 503);
  }
}
