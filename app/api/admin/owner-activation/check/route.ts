import { NextRequest, NextResponse } from "next/server";
import { ownerEmail, verifyOwnerSetupToken } from "../../../../../lib/admin-auth";
import { consumeRateLimit, rateLimits, tooManyRequestsHeaders } from "../../../../../lib/rate-limit";
import { clientIp, jsonError, readJsonObject } from "../../../../../lib/request";
import { queryDatabase } from "../../../../../db/client";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";

export async function POST(request: NextRequest) {
  try {
    const limit = await consumeRateLimit(rateLimits.ownerActivationPerIp, clientIp(request));
    if (!limit.allowed) return jsonError("Too many activation attempts. Try again later.", 429, tooManyRequestsHeaders(limit));

    const body = await readJsonObject(request, 2_048).catch(() => ({} as Record<string, unknown>));
    if (!verifyOwnerSetupToken(String(body.setupToken || ""))) return jsonError("The setup token was not accepted.", 403);

    const invitation = await queryDatabase<{ status: string; password_hash: string | null }>(
      "SELECT status, password_hash FROM public.admin_users WHERE lower(email) = lower($1) LIMIT 1",
      [ownerEmail()],
    );
    const owner = invitation.rows[0];
    if (!owner || owner.status !== "invited" || owner.password_hash) {
      return NextResponse.json({ ok: false, database: "connected", invitation: "not_available" }, { status: 409, headers: { "Cache-Control": "no-store" } });
    }
    return NextResponse.json({ ok: true, database: "connected", invitation: "ready" }, { headers: { "Cache-Control": "no-store" } });
  } catch (error) {
    console.error("DSO owner activation preflight failed", { code: (error as { code?: string }).code || "unknown" });
    return jsonError("The secure database check failed. No account changes were made.", 503);
  }
}
