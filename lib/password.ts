// Password hashing for DSO administrator accounts.
// Plain TypeScript with erasable types only, so Node can also load it directly
// from scripts (scripts/local-db.mjs) without a build step.
import { randomBytes, scrypt as scryptCallback, timingSafeEqual, type ScryptOptions } from "node:crypto";

// OWASP Password Storage Cheat Sheet minimum for scrypt: N=2^17, r=8, p=1.
const CURRENT = { ln: 17, r: 8, p: 1 } as const;
// Hashes written before December 2026 used Node's defaults (N=2^14, r=8, p=1).
const LEGACY = { ln: 14, r: 8, p: 1 } as const;
const KEY_LENGTH = 64;
const MAX_LN = 20;

export const PASSWORD_MIN_LENGTH = 12;
export const PASSWORD_MAX_LENGTH = 256;

function derive(password: string, salt: Buffer, keyLength: number, params: { ln: number; r: number; p: number }) {
  const N = 2 ** params.ln;
  const options: ScryptOptions = { N, r: params.r, p: params.p, maxmem: 256 * N * params.r + 1024 * 1024 };
  return new Promise<Buffer>((resolve, reject) => {
    scryptCallback(password.normalize("NFKC"), salt, keyLength, options, (error, key) => (error ? reject(error) : resolve(key)));
  });
}

export async function hashPassword(password: string): Promise<string> {
  const salt = randomBytes(16);
  const key = await derive(password, salt, KEY_LENGTH, CURRENT);
  return `scrypt$ln=${CURRENT.ln},r=${CURRENT.r},p=${CURRENT.p}$${salt.toString("base64url")}$${key.toString("base64url")}`;
}

type Parsed = { params: { ln: number; r: number; p: number }; salt: Buffer; key: Buffer; legacy: boolean };

function parse(encoded: string): Parsed | null {
  if (encoded.startsWith("scrypt$")) {
    const [, paramText, saltText, keyText] = encoded.split("$");
    const match = /^ln=(\d{1,2}),r=(\d{1,2}),p=(\d{1,2})$/.exec(paramText || "");
    if (!match || !saltText || !keyText) return null;
    const params = { ln: Number(match[1]), r: Number(match[2]), p: Number(match[3]) };
    if (params.ln < 10 || params.ln > MAX_LN || params.r < 1 || params.p < 1) return null;
    return { params, salt: Buffer.from(saltText, "base64url"), key: Buffer.from(keyText, "base64url"), legacy: false };
  }
  // Original format: scrypt:<salt>:<hash> with Node's default cost.
  const [scheme, saltText, keyText] = encoded.split(":");
  if (scheme !== "scrypt" || !saltText || !keyText) return null;
  return { params: LEGACY, salt: Buffer.from(saltText, "base64url"), key: Buffer.from(keyText, "base64url"), legacy: true };
}

export async function verifyPassword(password: string, encoded: string): Promise<{ valid: boolean; needsRehash: boolean }> {
  const parsed = parse(encoded);
  if (!parsed || parsed.key.length < 16) return { valid: false, needsRehash: false };
  try {
    // The legacy format hashed the raw string; keep that for old hashes.
    const actual = parsed.legacy
      ? await new Promise<Buffer>((resolve, reject) =>
          scryptCallback(password, parsed.salt, parsed.key.length, (error, key) => (error ? reject(error) : resolve(key))))
      : await derive(password, parsed.salt, parsed.key.length, parsed.params);
    const valid = actual.length === parsed.key.length && timingSafeEqual(actual, parsed.key);
    const needsRehash = valid && (parsed.legacy || parsed.params.ln < CURRENT.ln || parsed.params.r !== CURRENT.r);
    return { valid, needsRehash };
  } catch {
    return { valid: false, needsRehash: false };
  }
}

let dummyHash: Promise<string> | undefined;
/** Burn the same CPU time as a real check so unknown emails are not revealed by timing. */
export async function verifyAgainstDummy(password: string): Promise<void> {
  dummyHash ??= hashPassword(randomBytes(16).toString("hex"));
  await verifyPassword(password, await dummyHash);
}

const COMMON = new Set([
  "password1234", "password12345", "123456789012", "qwertyuiopas", "administrator", "letmein12345",
  "welcome12345", "divinesymphony", "dsoorchestra", "orchestra123", "changeme1234",
]);

/** Returns an error message, or null when the password is acceptable. */
export function checkPasswordPolicy(password: string, context: { email?: string; name?: string } = {}): string | null {
  if (password.length < PASSWORD_MIN_LENGTH) return `Choose a password with at least ${PASSWORD_MIN_LENGTH} characters.`;
  if (password.length > PASSWORD_MAX_LENGTH) return `Passwords can be at most ${PASSWORD_MAX_LENGTH} characters.`;
  const lower = password.toLowerCase();
  if (COMMON.has(lower) || /^(.)\1+$/.test(password)) return "That password is too easy to guess. Choose a longer, less common phrase.";
  const local = context.email?.split("@")[0]?.toLowerCase();
  if ((local && local.length >= 4 && lower.includes(local)) || (context.name && lower === context.name.toLowerCase())) {
    return "The password must not contain your email name or display name.";
  }
  return null;
}
