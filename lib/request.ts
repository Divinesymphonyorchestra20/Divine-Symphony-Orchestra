import "server-only";
import type { NextRequest } from "next/server";

/**
 * Client IP passed to the Laravel API for rate limiting and audit fingerprints.
 * Behind the Cloudflare tunnel, cf-connecting-ip carries the visitor's address; the website container has no
 * other route in, so it cannot be forged. Elsewhere the headers can be forged, which only lets a caller pick a
 * different rate-limit bucket.
 */
export function clientIp(request: NextRequest): string {
  const forwarded = request.headers.get("cf-connecting-ip") || request.headers.get("x-forwarded-for") || "";
  const first = forwarded.split(",")[0]?.trim();
  return (first || request.headers.get("x-real-ip") || "local").slice(0, 64);
}
