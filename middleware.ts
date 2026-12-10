import { NextResponse, type NextRequest } from "next/server";

const SAFE_METHODS = new Set(["GET", "HEAD", "OPTIONS"]);

/**
 * Cross-site request forgery guard for every state-changing API call.
 * Session cookies are already SameSite=Strict; this is defence in depth that
 * also covers the public form, which has no session at all.
 *
 * A request is refused when the browser says it came from another site
 * (Origin mismatch or Sec-Fetch-Site: cross-site). Requests without either
 * header come from non-browser clients, which cannot carry a victim's cookies.
 */
export function middleware(request: NextRequest) {
  if (SAFE_METHODS.has(request.method)) return NextResponse.next();

  const origin = request.headers.get("origin");
  const fetchSite = request.headers.get("sec-fetch-site");
  const expected = expectedOrigins(request);

  let crossSite = fetchSite === "cross-site";
  if (origin && origin !== "null") {
    try {
      crossSite ||= !expected.has(new URL(origin).origin);
    } catch {
      crossSite = true;
    }
  } else if (origin === "null") {
    crossSite = true;
  }

  if (crossSite) {
    return NextResponse.json(
      { error: "This request could not be verified. Reload the page and try again." },
      { status: 403, headers: { "Cache-Control": "no-store" } },
    );
  }
  return NextResponse.next();
}

/**
 * The site's own origin. Behind a TLS-terminating proxy (the Cloudflare tunnel) the server itself is reached
 * over plain HTTP, so the scheme and host the visitor used come from X-Forwarded-Proto and Host. Only the
 * proxy can reach the website server in that setup, so these headers are trustworthy.
 */
function expectedOrigins(request: NextRequest): Set<string> {
  const origins = new Set([request.nextUrl.origin]);
  const host = request.headers.get("x-forwarded-host") || request.headers.get("host");
  const proto = request.headers.get("x-forwarded-proto")?.split(",")[0]?.trim();
  if (host && (proto === "https" || proto === "http")) {
    try {
      origins.add(new URL(`${proto}://${host}`).origin);
    } catch {
      // Malformed host header: only the URL's own origin is accepted.
    }
  }
  return origins;
}

export const config = {
  matcher: ["/api/:path*"],
};
