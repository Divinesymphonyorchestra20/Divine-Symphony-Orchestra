# DSO Laravel backend (MySQL)

The `backend/` folder is a Laravel 12 API that replaces Supabase/PostgreSQL. It owns the database, administrator sign-in, roles and permissions, the audit log, content revisions, People records, media uploads and the orchestra application form.

**Status (December 2026):** step 1 of the migration is complete. The API runs locally against MySQL and is covered by tests. The Next.js website does not use it yet; it still reads Supabase until step 2 is done.

## Migration plan

1. **Laravel API on MySQL** — done (this folder).
2. **Next.js uses Laravel.** Public pages read published content from `/api/public/...`. Admin screens keep calling the same `/api/...` paths, which the Next.js server forwards to Laravel with `X-DSO-Proxy-Secret`. The site's built-in default content stays in Next.js and fills anything that has not been saved yet.
3. **One-time data import** from Supabase and Vercel Blob into MySQL and the media disk. This needs owner approval and access to Production.
4. **Remove Supabase:** Drizzle, `pg` and the local PostgreSQL scripts.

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
