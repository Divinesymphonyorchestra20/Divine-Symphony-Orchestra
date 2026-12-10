# DSO Laravel backend (MySQL)

The `backend/` folder is a Laravel 12 API that replaces Supabase/PostgreSQL. It owns the database, administrator sign-in, roles and permissions, the audit log, content revisions, People records, media uploads and the orchestra application form.

**Status (December 2026):** steps 1 and 2 are complete. The Next.js website uses this API for everything; it has no database connection of its own. The Production data is still in Supabase and Vercel Blob until the import (step 3).

## Migration plan

1. **Laravel API on MySQL** — done (this folder).
2. **Next.js uses Laravel** — done. Public pages read published content from `/api/public/...`. Admin screens keep calling the same `/api/...` paths, which the Next.js server forwards to Laravel with `X-DSO-Proxy-Secret`. The site's built-in default content stays in Next.js and fills anything that has not been saved yet.
3. **One-time data import** from Supabase and Vercel Blob into MySQL and the media disk. The tools are built and tested (see below); running them against Production needs owner approval and Production credentials.
4. **Remove Supabase** — done. Drizzle, the database client and the local PostgreSQL scripts are gone. Only `pg` and `@vercel/blob` remain, as development-only dependencies of the export script. Remove them, along with `scripts/export-legacy.mjs`, once the Production import is verified.

## Run it locally

MySQL Server 8.4 must be installed. The script uses the binaries from `C:\Program Files\MySQL\MySQL Server 8.4\bin` (override with `DSO_MYSQL_BIN`). It runs a separate instance for this project on `127.0.0.1:3316`, with data in `.local/mysql`, so it does not touch any other MySQL on the PC, such as WAMP on ports 3306 and 3307.

```powershell
npm run mysql:setup          # once: creates databases dso and dso_test, users, and backend/.env DB settings
npm run mysql:start          # keep running in its own terminal (npm run mysql:stop to shut down)
cd backend
composer install
php artisan migrate --database=migrator
php artisan dso:db:grant     # least-privilege rights for the app user
php artisan db:seed --database=migrator   # local only: owner@dso.test + People roster (drafts)
php artisan serve --port=8000
php artisan test             # 22 feature tests against dso_test
```

The local Owner password is `DSO_LOCAL_OWNER_PASSWORD` in `backend/.env`.

Then run the website from the repository root: put `DSO_BACKEND_URL=http://127.0.0.1:8000` and the same `DSO_PROXY_SECRET` as `backend/.env` in `.env.local`, and run `npm run dev`.

`php artisan serve` handles one request at a time, so admin screens that load several lists at once are slow locally (about half a second per request). Production runs PHP behind a web server with several workers, so this does not apply there.

## One-time import from Supabase and Vercel Blob

Two steps. The export only reads the old systems; the import only writes the new database.

**1. Export (read-only).** Create `.env.legacy` in the repository root (git-ignored), with:

- `LEGACY_DATABASE_URL`: a Postgres connection string for the Supabase Production database. A read-only user is best.
- `LEGACY_DATABASE_CA_CERT`: Supabase's CA certificate in PEM form. TLS is always verified.
- `LEGACY_BLOB_READ_WRITE_TOKEN`: the Vercel Blob token. Without it only the database is exported.

Then run:

```
npm run legacy:export -- .local/legacy-export/production-YYYY-MM-DD
```

The database is read in one `READ ONLY` snapshot. All `cms/` and `media/` Blob files are downloaded, and each file's size and SHA-256 are recorded in `manifest.json`. Login sessions and rate-limit counters are not exported.

The export folder holds personal data (form submissions, admin emails). Keep it on this machine and delete it once the import is verified.

**2. Import.** Run this on the server that will host the API, against a freshly migrated, empty database:

```
php artisan dso:import-legacy ../.local/legacy-export/production-YYYY-MM-DD --dry-run
php artisan dso:import-legacy ../.local/legacy-export/production-YYYY-MM-DD
```

