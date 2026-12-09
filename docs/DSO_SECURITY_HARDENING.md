# DSO Security Hardening, Database Revamp and Local Development

> **Retired (December 2026):** this describes the old Supabase/Vercel Blob backend, which has been replaced by the Laravel API on MySQL. See [DSO_LARAVEL_BACKEND.md](DSO_LARAVEL_BACKEND.md). Kept for history.

**Date:** 9 December 2026
**Scope:** Repository changes only. Nothing in this batch touched the Supabase Production database, Vercel settings, environment secrets or live content.
**Builds on:** [Technical Reconnaissance and Security Report (8 December 2026)](website/DSO_Technical_Reconnaissance_and_Security_Report_2026-12-08.md)

## 1. Summary of changes

| Area | Before | After |
|---|---|---|
| Preview / local admin access | Every admin route open without sign-in in local dev **and Vercel Preview** | Sign-in required everywhere. Optional local-only bypass (`DSO_DEV_OPEN_ADMIN=true`) is refused on Vercel and in production builds |
| Login abuse | No throttling | Per-IP (10 / 15 min) and per-account (5 / 15 min) limits shared across serverless instances, plus a 15-minute account lock after 5 failures |
| User enumeration | Unknown emails answered faster (no hash computed) | Dummy hash check keeps timing the same; identical error text |
| Password hashing | scrypt N=2^14 | scrypt N=2^17, r=8, p=1 (OWASP minimum). Old hashes still work and are upgraded on next sign-in |
| Password policy | Length ≥ 12 | Length 12–256, common-password and email-name checks |
| Sessions | 8 h absolute | 8 h absolute **and** 2 h idle timeout; `__Host-` cookie in production; expired rows purged |
| Legacy shared-password cookie | Accepted even when the database was configured | Accepted only when no database is configured; secret must be ≥ 32 chars |
| Owner setup token | Any length; plain comparison | Must be ≥ 32 chars; constant-time comparison; attempts rate-limited and audited |
| CSRF | SameSite cookies; Origin check on one route | Middleware rejects cross-site writes to every `/api/*` route |
| Security headers | None | CSP, HSTS, X-Frame-Options, nosniff, Referrer-Policy, Permissions-Policy, COOP; `X-Powered-By` removed; admin pages `noindex` + `no-store` |
| Media uploads | Trusted the browser's file type | File type detected from the bytes (blocks SVG/HTML disguised as images); per-admin upload limit; uploader recorded |
| Media delivery | Path not normalised; DB error → 500 | `..` and empty segments rejected; fails closed if status unknown; sandbox CSP on served files |
| Public application form | Origin check, honeypot | Plus per-IP limit (5 / hour), real byte limit on the body, control-character stripping |
| Audit attribution | Bypass/legacy identities could pass non-UUID ids | Only real accounts are recorded as actors; login success/failure is audited with hashed IP/email |
| Error responses | Some returned raw error messages | Upload and auth routes return generic messages; details stay in server logs |
| Dependencies | 11 known vulnerabilities (6 high) | 0 (`next` 15.5.29, `drizzle-orm` 0.45.4, overrides for `postcss`, `zod`, `esbuild`); unused `postgres` package removed |
| Content seeding race | Concurrent first loads each wrote a revision (28 duplicates observed locally) | First writer wins; others skip |
| Quality gates | None | `npm test` (Vitest, 17 tests), CI workflow: audit, typecheck, tests, build |

## 2. Database migration 0004 (`db/migrations/0004_security_hardening.sql`)

Idempotent and safe on a database that already ran Supabase's ad-hoc `secure_shared_admin_tables` migration.

1. RLS enabled on the 12 shared tables (repeats what Production already has, so new databases match it).
2. New table `security_rate_limits` (hashed bucket keys only; no IPs or emails).
3. `admin_users`: `failed_login_count`, `locked_until`, `password_changed_at`.
4. Revokes `anon` / `authenticated` access on the shared tables and DSO functions.
5. Missing foreign-key indexes.
6. Status `CHECK` constraints, added `NOT VALID` so existing rows are not checked.
7. `updated_at` trigger on every table with that column.
8. `dso_purge_security_records(interval)`: deletes sessions that expired or were revoked more than 30 days ago, and stale rate-limit buckets. Active sessions are never touched.
9. **Least-privilege role `dso_app`** (NOLOGIN group role):
   - read-only on roles, permissions, role assignments;
   - `SELECT, INSERT` only on `audit_events`, `content_revisions`, `people_record_revisions` (append-only history);
   - `SELECT, UPDATE` on `admin_users` (cannot create or delete accounts);
   - normal read/write on content, media, People and session tables;
   - an RLS policy `dso_app_access` on every table, so the role works without `BYPASSRLS`.

