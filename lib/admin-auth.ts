import "server-only";
import { createHash, createHmac, randomBytes, timingSafeEqual } from "node:crypto";
import type { NextRequest, NextResponse } from "next/server";
import { isDatabaseConfigured, queryDatabase } from "../db/client";
import { hashPassword, verifyPassword } from "./password";
import { jsonError } from "./request";

// ── Session policy ───────────────────────────────────────────────────────────
/** Absolute lifetime: a session ends 8 hours after sign-in, however active. */
export const adminSessionSeconds = 60 * 60 * 8;
/** Idle timeout: a session unused for 2 hours is no longer accepted. */
const IDLE_TIMEOUT = "2 hours";
/** last_seen_at is refreshed at most this often, to avoid a write on every request. */
const TOUCH_INTERVAL = "5 minutes";

export type AdminIdentity = {
  /** Database user id, or null for the legacy and local-development identities. */
  id: string | null;
  email: string;
  fullName: string;
  roles: string[];
  permissions: string[];
  kind: "account" | "legacy" | "local-dev";
};

const secureCookies = () => process.env.NODE_ENV === "production";

/**
 * In production the cookie uses the __Host- prefix: the browser then refuses it
 * unless it is Secure, host-only and Path=/, which blocks subdomain cookie injection.
 */
export function adminCookieName() {
  return secureCookies() ? "__Host-dso_admin_session" : "dso_admin_session";
}

export function adminCookieOptions(maxAge = adminSessionSeconds) {
  return { httpOnly: true, secure: secureCookies(), sameSite: "strict" as const, path: "/", maxAge, priority: "high" as const };
}

/** Clear the current cookie and the pre-December-2026 cookie name. */
export function clearAdminCookies(response: NextResponse) {
  response.cookies.set(adminCookieName(), "", adminCookieOptions(0));
  if (adminCookieName() !== "dso_admin_session") {
    response.cookies.set("dso_admin_session", "", { httpOnly: true, secure: secureCookies(), sameSite: "strict", path: "/", maxAge: 0 });
  }
}

const hashToken = (token: string) => createHash("sha256").update(token).digest("hex");

/** Constant-time comparison that does not leak the length of either value. */
function safeEqual(left: string, right: string) {
  const a = createHash("sha256").update(left).digest();
  const b = createHash("sha256").update(right).digest();
  return timingSafeEqual(a, b) && left.length === right.length;
}

// ── Local-development bypass (opt-in, never deployable) ─────────────────────
let devBypassWarned = false;
/**
 * Lets a developer use the admin without signing in. Requires all of:
 * `next dev`, not running on Vercel (Production or Preview), and DSO_DEV_OPEN_ADMIN=true.
 */
export function isLocalDevBypassEnabled(env: NodeJS.ProcessEnv = process.env) {
  const enabled = env.NODE_ENV === "development" && !env.VERCEL && !env.VERCEL_ENV && env.DSO_DEV_OPEN_ADMIN === "true";
  if (enabled && !devBypassWarned && env === process.env) {
    console.warn("SECURITY: DSO_DEV_OPEN_ADMIN is on. Every admin route is open on this machine.");
    devBypassWarned = true;
  }
  return enabled;
}

const localDevIdentity: AdminIdentity = {
  id: null, email: "local-dev@dso.test", fullName: "Local Development Administrator", roles: ["owner"], permissions: [], kind: "local-dev",
};

// ── Legacy single-password sessions (only while no database is configured) ──
function legacySecret() {
  const secret = process.env.DSO_SESSION_SECRET || "";
  return secret.length >= 32 ? secret : null;
}

export function isLegacyPasswordModeEnabled() {
  return !isDatabaseConfigured() && Boolean(legacySecret() && process.env.DSO_ADMIN_PASSWORD);
}

function signLegacy(value: string, secret: string) {
  return createHmac("sha256", secret).update(value).digest("base64url");
}

export function createLegacyAdminSession() {
  const secret = legacySecret();
  if (!secret) throw new Error("DSO_SESSION_SECRET must be at least 32 characters.");
  const payload = Buffer.from(JSON.stringify({ exp: Math.floor(Date.now() / 1000) + adminSessionSeconds })).toString("base64url");
  return payload + "." + signLegacy(payload, secret);
}

function verifyLegacyAdminSession(token: string) {
  const secret = legacySecret();
  if (!isLegacyPasswordModeEnabled() || !secret) return false;
  const [payload, signature, extra] = token.split(".");
  if (!payload || !signature || extra !== undefined || !safeEqual(signature, signLegacy(payload, secret))) return false;
  try {
    const data = JSON.parse(Buffer.from(payload, "base64url").toString("utf8")) as { exp: number };
    return Number.isFinite(data.exp) && data.exp > Math.floor(Date.now() / 1000);
  } catch {
    return false;
  }
}

export function verifyLegacyPassword(password: string) {
  const expected = process.env.DSO_ADMIN_PASSWORD;
  return Boolean(isLegacyPasswordModeEnabled() && expected && safeEqual(password, expected));
}

const legacyIdentity: AdminIdentity = {
  id: null, email: "configured-admin@dso.local", fullName: "DSO Administrator", roles: ["owner"], permissions: [], kind: "legacy",
};

// ── Passwords ────────────────────────────────────────────────────────────────
export const hashAdminPassword = hashPassword;
export const verifyAdminPassword = verifyPassword;