- Before anything is written, every file is checked against the export's checksums. The import refuses a database that already has content, people, media or administrators.
- Everything is written in one transaction, so a failure changes nothing. Media files copied by a failed run are removed again.
- `--dry-run` does all the work and checks, then rolls back.
- `--replace` (clear the earlier import first) only works with `APP_ENV=local`.

What it does:

- **Administrators** keep their accounts and roles (roles are matched by key). Old passwords use scrypt, which Laravel does not check. Set a new password for each with `php artisan dso:admin:password <email>`.
- **Content documents:** the database copy is used where one exists. Documents that lived only in Blob are imported as the published version with a first revision; the Visionary Patron page was always Blob-only. When both copies exist, the report names both dates.
- **Media files** are copied to the private media disk under the same `media/...` names, so links in content keep working. Files the old database did not catalogue get their descriptions from the old `cms/media-library.json`. Which files are public is recalculated from the published content.
- **People, revisions, form submissions, site settings and the audit history** are copied unchanged. Instruments are matched to the seeded list by slug.
- Content the new validation would refuse is imported unchanged and listed in the report, so it can be fixed before the next save.

Last tested by importing the local PostgreSQL copy into a fresh database: every row and content document matched the source.

## Self-hosted deployment (Docker + Cloudflare Tunnel)

The site runs at **https://dsorchestra.org** (also **https://staging.dsorchestra.org**) on the server `172.10.10.50`, in `~/apps/dso`. It's a Docker Compose project named `dso` (files in `deploy/`):

| Container | Role | Reachable from |
|---|---|---|
| `mysql` | MySQL 8.4, data in the `dso_mysql-data` volume | private network only |
| `api` + `api-nginx` | Laravel on PHP 8.2 FPM | private network only |
| `scheduler` | `php artisan schedule:work` (daily security purge) | private network only |
| `web` | Next.js (standalone build) | the tunnel, plus `127.0.0.1:18750` on the server for checks |
| `tunnel` | `cloudflared`, tunnel **dso-staging** in the Cloudflare account that holds dsorchestra.org | outbound only |

- The private network (`10.0.47.0/24`) has no internet access.
- Database accounts are limited to that network.
- Nothing else on the server (nginx, Apache, Hestia, mail, other Docker apps) is used or changed.

**Secrets** are in `~/apps/dso/deploy/.env` on the server, readable only by its owner. `setup-server.sh` generates them, and `set-tunnel-token.sh` stores the tunnel token. They are never committed; back up that file somewhere safe.

**Update to a new version.** From the repository root on your PC:

```
git ls-files --cached --others --exclude-standard | tar -czf /tmp/dso.tgz -T -
scp /tmp/dso.tgz 172.10.10.50:/tmp/ && ssh 172.10.10.50 "tar -xzf /tmp/dso.tgz -C ~/apps/dso && rm /tmp/dso.tgz"
ssh 172.10.10.50 "cd ~/apps/dso/deploy && docker compose build && docker compose --profile tunnel up -d && docker compose exec -T api php artisan migrate --database=migrator --force && docker compose exec -T api php artisan dso:db:grant --host=10.0.47.%"
```

**Useful commands** (in `~/apps/dso/deploy` on the server):

- `docker compose ps`: container status.
- `docker compose logs -f web api tunnel`: live logs.
- `docker compose exec api php artisan dso:admin:password <email>`: set an administrator's password.

**Notes:**

- The tunnel container uses Cloudflare's DNS (`1.1.1.1`), because Docker's default resolver on this server times out.
- TLS ends at Cloudflare, so the website trusts `X-Forwarded-Proto`/`Host` and `cf-connecting-ip`. Only the tunnel can reach it.
- **Live address:** `https://dsorchestra.org` (`DSO_HOSTNAME`). `www.dsorchestra.org` is redirected to it by a Cloudflare redirect rule, and `staging.dsorchestra.org` serves the same site; it is listed in `DSO_EXTRA_ORIGINS` so admin sign-in works there too. To change the name, add the route under Networking → Tunnels → dso-staging → Routes, set `DSO_HOSTNAME` in `.env`, and run `docker compose up -d`.

## How the website talks to the API

