import "server-only";
import { NextResponse, type NextRequest } from "next/server";
import { clientIp } from "./request";

/**
 * Server-side client for the DSO Laravel API (backend/).
 *
 * The browser only ever talks to this Next.js site. Admin and form requests are forwarded to Laravel
 * with the shared X-DSO-Proxy-Secret header, the visitor's IP, and only the cookies and headers the API needs.
 * Public pages read published content from Laravel's /api/public endpoints.
 */

const REQUEST_HEADERS = ["content-type", "origin", "sec-fetch-site", "user-agent", "accept"];
const RESPONSE_HEADERS = [
  "content-type", "cache-control", "retry-after", "clear-site-data", "content-disposition",
  "content-security-policy", "x-robots-tag",
];
const ADMIN_COOKIES = ["__Host-dso_admin_session", "dso_admin_session"];
const TIMEOUT_MS = 20_000;

export class BackendUnavailableError extends Error {
  constructor(readonly status: number, message = "The DSO backend could not be reached.") {
    super(message);
    this.name = "BackendUnavailableError";
  }
}

export function backendBaseUrl(): string {
  const url = process.env.DSO_BACKEND_URL || (process.env.NODE_ENV === "production" ? "" : "http://127.0.0.1:8000");
  if (!url) throw new BackendUnavailableError(503, "DSO_BACKEND_URL is not configured.");
  return url.replace(/\/+$/, "");
}

function baseHeaders(): Headers {
  const headers = new Headers({ accept: "application/json" });
  const secret = process.env.DSO_PROXY_SECRET;
  if (secret) headers.set("x-dso-proxy-secret", secret);
  return headers;
}

/** Only the administrator session cookie is forwarded; any other cookies stay with the website. */
function adminCookieHeader(request: NextRequest): string | null {
  const parts = ADMIN_COOKIES
    .map(name => request.cookies.get(name))
    .filter((cookie): cookie is NonNullable<typeof cookie> => Boolean(cookie?.value))
    .map(cookie => `${cookie.name}=${cookie.value}`);
  return parts.length ? parts.join("; ") : null;
}

export function forwardedHeaders(request: NextRequest): Headers {
  const headers = baseHeaders();
  for (const name of REQUEST_HEADERS) {
    const value = request.headers.get(name);
    if (value) headers.set(name, value);
  }
  const cookie = adminCookieHeader(request);
  if (cookie) headers.set("cookie", cookie);
  headers.set("x-forwarded-for", clientIp(request));
  headers.set("x-forwarded-proto", request.nextUrl.protocol.replace(":", ""));
  return headers;
}

async function call(url: string, init: RequestInit): Promise<Response> {
  try {
    return await fetch(url, { ...init, cache: "no-store", redirect: "manual", signal: AbortSignal.timeout(TIMEOUT_MS) });
  } catch (error) {
    console.error("DSO backend request failed", { path: new URL(url).pathname, name: (error as Error)?.name });
    throw new BackendUnavailableError(503);
  }
}

/** Forwards the incoming request to the same path on Laravel and relays the answer, including Set-Cookie. */
export async function proxyToBackend(request: NextRequest, path = request.nextUrl.pathname): Promise<NextResponse> {
  const method = request.method.toUpperCase();
  const hasBody = !["GET", "HEAD"].includes(method);
  let upstream: Response;
  try {
    upstream = await call(backendBaseUrl() + path + request.nextUrl.search, {
      method,
      headers: forwardedHeaders(request),
      body: hasBody ? await request.arrayBuffer() : undefined,
    });
  } catch {
    return NextResponse.json({ error: "The service is temporarily unavailable. Please try again shortly." }, { status: 503, headers: { "Cache-Control": "no-store" } });
  }
  return relay(upstream);
}

export function relay(upstream: Response): NextResponse {
  const headers = new Headers();
  for (const name of RESPONSE_HEADERS) {
    const value = upstream.headers.get(name);
    if (value) headers.set(name, value);
  }
  for (const cookie of upstream.headers.getSetCookie()) headers.append("set-cookie", cookie);
  return new NextResponse(upstream.body, { status: upstream.status, headers });
}

/** Reads JSON from Laravel as the signed-in administrator making `request`. 404 → null. */
export async function adminGet<T>(request: NextRequest, path: string): Promise<{ status: number; data: T | null; error?: string }> {
  const response = await call(backendBaseUrl() + path, { headers: forwardedHeaders(request) });
  if (response.status === 404) return { status: 404, data: null };
  const body = await response.json().catch(() => null) as (T & { error?: string }) | null;
  if (!response.ok) return { status: response.status, data: null, error: body?.error };
  return { status: response.status, data: body };
}

/** Reads public JSON from Laravel. Returns null for 404; throws BackendUnavailableError otherwise. */
export async function publicGet<T>(path: string): Promise<T | null> {
  const response = await call(backendBaseUrl() + path, { headers: baseHeaders() });
  if (response.status === 404) return null;
  if (!response.ok) throw new BackendUnavailableError(response.status);
  return await response.json() as T;
}
