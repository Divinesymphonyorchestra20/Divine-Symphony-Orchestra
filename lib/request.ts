import "server-only";
import type { NextRequest } from "next/server";

/**
 * Client IP passed to the Laravel API for rate limiting and audit fingerprints. On Vercel the platform
 * overwrites x-forwarded-for, so the first entry is the real client. Elsewhere the header can be forged,
 * which only lets a caller pick a different rate-limit bucket.
 */
export function clientIp(request: NextRequest): string {
  const forwarded = request.headers.get("x-vercel-forwarded-for") || request.headers.get("x-forwarded-for") || "";
  const first = forwarded.split(",")[0]?.trim();
  return (first || request.headers.get("x-real-ip") || "local").slice(0, 64);
}