// ── Database sessions ────────────────────────────────────────────────────────
export async function createAdminSession(userId: string) {
  const token = randomBytes(32).toString("base64url");
  await queryDatabase(
    "INSERT INTO public.admin_sessions (user_id, token_hash, expires_at) VALUES ($1, $2, now() + make_interval(secs => $3))",
    [userId, hashToken(token), adminSessionSeconds],
  );
  await queryDatabase("UPDATE public.admin_users SET last_login_at = now(), updated_at = now() WHERE id = $1", [userId]);
  // Housekeeping; harmless if migration 0004 is not applied yet.
  if (Math.random() < 0.1) void queryDatabase("SELECT public.dso_purge_security_records()").catch(() => undefined);
  return token;
}

type SessionRow = { session_id: string; id: string; email: string; full_name: string; stale: boolean; roles: string[]; permissions: string[] };

async function readDatabaseIdentity(token: string): Promise<AdminIdentity | null> {
  const result = await queryDatabase<SessionRow>(
    `SELECT s.id AS session_id, u.id, u.email, u.full_name,
            s.last_seen_at < now() - interval '${TOUCH_INTERVAL}' AS stale,
            COALESCE(array_agg(DISTINCT r.key) FILTER (WHERE r.key IS NOT NULL), '{}') AS roles,
            COALESCE(array_agg(DISTINCT p.key) FILTER (WHERE p.key IS NOT NULL), '{}') AS permissions
     FROM public.admin_sessions s
     JOIN public.admin_users u ON u.id = s.user_id
     LEFT JOIN public.user_roles ur ON ur.user_id = u.id
     LEFT JOIN public.roles r ON r.id = ur.role_id
     LEFT JOIN public.role_permissions rp ON rp.role_id = r.id
     LEFT JOIN public.permissions p ON p.id = rp.permission_id
     WHERE s.token_hash = $1
       AND s.expires_at > now()
       AND s.revoked_at IS NULL
       AND s.last_seen_at > now() - interval '${IDLE_TIMEOUT}'
       AND u.status = 'active'
     GROUP BY s.id, u.id`,
    [hashToken(token)],
  );
  const row = result.rows[0];
  if (!row) return null;
  if (row.stale) {
    void queryDatabase("UPDATE public.admin_sessions SET last_seen_at = now() WHERE id = $1", [row.session_id]).catch(() => undefined);
  }
  return { id: row.id, email: row.email, fullName: row.full_name, roles: row.roles, permissions: row.permissions, kind: "account" };
}

function sessionToken(request: NextRequest) {
  const token = request.cookies.get(adminCookieName())?.value;
  // Tokens are 43 base64url characters; legacy tokens are a little longer. Reject anything odd early.
  return token && token.length <= 512 ? token : null;
}

// One lookup per request, however many checks a route performs.
const identityCache = new WeakMap<NextRequest, Promise<AdminIdentity | null>>();

async function resolveIdentity(request: NextRequest): Promise<AdminIdentity | null> {
  if (isLocalDevBypassEnabled()) return localDevIdentity;
  const token = sessionToken(request);
  if (!token) return null;
  if (!isDatabaseConfigured()) return verifyLegacyAdminSession(token) ? legacyIdentity : null;
  try {
    return await readDatabaseIdentity(token);
  } catch (error) {
    console.error("Administrator session lookup failed", { code: (error as { code?: string }).code ?? "unknown" });
    return null;
  }
}

export function getAdminSession(request: NextRequest): Promise<AdminIdentity | null> {
  let pending = identityCache.get(request);
  if (!pending) {
    pending = resolveIdentity(request);
    identityCache.set(request, pending);
  }
  return pending;
}

export function identityHasPermission(identity: AdminIdentity, permission: string) {
  return identity.roles.includes("owner") || identity.permissions.includes(permission);
}

export async function verifyAdminSession(request: NextRequest): Promise<boolean> {
  return Boolean(await getAdminSession(request));
}

export async function hasAdminPermission(request: NextRequest, permission: string): Promise<boolean> {
  const identity = await getAdminSession(request);
  return Boolean(identity && identityHasPermission(identity, permission));
}

/**
 * Route guard. Returns the identity, or a ready 401 (not signed in) / 403 (signed in, not allowed) response.
 *
 *   const auth = await requireAdmin(request, "content.publish");
 *   if ("response" in auth) return auth.response;
 */
export async function requireAdmin(
  request: NextRequest,
  permission: string,
  message = "You do not have permission to perform this action.",
): Promise<{ identity: AdminIdentity; actorId: string | null } | { response: NextResponse }> {
  const identity = await getAdminSession(request);
  if (!identity) return { response: jsonError("Sign in with an authorised administrator account.", 401) };
  if (!identityHasPermission(identity, permission)) return { response: jsonError(message, 403) };
  return { identity, actorId: identity.kind === "account" ? identity.id : null };
}

export async function revokeAdminSession(request: NextRequest) {
  const token = sessionToken(request);
  if (!token || !isDatabaseConfigured()) return;
  await queryDatabase("UPDATE public.admin_sessions SET revoked_at = now() WHERE token_hash = $1 AND revoked_at IS NULL", [hashToken(token)]);
}

// ── Owner activation ─────────────────────────────────────────────────────────
export function ownerEmail() {
  return (process.env.DSO_OWNER_EMAIL || "info.divinesymphonyorchestra@gmail.com").trim().toLowerCase();
}

export function verifyOwnerSetupToken(token: string) {
  const expected = process.env.DSO_OWNER_SETUP_TOKEN;
  // Short tokens are guessable; refuse to run activation with one.
  if (!expected || expected.length < 32 || !token || token.length > 512) return false;
  return safeEqual(token, expected);
}
