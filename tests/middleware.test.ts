import { describe, expect, it } from "vitest";
import { NextRequest } from "next/server";
import { middleware } from "../middleware";

const request = (method: string, headers: Record<string, string> = {}) =>
  new NextRequest("https://dso.example/api/admin/homepage", { method, headers });

describe("cross-site request guard", () => {
  it("lets reads through", () => {
    expect(middleware(request("GET", { origin: "https://evil.example" })).status).toBe(200);
  });

  it("allows same-origin writes", () => {
    expect(middleware(request("PUT", { origin: "https://dso.example", "sec-fetch-site": "same-origin" })).status).toBe(200);
  });

  it("accepts the public HTTPS origin behind a TLS-terminating proxy", () => {
    const proxied = new NextRequest("http://0.0.0.0:3000/api/admin/login", {
      method: "POST",
      headers: { origin: "https://dso.example", host: "dso.example", "x-forwarded-proto": "https", "sec-fetch-site": "same-origin" },
    });
    expect(middleware(proxied).status).toBe(200);
    const forged = new NextRequest("http://0.0.0.0:3000/api/admin/login", {
      method: "POST",
      headers: { origin: "https://evil.example", host: "dso.example", "x-forwarded-proto": "https" },
    });
    expect(middleware(forged).status).toBe(403);
  });

  it("blocks writes from another origin", () => {
    expect(middleware(request("POST", { origin: "https://evil.example" })).status).toBe(403);
    expect(middleware(request("POST", { origin: "https://dso.example.evil.example" })).status).toBe(403);
    expect(middleware(request("DELETE", { origin: "null" })).status).toBe(403);
  });

  it("blocks writes the browser labels cross-site even without Origin", () => {
    expect(middleware(request("PATCH", { "sec-fetch-site": "cross-site" })).status).toBe(403);
  });

  it("allows non-browser clients that send neither header", () => {
    expect(middleware(request("POST")).status).toBe(200);
  });
});
