import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { NextRequest } from "next/server";
import { forwardedHeaders, proxyToBackend, publicGet } from "../lib/backend-api";

const env = { ...process.env };
beforeEach(() => {
  process.env.DSO_BACKEND_URL = "http://backend.test/";
  process.env.DSO_PROXY_SECRET = "shared-secret";
});
afterEach(() => {
  process.env = { ...env };
  vi.unstubAllGlobals();
});

const browserRequest = (method = "GET", init: { body?: string; headers?: Record<string, string> } = {}) =>
  new NextRequest("https://dso.example/api/admin/people/musicians?id=abc", {
    method,
    body: init.body,
    headers: {
      cookie: "dso_admin_session=token123; analytics=track-me; other=1",
      "x-forwarded-for": "203.0.113.9, 10.0.0.1",
      authorization: "Bearer from-browser",
      "x-dso-proxy-secret": "forged",
      origin: "https://dso.example",
      ...init.headers,
    },
  });

describe("forwarded headers", () => {
  it("sends only the admin cookie, the real client IP and the server's own secret", () => {
    const headers = forwardedHeaders(browserRequest());
    expect(headers.get("cookie")).toBe("dso_admin_session=token123");
    expect(headers.get("x-forwarded-for")).toBe("203.0.113.9");
    expect(headers.get("x-dso-proxy-secret")).toBe("shared-secret");
    expect(headers.get("authorization")).toBeNull();
    expect(headers.get("origin")).toBe("https://dso.example");
  });
});

describe("client IP", () => {
  it("prefers the address Cloudflare reports", () => {
    const headers = forwardedHeaders(browserRequest("GET", { headers: { "cf-connecting-ip": "198.51.100.7" } }));
    expect(headers.get("x-forwarded-for")).toBe("198.51.100.7");
  });
});

describe("proxyToBackend", () => {
  it("forwards method, path, query and body, and relays status, cookies and safe headers", async () => {
    const fetchMock = vi.fn(async () => new Response('{"ok":true}', {
      status: 201,
      headers: [
        ["content-type", "application/json"],
        ["set-cookie", "dso_admin_session=new; Path=/; HttpOnly"],
        ["x-powered-by", "PHP"],
        ["retry-after", "30"],
      ],
    }));
    vi.stubGlobal("fetch", fetchMock);
    const response = await proxyToBackend(browserRequest("PATCH", { body: '{"name":"x"}', headers: { "content-type": "application/json" } }));
    const [url, init] = fetchMock.mock.calls[0] as unknown as [string, RequestInit];
    expect(url).toBe("http://backend.test/api/admin/people/musicians?id=abc");
    expect(init.method).toBe("PATCH");
    expect(new TextDecoder().decode(init.body as ArrayBuffer)).toBe('{"name":"x"}');
    expect(response.status).toBe(201);
    expect(response.headers.get("set-cookie")).toContain("dso_admin_session=new");
    expect(response.headers.get("retry-after")).toBe("30");
    expect(response.headers.get("x-powered-by")).toBeNull();
  });

  it("answers 503 without details when the backend is down", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => { throw new TypeError("connect ECONNREFUSED 10.1.2.3:8000"); }));
    vi.spyOn(console, "error").mockImplementation(() => undefined);
    const response = await proxyToBackend(browserRequest());
    expect(response.status).toBe(503);
    expect(JSON.stringify(await response.json())).not.toContain("10.1.2.3");
  });
});

describe("publicGet", () => {
  it("returns null for missing content and sends no cookies", async () => {
    const fetchMock = vi.fn(async () => new Response('{"missing":true}', { status: 404 }));
    vi.stubGlobal("fetch", fetchMock);
    expect(await publicGet("/api/public/content/homepage")).toBeNull();
    const [, init] = fetchMock.mock.calls[0] as unknown as [string, RequestInit];
    expect(new Headers(init.headers).get("cookie")).toBeNull();
  });
});
