import { afterEach, describe, expect, it, vi } from "vitest";
import { NextRequest } from "next/server";

const env = (values: Record<string, string | undefined>) => ({ ...values }) as unknown as NodeJS.ProcessEnv;

afterEach(() => {
  vi.unstubAllEnvs();
  vi.resetModules();
});

describe("local development bypass", () => {
  it("is off unless explicitly requested in next dev off Vercel", async () => {
    const { isLocalDevBypassEnabled } = await import("../lib/admin-auth");
    expect(isLocalDevBypassEnabled(env({ NODE_ENV: "development" }))).toBe(false);
    expect(isLocalDevBypassEnabled(env({ NODE_ENV: "development", DSO_DEV_OPEN_ADMIN: "true" }))).toBe(true);
  });

  it("can never be enabled on Vercel Preview or Production, or in a production build", async () => {
    const { isLocalDevBypassEnabled } = await import("../lib/admin-auth");
    expect(isLocalDevBypassEnabled(env({ NODE_ENV: "development", DSO_DEV_OPEN_ADMIN: "true", VERCEL: "1" }))).toBe(false);
    expect(isLocalDevBypassEnabled(env({ NODE_ENV: "development", DSO_DEV_OPEN_ADMIN: "true", VERCEL_ENV: "preview" }))).toBe(false);
    expect(isLocalDevBypassEnabled(env({ NODE_ENV: "production", DSO_DEV_OPEN_ADMIN: "true" }))).toBe(false);
  });
});

describe("unauthenticated requests", () => {
  it("are refused with 401 when there is no session cookie", async () => {
    vi.stubEnv("NODE_ENV", "production");
    vi.stubEnv("VERCEL_ENV", "preview");
    vi.stubEnv("DATABASE_URL", "");
    vi.stubEnv("POSTGRES_URL", "");
    const { requireAdmin } = await import("../lib/admin-auth");
    const result = await requireAdmin(new NextRequest("https://dso.example/api/admin/homepage"), "content.publish");
    expect("response" in result && result.response.status).toBe(401);
  });

  it("do not accept a forged legacy cookie", async () => {
    vi.stubEnv("NODE_ENV", "production");
    vi.stubEnv("DATABASE_URL", "");
    vi.stubEnv("POSTGRES_URL", "");
    vi.stubEnv("DSO_SESSION_SECRET", "x".repeat(40));
    vi.stubEnv("DSO_ADMIN_PASSWORD", "a long legacy password");
    const { getAdminSession, createLegacyAdminSession } = await import("../lib/admin-auth");
    const valid = createLegacyAdminSession();
    const forged = valid.split(".")[0] + ".AAAA";
    const withCookie = (value: string) =>
      new NextRequest("https://dso.example/api/admin/homepage", { headers: { cookie: `__Host-dso_admin_session=${value}` } });
    expect(await getAdminSession(withCookie(forged))).toBeNull();
    expect((await getAdminSession(withCookie(valid)))?.kind).toBe("legacy");
  });
});

describe("owner setup token", () => {
  it("refuses short configured tokens and wrong tokens", async () => {
    vi.stubEnv("DSO_OWNER_SETUP_TOKEN", "too-short");
    let mod = await import("../lib/admin-auth");
    expect(mod.verifyOwnerSetupToken("too-short")).toBe(false);

    vi.resetModules();
    const token = "t".repeat(48);
    vi.stubEnv("DSO_OWNER_SETUP_TOKEN", token);
    mod = await import("../lib/admin-auth");
    expect(mod.verifyOwnerSetupToken(token)).toBe(true);
    expect(mod.verifyOwnerSetupToken(token + "x")).toBe(false);
    expect(mod.verifyOwnerSetupToken("")).toBe(false);
  });
});