Verification: `db/verification/0004_verify_security_hardening.sql`. Rollback: `db/rollbacks/0004_security_hardening.down.sql`.

The application code tolerates 0004 not being applied yet (rate limits fall back to per-instance memory with a logged warning; lockout is skipped), so deploying the code first does not break sign-in. Apply 0004 promptly afterwards: without it the login protection is weaker.

## 3. Production rollout — requires the Owner's approval

None of these steps has been performed. Each needs explicit approval under the boundaries in section 12 of the 8 December report.

1. **Review and apply migration 0004** to the Production database (`dso-website-dev`) after a backup/export. Run the verification script. Do not run the earlier migrations again: Production's history was applied through Supabase, not drizzle-kit, so apply 0004 as plain SQL rather than `npm run db:migrate`.
2. **Validate the constraints** once the verification query returns no rows (commands are in the verification script).
3. **Switch the runtime to a least-privilege login.** Create a LOGIN user in Supabase that is a member of `dso_app`, connect through the pooler with it, and update `POSTGRES_URL` for Production only after testing in Preview. This also closes the report's open question about the runtime role.
4. **Deploy the code.** Effects administrators will notice:
   - everyone signs in again once (the cookie is renamed to `__Host-dso_admin_session`);
   - Preview deployments now require sign-in. Preview needs a database and an account to edit content; otherwise it is read-only;
   - sessions idle for 2 hours end.
5. **Set `DSO_LOG_PEPPER`** to a long random value in Production (optional; otherwise the session secret is used).
6. **Retire `DSO_OWNER_SETUP_TOKEN`** once the Owner account is confirmed working. Activation is already single-use.
7. Schedule `SELECT public.dso_purge_security_records();` (for example a daily Supabase cron job), or rely on the opportunistic purge at sign-in.

## 4. Local development

```bash
npm install
npm run db:local:setup     # once: creates .env.local, a PostgreSQL 17 cluster in .local/, runs migrations,
                           # seeds a local Owner and the draft People roster
npm run db:local:start     # in one terminal (or the "db" entry in .claude/launch.json)
npm run dev                # in another
```

- The database listens on `127.0.0.1:5433` only. Port 5433 avoids the ranges Windows/Hyper-V reserve dynamically (for example 54267–54366 on the setup machine). Override it with `DSO_LOCAL_PG_PORT`.
- The site connects as `dso_web`, a member of `dso_app`, so local development exercises the same restricted privileges recommended for Production.
- The local Owner is `owner@dso.test`; its generated password is in `.env.local` (git-ignored).
- `npm run db:local:migrate` applies new migrations; `npm run db:local:reset -- --yes` deletes the local cluster.
- Media uploads need a Vercel Blob token; without one, uploads are disabled locally.

## 5. Known limitations and follow-up

- **CSP allows inline scripts.** Next.js needs `'unsafe-inline'` unless every page uses a per-request nonce, which would turn off static rendering. Third-party scripts, plugins, form hijacking and framing by other sites are still blocked.
- **Client IP on non-Vercel hosts.** Rate limits trust `x-forwarded-for`, which Vercel sets reliably. On another host behind a proxy, configure the proxy to overwrite that header.
- **Content-store actor attribution.** History, homepage, institutional and site-content saves still record no actor in `content_revisions`. People, applications and media are attributed.
- **Validation of large CMS payloads** is still hand-written per route; a shared schema library would reduce drift.
- The 62 published media assets with `not_recorded` permission (report section 7) are unchanged.
- Tests cover the security units and request guard. End-to-end tests against a database are not automated yet; the checks in section 6 were run by hand.

## 6. Verification performed (local, 9 December 2026)

- `npm run typecheck`, `npm test` (17 passed), `npm run build`: all pass. `npm audit`: 0 vulnerabilities.
- Migration 0004 applied to a fresh PostgreSQL 17.12 database together with 0000–0003; the verification script returned no RLS gaps and no invalid rows.
- As `dso_web`: `DELETE FROM audit_events`, `UPDATE content_revisions` and `INSERT INTO roles` were all refused; reads and content writes succeeded.
- HTTP checks against `next dev`:
  - admin API without a session → 401;
  - cross-site POST → 403;
  - correct login → 200 with an HttpOnly cookie;
  - 5 wrong passwords → 401 each, then 429, and the correct password is refused while locked;
  - unknown email gets the same message as a wrong password;
  - logout revokes the session (reuse → 401);
  - public form: 5 accepted, then 429; missing consent → 400; 30 KB body → 413;
  - media path traversal → 404.
- Browser: homepage and History render with no CSP violations, and fonts load. Signing in through `/admin` opens the People manager with 29 records. A draft save is attributed to the signed-in account in both the revision and the audit log.
- 10 concurrent first page loads on an empty content table produced exactly one revision per content type.
