# Divine Symphony Orchestra Website

Phase One implementation of the official DSO website and its administrative workspace. The Phase One Web Plan is the project source of truth.

## Project documentation

- [Current website progress, implementation status and next-stage plan](docs/DSO_Website_Progress_and_Next_Stage_Report_2026-11-15.md)
- [Next development stage plan: Shared Admin and Content Management Foundation](docs/DSO_Next_Development_Stage_Plan.md)
- [Workstream 1 technical audit and architecture recommendation](docs/DSO_Workstream_1_Technical_Audit_and_Architecture.md)
- [Laravel backend on MySQL: architecture, local setup, security and the one-time data import](docs/DSO_LARAVEL_BACKEND.md)
- Retired Supabase/Vercel Blob backend (historical): [database notes](docs/DSO_DATABASE_SETUP.md), [CMS setup](docs/DSO_CMS_SETUP.md), [security hardening](docs/DSO_SECURITY_HARDENING.md)

## Current implementation

- Public homepage and responsive shared navigation.
- Public page routes for About, History, Music & Media, Concerts & Events, People, Gallery and Contact.
- History pages and a dedicated History content manager.
- Site-wide page register at `/admin/site-pages`, showing which matching admin capabilities remain to be built.

All content, People records, media and administrator accounts are managed through the Laravel API in `backend/` (MySQL). The Next.js site has no database connection of its own.

## Local development

```bash
npm install
npm run mysql:setup && npm run mysql:start      # once, then keep running (MySQL on port 3316)
cd backend && composer install && php artisan migrate --database=migrator && php artisan dso:db:grant && php artisan db:seed --database=migrator
php artisan serve --host=127.0.0.1 --port=8000  # the API; keep running
cd .. && npm run dev                            # http://localhost:3000, sign in at /admin as owner@dso.test
```

The local Owner password is `DSO_LOCAL_OWNER_PASSWORD` in `backend/.env`. See [the backend guide](docs/DSO_LARAVEL_BACKEND.md) for details.

Checks: `npm run typecheck`, `npm test`, `npm run build`, and `php artisan test` in `backend/`. Environment variables are documented in `.env.example` and `backend/.env.example`.

## Project rule

Build each public feature together with its matching backend/admin capability. Do not add public-only content features without planning and implementing how authorised administrators will create, edit, organise, preview and publish that content.
