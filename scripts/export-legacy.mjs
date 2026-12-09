#!/usr/bin/env node
/**
 * One-time export of the old Supabase database and Vercel Blob store, for import into the Laravel API.
 * READ-ONLY: the database is read in a READ ONLY transaction and Blob objects are only listed and downloaded.
 *
 *   node --env-file=.env.legacy scripts/export-legacy.mjs .local/legacy-export/<name>
 *
 * Environment (keep these in a separate, git-ignored file such as .env.legacy, not .env.local):
 *   LEGACY_DATABASE_URL           Postgres connection string (a read-only user is best).
 *   LEGACY_DATABASE_CA_CERT       PEM CA certificate; required for any non-local database.
 *   LEGACY_DATABASE_SSL=disable   Only for a database on this machine.
 *   LEGACY_BLOB_READ_WRITE_TOKEN  Optional. Vercel Blob token; without it only the database is exported.
 *
 * The output folder holds personal data (form submissions, admin emails). Keep it out of git and delete it
 * once the import is verified.
 */
import { createHash, X509Certificate } from "node:crypto";
import { createWriteStream, existsSync, mkdirSync, readdirSync, writeFileSync } from "node:fs";
import { dirname, join, resolve } from "node:path";
import { Readable } from "node:stream";
import { pipeline } from "node:stream/promises";
import pg from "pg";

const TABLES = [
  // admin_sessions and security_rate_limits are deliberately left behind: everyone signs in again.
  "roles", "permissions", "role_permissions", "admin_users", "user_roles",
  "content_entries", "content_revisions", "media_assets", "media_usage",
  "people_instrument_groups", "people_instruments", "people_musicians", "people_musician_instruments",
  "people_leadership_assignments", "people_record_revisions", "people_alumni", "people_contributors",
  "audit_events", "site_settings",
];
const BLOB_PREFIXES = ["cms/", "media/"];
const SAFE_BLOB_PATH = /^(cms|media)\/[A-Za-z0-9._-]+(\/[A-Za-z0-9._-]+)*$/;
const LOOPBACK = new Set(["localhost", "127.0.0.1", "::1", "[::1]"]);

const fail = (message) => { console.error(`Export stopped: ${message}`); process.exit(1); };

const outArg = process.argv[2];
if (!outArg) fail("give an output folder, e.g. .local/legacy-export/production-2026-12-10");
const out = resolve(outArg);
if (existsSync(out) && readdirSync(out).length) fail(`${out} is not empty. Use a new folder for each export.`);
mkdirSync(out, { recursive: true });

function sslOptions(url) {
  const local = LOOPBACK.has(url.hostname);
  if (process.env.LEGACY_DATABASE_SSL === "disable") {
    if (!local) fail("LEGACY_DATABASE_SSL=disable is only allowed for a database on this machine.");
    return false;
  }
  const ca = process.env.LEGACY_DATABASE_CA_CERT?.replace(/\\n/g, "\n").trim();
  if (!ca) fail("LEGACY_DATABASE_CA_CERT is required for a remote database (TLS is always verified).");
  try {
    if (!new X509Certificate(ca).ca) fail("LEGACY_DATABASE_CA_CERT is not a CA certificate.");
  } catch {
    fail("LEGACY_DATABASE_CA_CERT is not a valid PEM certificate.");
  }
  return { ca, rejectUnauthorized: true };
}

function plain(value) {
  if (value instanceof Date) return value.toISOString();
  if (Array.isArray(value)) return value.map(plain);
  if (value && typeof value === "object") return Object.fromEntries(Object.entries(value).map(([k, v]) => [k, plain(v)]));
  return value;
}

async function exportDatabase(manifest) {
  const raw = process.env.LEGACY_DATABASE_URL;
  if (!raw) fail("LEGACY_DATABASE_URL is not set.");
  let url;
  try { url = new URL(raw); } catch { fail("LEGACY_DATABASE_URL is not a valid URL."); }
  url.searchParams.delete("sslmode"); // TLS is configured explicitly below.
  const client = new pg.Client({ connectionString: url.toString(), ssl: sslOptions(url), application_name: "dso-legacy-export" });
  await client.connect();
  const tables = {};
  try {
    await client.query("BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY");
    const present = new Set((await client.query(
      "SELECT table_name FROM information_schema.tables WHERE table_schema = 'public'",
    )).rows.map((r) => r.table_name));
    for (const table of TABLES) {
      if (!present.has(table)) { manifest.warnings.push(`Table ${table} does not exist in the source; skipped.`); continue; }
      const { rows } = await client.query(`SELECT * FROM public."${table}" ORDER BY 1`);
      tables[table] = rows.map(plain);
      manifest.tables[table] = rows.length;
    }
    await client.query("COMMIT");
  } finally {
    await client.end().catch(() => undefined);
  }
  writeFileSync(join(out, "database.json"), JSON.stringify({ tables }, null, 1));
}

async function exportBlobs(manifest) {
  const token = process.env.LEGACY_BLOB_READ_WRITE_TOKEN;
  if (!token) { manifest.warnings.push("LEGACY_BLOB_READ_WRITE_TOKEN not set: Blob content and media files were not exported."); return; }
  const { list, get } = await import("@vercel/blob");
  for (const prefix of BLOB_PREFIXES) {
    let cursor;
    do {
      const page = await list({ prefix, cursor, limit: 1000, token });
      for (const blob of page.blobs) {
        if (!SAFE_BLOB_PATH.test(blob.pathname) || blob.pathname.includes("..")) {
          manifest.warnings.push(`Skipped Blob object with an unexpected name: ${JSON.stringify(blob.pathname).slice(0, 200)}`);
          continue;
        }
        const result = await get(blob.pathname, { access: "private", token, useCache: false });
        if (!result || result.statusCode !== 200) { manifest.warnings.push(`Could not download ${blob.pathname}.`); continue; }
        const target = join(out, "blobs", ...blob.pathname.split("/"));
        mkdirSync(dirname(target), { recursive: true });
        const hash = createHash("sha256");
        let size = 0;
        const counted = Readable.fromWeb(result.stream).on("data", (chunk) => { hash.update(chunk); size += chunk.length; });
        await pipeline(counted, createWriteStream(target, { flags: "wx" }));
        manifest.blobs.push({ pathname: blob.pathname, size, sha256: hash.digest("hex"), contentType: result.blob.contentType, uploadedAt: plain(blob.uploadedAt) });
      }
      cursor = page.hasMore ? page.cursor : undefined;
    } while (cursor);
  }
}

const manifest = { format: "dso-legacy-export/1", exportedAt: new Date().toISOString(), tables: {}, blobs: [], warnings: [] };
try {
  await exportDatabase(manifest);
  await exportBlobs(manifest);
} catch (error) {
  // Connection strings can appear in driver errors; print only the class and code.
  fail(`${error?.constructor?.name || "Error"}${error?.code ? ` (${error.code})` : ""}: ${String(error?.message || "").replace(/postgres(ql)?:\/\/\S+/gi, "[connection string]").slice(0, 300)}`);
}
writeFileSync(join(out, "manifest.json"), JSON.stringify(manifest, null, 2));
console.log(`Exported to ${out}`);
for (const [table, count] of Object.entries(manifest.tables)) console.log(`  ${table.padEnd(32)} ${count}`);
console.log(`  Blob files                       ${manifest.blobs.length}`);
for (const warning of manifest.warnings) console.log(`  ! ${warning}`);
