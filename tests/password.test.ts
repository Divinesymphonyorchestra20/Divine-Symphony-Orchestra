import { describe, expect, it } from "vitest";
import { randomBytes, scrypt } from "node:crypto";
import { checkPasswordPolicy, hashPassword, verifyPassword } from "../lib/password";

describe("password hashing", () => {
  it("hashes with the current scrypt cost and verifies", async () => {
    const hash = await hashPassword("correct horse battery staple");
    expect(hash).toMatch(/^scrypt\$ln=17,r=8,p=1\$/);
    expect(await verifyPassword("correct horse battery staple", hash)).toEqual({ valid: true, needsRehash: false });
    expect((await verifyPassword("wrong horse battery staple", hash)).valid).toBe(false);
  });

  it("uses a fresh salt every time", async () => {
    expect(await hashPassword("same password here")).not.toBe(await hashPassword("same password here"));
  });

  it("still accepts the original scrypt:salt:hash format and flags it for rehash", async () => {
    const salt = randomBytes(16);
    const key = await new Promise<Buffer>((resolve, reject) =>
      scrypt("legacy-password-1", salt, 64, (error, derived) => (error ? reject(error) : resolve(derived))));
    const legacy = `scrypt:${salt.toString("base64url")}:${key.toString("base64url")}`;
    expect(await verifyPassword("legacy-password-1", legacy)).toEqual({ valid: true, needsRehash: true });
    expect((await verifyPassword("legacy-password-2", legacy)).valid).toBe(false);
  });

  it("rejects malformed or tampered hashes without throwing", async () => {
    for (const bad of ["", "plain", "scrypt$ln=99,r=8,p=1$a$b", "scrypt$ln=17$x$y", "bcrypt:abc:def"]) {
      expect((await verifyPassword("anything at all", bad)).valid).toBe(false);
    }
  });
});

describe("password policy", () => {
  it("enforces length, common passwords and personal information", () => {
    expect(checkPasswordPolicy("short")).toMatch(/at least 12/);
    expect(checkPasswordPolicy("password1234")).toMatch(/too easy/);
    expect(checkPasswordPolicy("aaaaaaaaaaaaaaa")).toMatch(/too easy/);
    expect(checkPasswordPolicy("my-owner.name-2026", { email: "owner.name@example.org" })).toMatch(/email name/);
    expect(checkPasswordPolicy("a long and unusual passphrase", { email: "owner@example.org" })).toBeNull();
  });
});
