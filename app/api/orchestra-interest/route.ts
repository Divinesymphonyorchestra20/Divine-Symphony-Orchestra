import { NextRequest, NextResponse } from "next/server";
import { randomUUID } from "node:crypto";
import { withDatabaseTransaction } from "../../../db/client";
import { consumeRateLimit, rateLimits, tooManyRequestsHeaders } from "../../../lib/rate-limit";
import { clientIp, EMAIL_PATTERN, fingerprint, jsonError, readJsonObject, RequestBodyError } from "../../../lib/request";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";

const REQUIRED_LIMITS: Record<string, number> = {
  fullName: 160, email: 254, telephone: 40, location: 160, instrument: 160,
  experienceLevel: 80, performanceExperience: 4000, availability: 2000, motivation: 3000,
};
const OPTIONAL_LIMITS: Record<string, number> = { otherInstruments: 300, training: 3000, portfolioUrl: 1000 };

// Strip control characters (except tab/newline) that have no place in form text.
const clean = (value: unknown) => String(value ?? "").replace(/[\u0000-\u0008\u000B\u000C\u000E-\u001F\u007F]/g, "").trim();

export async function POST(request: NextRequest) {
  const ip = clientIp(request);
  let body: Record<string, unknown>;
  try {
    body = await readJsonObject(request, 20_000);
  } catch (error) {
    if (error instanceof RequestBodyError && error.status === 413) return jsonError("The submitted form is too large.", 413);
    return jsonError("Please complete the form and try again.", 400);
  }

  // Honeypot: bots fill the hidden "website" field. Pretend success, store nothing.
  if (typeof body.website === "string" && body.website.trim()) return NextResponse.json({ ok: true }, { status: 201 });

  try {
    const limit = await consumeRateLimit(rateLimits.publicFormPerIp, ip);
    if (!limit.allowed) {
      return jsonError("We have received several submissions from your connection. Please try again later or contact DSO directly.", 429, tooManyRequestsHeaders(limit));
    }

    const values: Record<string, string> = {};
    for (const [key, max] of Object.entries(REQUIRED_LIMITS)) {
      const value = clean(body[key]);
      if (!value || value.length > max) return jsonError("Please check the required fields and consent before submitting.", 400);
      values[key] = value;
    }
    for (const [key, max] of Object.entries(OPTIONAL_LIMITS)) {
      if (body[key] !== undefined && typeof body[key] !== "string") return jsonError("Please check the required fields and consent before submitting.", 400);
      const value = clean(body[key]);
      if (value.length > max) return jsonError("Please check the required fields and consent before submitting.", 400);
      values[key] = value;
    }
    if (body.consent !== true) return jsonError("Please check the required fields and consent before submitting.", 400);

    const email = values.email.toLowerCase();
    if (!EMAIL_PATTERN.test(email)) return jsonError("Please enter a valid email address.", 400);
    if (values.portfolioUrl) {
      try {
        const url = new URL(values.portfolioUrl);
        if (url.protocol !== "https:" && url.protocol !== "http:") throw new Error("unsupported protocol");
        if (url.username || url.password) throw new Error("credentials in URL");
      } catch {
        return jsonError("Please enter a valid portfolio or CV link.", 400);
      }
    }

    const id = randomUUID();
    const payload = {
      fullName: values.fullName, email, telephone: values.telephone, location: values.location,
      instrument: values.instrument, otherInstruments: values.otherInstruments,
      experienceLevel: values.experienceLevel, training: values.training,
      performanceExperience: values.performanceExperience, availability: values.availability,
      motivation: values.motivation, portfolioUrl: values.portfolioUrl,
      consent: true, submittedAt: new Date().toISOString(),
    };
    await withDatabaseTransaction(async client => {
      const result = await client.query<{ id: string }>(
        `INSERT INTO public.content_entries (content_type, slug, title, status, payload)
         VALUES ('orchestra_application', $1, $2, 'submitted', $3::jsonb)
         RETURNING id`,
        [id, ("Orchestra interest: " + payload.fullName).slice(0, 240), JSON.stringify(payload)],
      );
      await client.query(
        `INSERT INTO public.audit_events (action, resource_type, resource_id, metadata)
         VALUES ('orchestra_application.submitted', 'orchestra_application', $1, $2::jsonb)`,
        [result.rows[0].id, JSON.stringify({ instrument: payload.instrument, experienceLevel: payload.experienceLevel, ip: fingerprint(ip) })],
      );
    });
    return NextResponse.json({ ok: true }, { status: 201, headers: { "Cache-Control": "no-store" } });
  } catch (error) {
    console.error("Orchestra expression-of-interest submission failed", { code: (error as { code?: string }).code ?? "unknown" });
    return jsonError("We could not save your submission just now. Please try again later or contact DSO directly.", 503);
  }
}
