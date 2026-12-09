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
  const expected = request.nextUrl.origin;

  let crossSite = fetchSite === "cross-site";
  if (origin && origin !== "null") {
    try {
      crossSite ||= new URL(origin).origin !== expected;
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

export const config = {
  matcher: ["/api/:path*"],
};
