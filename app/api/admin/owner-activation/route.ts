import { NextRequest, NextResponse } from "next/server";
import { adminCookieName, adminCookieOptions, createAdminSession, ownerEmail, verifyOwnerSetupToken } from "../../../../lib/admin-auth";
import { checkPasswordPolicy, hashPassword } from "../../../../lib/password";
import { consumeRateLimit, rateLimits, tooManyRequestsHeaders } from "../../../../lib/rate-limit";
import { clientIp, fingerprint, jsonError, readJsonObject, RequestBodyError } from "../../../../lib/request";
import { queryDatabase, withDatabaseTransaction } from "../../../../db/client";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";

export async function POST(request: NextRequest) {
  const ip = clientIp(request);
  let stage = "rate_limit";
  try {
    const limit = await consumeRateLimit(rateLimits.ownerActivationPerIp, ip);
    if (!limit.allowed) return jsonError("Too many activation attempts. Try again later.", 429, tooManyRequestsHeaders(limit));

    let body: Record<string, unknown>;
    try {
      body = await readJsonObject(request, 4_096);
    } catch (error) {
      return jsonError(error instanceof RequestBodyError ? error.message : "The activation request is not valid.", 400);
    }
    const email = String(body.email || "").trim().toLowerCase();
    const password = String(body.password || "");
    const fullName = String(body.fullName || "").trim().slice(0, 160);

    if (!verifyOwnerSetupToken(String(body.setupToken || ""))) {
      await queryDatabase(
        "INSERT INTO public.audit_events (action, resource_type, metadata) VALUES ('admin.owner_activation_rejected', 'admin_user', $1::jsonb)",
        [JSON.stringify({ ip: fingerprint(ip) })],
      ).catch(() => undefined);
      return jsonError("The setup link is invalid or has expired.", 403);
    }
    if (email !== ownerEmail()) return jsonError("This setup link is restricted to the invited Owner account.", 403);
    const policyError = checkPasswordPolicy(password, { email, name: fullName });
    if (policyError) return jsonError(policyError, 400);
    if (fullName.length < 2) return jsonError("Enter the Owner's full name or approved display name.", 400);

    stage = "password_hash";
    const passwordHash = await hashPassword(password);

    stage = "activate_invitation";
    const userId = await withDatabaseTransaction(async client => {
      const updated = await client.query<{ id: string }>(
        `UPDATE public.admin_users
         SET full_name = $2, password_hash = $3, status = 'active', password_changed_at = now(), updated_at = now()
         WHERE lower(email) = lower($1) AND status = 'invited' AND password_hash IS NULL
         RETURNING id`,
        [email, fullName, passwordHash],
      );
      const id = updated.rows[0]?.id;
      if (!id) return null;
      await client.query(
        "INSERT INTO public.audit_events (actor_user_id, action, resource_type, resource_id, metadata) VALUES ($1::uuid, 'admin.owner_activated', 'admin_user', $1::text, $2::jsonb)",
        [id, JSON.stringify({ ip: fingerprint(ip) })],
      );
      return id;
    });
    if (!userId) return jsonError("This invitation has already been used or is no longer available.", 409);

    stage = "create_admin_session";
    const token = await createAdminSession(userId);
    const response = NextResponse.json({ ok: true }, { headers: { "Cache-Control": "no-store" } });
    response.cookies.set(adminCookieName(), token, adminCookieOptions());
    return response;
  } catch (error) {
    const dbError = error as { code?: string; name?: string };
    console.error("DSO owner activation failed", { stage, code: dbError?.code || "unknown", name: dbError?.name || "Error" });
    return jsonError("Owner activation could not complete securely. No account changes were made.", 503);
  }
}
