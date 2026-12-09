import "server-only";
import { createHash } from "node:crypto";
import { NextResponse, type NextRequest } from "next/server";

/**
 * Client IP for rate limiting. On Vercel the platform overwrites
 * x-forwarded-for, so the first entry is the real client. Elsewhere the header
 * can be forged, which only lets a caller pick a different rate-limit bucket.
 */
export function clientIp(request: NextRequest): string {
  const forwarded = request.headers.get("x-vercel-forwarded-for") || request.headers.get("x-forwarded-for") || "";
  const first = forwarded.split(",")[0]?.trim();
  return (first || request.headers.get("x-real-ip") || "local").slice(0, 64);
}

/** One-way, non-reversible fingerprint for logs and audit metadata (no raw IPs or emails stored). */
export function fingerprint(value: string): string {
  const pepper = process.env.DSO_LOG_PEPPER || process.env.DSO_SESSION_SECRET || "dso";
  return createHash("sha256").update(pepper + ":" + value).digest("hex").slice(0, 16);
}

export class RequestBodyError extends Error {
  constructor(message: string, readonly status: number) {
    super(message);
  }
}

/**
 * Read a JSON object body, enforcing a byte limit on the bytes actually received
 * (Content-Length alone can be omitted or wrong).
 */
export async function readJsonObject(request: NextRequest, maxBytes: number): Promise<Record<string, unknown>> {
  const declared = Number(request.headers.get("content-length") || 0);
  if (declared > maxBytes) throw new RequestBodyError("The request is too large.", 413);
  const type = request.headers.get("content-type") || "";
  if (!type.toLowerCase().startsWith("application/json")) throw new RequestBodyError("Send the request as JSON.", 415);

  const reader = request.body?.getReader();
  if (!reader) throw new RequestBodyError("The request body is empty.", 400);
  const chunks: Uint8Array[] = [];
  let received = 0;
  for (;;) {
    const { done, value } = await reader.read();
    if (done) break;
    received += value.byteLength;
    if (received > maxBytes) {
      await reader.cancel().catch(() => undefined);
      throw new RequestBodyError("The request is too large.", 413);
    }
    chunks.push(value);
  }
  let parsed: unknown;
  try {
    parsed = JSON.parse(Buffer.concat(chunks).toString("utf8"));
  } catch {
    throw new RequestBodyError("The request body is not valid JSON.", 400);
  }
  if (!parsed || typeof parsed !== "object" || Array.isArray(parsed)) throw new RequestBodyError("The request body must be a JSON object.", 400);
  return parsed as Record<string, unknown>;
}

export function jsonError(message: string, status: number, headers?: HeadersInit) {
  return NextResponse.json({ error: message }, { status, headers: { "Cache-Control": "no-store", ...headers } });
}

export const EMAIL_PATTERN = /^[^\s@]{1,64}@[^\s@]+\.[^\s@]{2,}$/;