- `lib/backend-api.ts` is the only code that calls Laravel. It runs on the Next.js server and is never sent to the browser.
- **Public pages** read published content through `/api/public/...`. When nothing has been saved yet, the built-in default content in `lib/*-cms.ts` is shown. If the API is unreachable, pages still render with those defaults, and the error is logged.
- **Admin screens and the public form** call the same `/api/...` paths as before. Those routes forward each request to Laravel, sending only:
  - the admin session cookie (other cookies stay on the website);
  - the visitor's IP;
  - the shared secret.

  Laravel's responses, including sign-in cookies, are passed back.
- **Admin content reads** (`/api/admin/homepage` and the other content pages) fill in defaults for anything not saved yet. If the API fails, they return an error instead, so an editor can never save defaults over real content.

## Security design

- **Two database users.**
  - `dso_migrator` owns the schema; it is used only for migrations, `dso:db:grant` and seeding.
  - `dso_app` serves requests with table-level rights only. It can only add to `audit_events`, `content_revisions` and `people_record_revisions`, never change or delete them. It can only read roles and permissions, and cannot change the schema.
- **Passwords** are hashed with Argon2id (64 MB, t=4).
  - The policy requires 12–256 characters and rejects predictable passwords.
  - Accounts imported with the old scrypt hashes cannot sign in until an operator sets a new password: `php artisan dso:admin:password <email>`. PHP cannot check scrypt hashes at a usable speed.
- **Sessions** use a random 256-bit token in an HttpOnly, SameSite=Lax cookie. Production uses `__Host-dso_admin_session` with Secure set.
  - Only the token's SHA-256 is stored.
  - Sessions expire after 8 hours, or after 2 idle hours.
  - Signing out revokes the session. Disabling an account ends all its sessions.
  - `dso:security:purge` runs daily to delete old sessions.
- **Sign-in protection:**
  - wrong passwords and unknown emails get the same message and take the same time;
  - an account locks for 15 minutes after 5 failures;
  - rate limits of 10 attempts per IP and 5 per account per 15 minutes;
  - every attempt is audited, with the IP and email stored only as keyed hashes.
- **Rate limits** also apply to Owner activation (5 per hour), the public form (5 per hour per IP) and uploads (120 per hour per admin).
- **CSRF:** writes are refused when `Origin` is not in `DSO_ALLOWED_ORIGINS` or `Sec-Fetch-Site` is `cross-site`.
- **Proxy secret:** with `DSO_PROXY_SECRET` set, requests without the matching header get 404, so only the website's server can reach the API.
- **Validation:** every content document is checked on the server. Links must be site paths or `https`, and images must come from the media library, `/images/` or `https`. Unknown or oversized bodies are refused.
- **Uploads:**
  - the type is detected from the file's bytes;
  - the file name is cleaned and given a random suffix;
  - files go to a private disk;
  - a file is served to visitors only when a published page or published People record uses it, and never once archived.
  - Media cannot be deleted from the dashboard.
- **Errors** are always generic JSON, with no stack traces even with `APP_DEBUG=true`.
- **Response headers:**
  - every response: `nosniff`, `X-Frame-Options: DENY`, `default-src 'none'` CSP, and HSTS over HTTPS;
  - admin responses: also `no-store` and `noindex`.

## Production checklist (needs approval before use)

- Hosting is not decided yet. It needs PHP 8.2 or later with `pdo_mysql`, MySQL 8 with TLS (`MYSQL_ATTR_SSL_CA`), and a cron entry for `php artisan schedule:run`.
- Set `APP_ENV=production` and `APP_DEBUG=false`, and generate a new `APP_KEY`.
- Generate long random values for `DSO_PROXY_SECRET`, `DSO_FINGERPRINT_PEPPER` and `DSO_OWNER_SETUP_TOKEN`.
- Set `DSO_ALLOWED_ORIGINS` to the website's domain, and `DSO_TRUSTED_PROXIES` to the website server's addresses.
- Run migrations as the schema owner, then `php artisan dso:db:grant`. Never run `db:seed` in production; it refuses outside `APP_ENV=local`.
