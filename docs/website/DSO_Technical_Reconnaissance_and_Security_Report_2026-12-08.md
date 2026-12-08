# Divine Symphony Orchestra Website
## Technical Reconnaissance and Security Assessment

**Assessment date:** 8 December 2026  
**Repository:** [Divinesymphonyorchestra20/Divine-Symphony-Orchestra](https://github.com/Divinesymphonyorchestra20/Divine-Symphony-Orchestra)  
**Branch assessed:** `main`  
**Main HEAD at assessment:** `517a226b30f1aa89b866f221877454734d70a458`  
**Assessment type:** Repository, deployment-configuration and database inspection  
**Status:** Read-only inspection; no application code, production data, database schema or deployment settings were changed during the assessment.

---

## 1. Executive summary

The DSO website has advanced well beyond the initial public-page build. The current repository contains a Next.js application, a number of public route families, multiple content managers, a PostgreSQL-backed shared content foundation, named administrator authentication, a People CMS, a shared media library, private Vercel Blob storage and database audit/revision records.

The website is **partly self-managed, not yet fully self-managed**. Several content types can be edited through the admin workspace, but some page copy, section layouts, navigation, footer elements, page templates and design controls remain fixed in source code or are only partly connected to the editors.

The highest-priority operational issue is environment separation. The current Vercel environment configuration identifies the active Supabase project named `dso-website-dev` as the database used by Production. The same `POSTGRES_URL` environment variable is assigned to Production, Preview and Development. This conflicts with the documented architecture requirement that Production use a separate database. The app is configured to use PostgreSQL in Production and Preview.

The highest-priority access-control issue is the intentional administrator bypass in local development and Vercel Preview. Production code disables this bypass, but Preview access does not require an administrator login when the shared helper is used. Preview should not hold confidential content or be treated as a secure administrative environment.

A media-rights review is also required: the active database contains 62 published media assets whose permission status is still recorded as `not_recorded`. New media publication is guarded by the editor API, but this existing set predates that safeguard or was imported with legacy metadata.

**Recommendation:** the next development phase should focus first on production data isolation, Preview access restrictions, media-rights reconciliation and authentication acceptance testing. Do not prioritise additional public-page features until these controls have been reviewed.

## 2. Scope and method

The assessment covered:

- GitHub repository metadata, default branch, branches, recent commits, open issues and pull requests.
- Repository file tree, public App Router routes, admin routes, API routes, CMS services, database schema and migrations.
- Existing project documentation, including the route-by-route CMS audit, next-stage plan, database setup notes and temporary Preview administrator-mode note.
- Vercel project metadata, latest production deployment and environment-variable names/targets. Secret values were not requested or inspected.
- Supabase project status, migration history, table/RLS state, security findings and aggregate record counts. No personal profile content, password hashes, tokens or media binaries were queried.

This is a source/configuration/database assessment, not a penetration test or a full browser acceptance test. The public website could not be independently checked through the available external browser access in this inspection. A READY deployment is not proof that every page, form or admin workflow works end to end.

## 3. Repository and deployment position

### 3.1 GitHub

- Default branch: `main`.
- Main HEAD: `517a226b30f1aa89b866f221877454734d70a458` — “Restore stacked desktop orchestra wordmark”, 22 November 2026.
- No open issues or pull requests were returned.
- A second branch exists: `build/flexible-photo-first-gallery`.
- The gallery branch has diverged from main: 7 commits ahead and 225 behind. Its differences are concentrated in gallery-related files. It should not be merged as-is; review the useful gallery changes against current main if they are still wanted.
- The repository's route audit says future implementation work should be made directly on `main`, with no development branches or pull requests. Follow that documented workflow unless DSO changes the rule.
- The repository tree contains no GitHub Actions workflow files. The GitHub integration could not read branch protection settings, so branch protection is **not verified**.

### 3.2 Vercel

- Vercel project: `divine-symphony-orchestra`.
- Framework: Next.js.
- Latest production deployment returned by Vercel: **READY**.
- Latest production deployment is built from commit `14ba1f8da144cdeb0a07421277cff3ba3ed94c8f`.
- Current main HEAD is `517a226b30f1aa89b866f221877454734d70a458`. Two later main commits restore the stacked desktop wordmark; they are not included in the latest production deployment returned by Vercel.
- Recent deployment history includes intermediate failed and cancelled builds, followed by a READY production deployment. The latest source changes still need a successful deployment and visual confirmation.
- Vercel reports SSO protection enabled for all deployment URLs except custom domains; password protection is disabled. Confirm the intended public-domain access behaviour with the site owner.

**Deployment conclusion:** production has a READY deployment, but it is not at the current main HEAD. Deployment status and public-site acceptance must be treated separately.

## 4. What is already implemented

### 4.1 Public website and route families

The repository contains public routes and shared page components for:

- Homepage.
- About and institutional information.
- History, Founding Members and Milestones.
- People, musician profiles, leadership and alumni.
- Music and dynamic music-item pages.
- Concerts & Events and event detail pages.
- News and article detail pages.
- Gallery and album detail pages.
- Contact.
- Music School.
- Ministry & Impact.
- Patron biography.
- Join-the-Orchestra information and interest form.
- Supporting heritage, legacy, orchestra and related institutional pages.

This is a substantial route foundation. A route existing in the App Router does not, by itself, mean its content, design or administration is complete.

### 4.2 Admin and content-management modules

The current repository contains these admin experiences and supporting APIs:

| Module | Current position |
|---|---|
| Homepage | Editor, draft/publish API and database-backed content service exist. The public homepage reads published homepage data. Some editor fields are not rendered by the public page, so the editor and public output are not yet fully aligned. |
| History | Timeline, founders, media and video management exist. History content is represented in the shared database content store, while the retained Blob source remains important for rollback and legacy media. |
| Institutional pages | Shared editor and renderer exist for institutional page records, with hero and item presentation controls. The shared renderer still constrains page-specific layouts. |
| People | Typed records for musicians, instruments, instrument groups, leadership assignments, alumni and contributors; draft/publish states and record revisions exist. |
| Events, News, Gallery albums and Contact details | Site Content manager and API exist. Gallery has a separate collection/media relationship that needs a single source-of-truth decision. |
| Patron biography | Dedicated biography editor and published/draft storage exist. It remains a separate storage/workflow from the shared PostgreSQL content service. |
| Shared Media Library | Upload, metadata, rights status, publication/archive status and usage display exist. Usage reconciliation and existing rights metadata need work. |
| Orchestra applications | Interest form submission and an admin review/status workflow exist. |
| Site Pages register | Provides an overview of page readiness and manager links; it is a register, not a complete visual page editor. |

### 4.3 Database foundation

The active Supabase project `dso-website-dev` is currently `ACTIVE_HEALTHY`. The project named `dso-development` is currently `INACTIVE`.

The active database contains five applied migrations:

1. `shared_admin_foundation`
2. `secure_shared_admin_tables`
3. `people_cms_foundation`
4. `people_review_revisions_and_registry`
5. `people_leadership_musical_roles`

The active database currently reports:

- 20 public tables, with RLS enabled on all 20.
- 3 seeded roles and 13 permissions.
- 1 active administrator assigned the Owner role.
- 5 shared content entries: History, Homepage, Institutional, Site Content and an Orchestra application.
- 26 general content revisions.
- 260 People record revisions.
- 293 audit events.
- 115 media assets and 63 rows in the shared media-usage table.

The People tables contain 60 published musicians, 2 draft musicians and 3 unpublished musicians; 8 published alumni; and 17 published plus 1 draft leadership assignments. These are database status counts, not an independent verification of the current approved DSO roster.

The database contains one application record currently marked `reviewing`. No application content or personal details were inspected.

## 5. Security assessment

### 5.1 Administrator authentication

**Implemented in source:**

- Named email/password administrator login.
- Password hashing with Node.js scrypt.
- Cryptographically random session tokens.
- SHA-256 token hashes stored in the database rather than raw session tokens.
- Eight-hour session expiry.
- Database-backed session revocation on logout.
- Server-side role and permission lookup.
- One-time Owner activation endpoint restricted to the invited Owner account and a private setup token.

**Current database state:**

- One active administrator with the Owner role.
- Editor and Publisher roles are seeded, but no additional Editor or Publisher accounts were found.
- Two sessions were unrevoked and unexpired at inspection time; 16 other session rows were expired but not revoked.

**Outstanding:**

- Login throttling, lockout and monitoring are not implemented in the inspected login route.
- End-to-end production login, logout, expiry and revocation acceptance tests have not been evidenced.
- Expired session cleanup should be scheduled or otherwise managed.
- The Owner setup token remains configured in both Production and Preview environment targets, although an active Owner account now exists. Remove it after confirming that no further activation is required.
- Account recovery and administrator lifecycle procedures need to be documented.

### 5.2 Preview administrator bypass

The shared administrator helper intentionally returns a temporary Owner identity when either:

- `NODE_ENV` is not `production`; or
- `VERCEL_ENV` is `preview`.

This means local development and Vercel Preview do not require sign-in for admin pages and APIs that use the shared helper. Production is excluded by this code condition.

The repository's own temporary-mode document warns that Preview users may be able to edit or publish content and access unpublished media when paths are known. Vercel SSO protection may reduce who can reach Preview, but it does not make the application-level bypass an acceptable long-term control.

**Required:** restrict Preview access, remove the bypass as an explicitly approved change, and test unauthenticated denial in a production-like environment before treating the admin system as secure.

### 5.3 PostgreSQL RLS and grants

- RLS is enabled on all 20 public tables.
- No public-schema RLS policies were found.
- The tested `anon` and `authenticated` roles do not have direct SELECT privileges on `admin_users`, `content_entries` or `media_assets`.
- Supabase security checks returned no critical or warning findings. They returned 20 informational `rls_enabled_no_policy` findings, which is consistent with the documented server-only access design and revoked public grants.
- The SQL inspection connection ran as `postgres`; this does **not** prove which role the Vercel application uses at runtime.

**Required:** verify the effective privileges of the actual Vercel runtime connection. Keep database credentials server-side, ensure no privileged key is exposed through a `NEXT_PUBLIC_` variable, and retain the public-role grant restrictions.

### 5.4 Production and environment isolation

This is the most urgent infrastructure finding.

Vercel environment metadata shows:

- `DSO_CMS_BACKEND=postgres` is configured for Production and Preview.
- `POSTGRES_URL` is configured for Production, Preview and Development.
- The Vercel variable comment explicitly states that Production uses the `dso-website-dev` database.
- The active Supabase project is named `dso-website-dev`; the older `dso-development` project is inactive.

The database setup document says Production must use a separate Supabase project and must not use the development database. The current environment configuration therefore conflicts with the written deployment design.

**Required:** confirm the intended production data store, provision or identify a dedicated Production Supabase project, map each Vercel environment to the correct database, back up and verify existing records, then perform a controlled migration/cutover. Do not simply change connection variables before a migration and rollback plan is approved.

### 5.5 Media access and rights

The media upload route restricts uploads to JPG, PNG, WebP and GIF and limits each file to 12 MB. Files are stored in private Vercel Blob storage. Media delivery checks publication state and serves private files through a server route.

The active database reports:

| Media state | Permission status | Count |
|---|---|---:|
| Published | Approved | 50 |
| Published | Not recorded | 62 |
| Published | Not required | 1 |
| Draft | Not recorded | 1 |
| Archived | Approved | 1 |

The media editor prevents new publication unless the rights status is approved or not required. However, the 62 already-published assets with `not_recorded` status remain a rights/consent review item.

The database has 63 shared media-usage rows for 115 assets. 53 assets have no row in that generic usage table. People portraits also use separate foreign-key relationships, so these 53 records should be reconciled rather than automatically classified as orphaned files.

**Required:** review the 62 published assets, record approved rights/consent or an appropriate not-required reason, reconcile all usages across History, Homepage, Institutional, Site Content, People and Patron media, and only then consider archive/delete actions.

### 5.6 Public form and API abuse controls

The orchestra-interest form validates required fields, email format, consent, payload size and a honeypot field. It checks the Origin header when one is supplied. No rate limiter or abuse-monitoring control was found in the inspected route.

The admin login route also has no rate limiter or lockout in the inspected source.

**Required:** add rate limiting and basic abuse monitoring to public submissions and administrator login. Review the privacy notice, retention period, access controls and handling procedure for applicant personal information.

### 5.7 Supabase findings

The active Supabase checks were complete and reported:

- No critical or warning security findings.
- 20 informational RLS-enabled-without-policy findings.
- 11 informational unindexed foreign-key findings.
- 6 informational unused-index findings.

The performance findings are not launch blockers by themselves, but the unindexed foreign keys should be reviewed as the content tables grow. The RLS findings should remain documented as intentional only while the server-only database access model and public grants are verified.

## 6. Incomplete, partial and conflicting work

### 6.1 Public pages and CMS coverage

The current route-by-route audit describes the website as partly self-managed. Key remaining gaps include:

- Homepage editor fields do not all appear in the public homepage. The public page still hard-codes some hero text, labels, event copy and the News band; the editor's selected-media content is not fully rendered by the public page.
- Homepage draft preview is not a faithful preview using the exact public renderer.
- Institutional pages use a shared fixed page renderer; page-specific block types, layout controls and section presentation remain limited.
- History pages combine editable records with fixed editorial narratives and page presentation.
- People records are managed, but People landing and directory introductions/presentation remain partly fixed.
- Music School is only partly managed; instructor profiles use People records, while much of the programme and page copy remains fixed.
- Gallery has two overlapping content models: History-managed gallery entries/media and Site Content album records. One authoritative collection model is required.
- Patron biography uses a separate Blob-backed workflow and needs integration with the shared revision/audit model.
- Header, navigation, footer, global design tokens and SEO controls remain substantially fixed or only partly editable.
- The Site Pages register is incomplete/static and does not replace a page editor.
- About and Contact have some content-management support, but should not be marked complete until their public output, editor, preview, publication and acceptance checks all work together.

### 6.2 Documentation drift

Several repository documents no longer match the current source or connected services:

- `DSO_CMS_SETUP.md` still describes the homepage editor as browser-local and asks for the former shared-password setup, while current code has a database-backed homepage service and named-account authentication.
- `DSO_DATABASE_SETUP.md` contains earlier project status and migration notes. The active project is now `dso-website-dev`, the earlier `dso-development` project is inactive, and the active project has five migrations applied.
- The database setup notes say People migrations/import were pending, while the active database now contains People tables and records.
- The route audit contains a Preview-only limitation for the media library that is not present in the current inspected media-library API implementation.

Update these documents after the environment and security decisions are resolved. Do not delete the historical records of prior decisions; mark superseded statements clearly.

### 6.3 Automated quality checks

The current package scripts include development, production build, TypeScript checking and Drizzle database commands. No test or lint script is defined in the inspected `package.json`. No lockfile or GitHub Actions workflow file appeared in the current repository tree.

**Required:** add a committed package lockfile, CI checks for typecheck/build, linting and appropriate automated tests. Add route smoke tests, role/permission tests, media privacy tests and form validation/abuse tests.

## 7. Priority register

| Priority | Finding | Required action |
|---|---|---|
| P1 | Production uses the development-named Supabase project | Separate Production database and environment variables with backup/migration/rollback plan |
| P1 | Preview administrator bypass | Restrict Preview and remove bypass after explicit approval |
| P1 | 62 published assets have unrecorded rights status | Complete rights/consent review and update records |
| P1 | Runtime DB role not verified | Confirm actual Vercel runtime grants and server-only credential handling |
| P2 | No login or public-form rate limiting | Add throttling, monitoring and abuse controls |
| P2 | Owner setup token remains configured | Remove after activation confirmation |
| P2 | Gallery source-of-truth conflict | Approve one collection/media model and migrate safely |
| P2 | Homepage editor/public output mismatch | Align editor fields, public renderer and actual draft preview |
| P2 | Patron CMS remains separate | Integrate its persistence, revisions and audit into the shared service |
| P2 | No CI, test or lint workflow | Add lockfile and automated checks |
| P2 | Public and admin workflows not fully acceptance-tested | Run role matrix, route, mobile, accessibility and publication tests |
| P3 | Header/footer/navigation/SEO controls incomplete | Add approved site-wide management controls |
| P3 | Expired sessions and unused indexes | Add cleanup and review database index findings |
| P3 | Project documentation is stale | Update setup, route inventory and phase log |

## 8. Recommended next development phase

### Phase 2A — Production Isolation and Security Hardening

This should precede additional feature development.

**Workstream A: Environment separation**
1. Confirm the intended Production Supabase project and ownership.
2. Keep `dso-website-dev` as the non-production database if that remains the approved choice.
3. Provision or identify a dedicated Production database.
4. Map Development, Preview and Production environment variables separately.
5. Back up the current database and media references.
6. Apply and verify migrations on the target Production database.
7. Cut over only after record counts, permissions, media and rollback checks pass.

**Workstream B: Administrator access**
1. Restrict Preview deployments.
2. Remove the temporary Preview bypass after approval.
3. Verify Owner login, logout, expiry and revocation in a production-like environment.
4. Add login throttling and monitoring.
5. Remove the Owner setup token after confirming activation.
6. Test Owner, Editor and Publisher permissions against every admin API.
7. Verify the Vercel runtime database role and grants.

**Workstream C: Media and privacy**
1. Review all 62 published media records with unrecorded permission status.
2. Reconcile media usage across every CMS.
3. Confirm the applicant privacy notice and retention policy.
4. Add public form rate limiting and abuse monitoring.
5. Document backup, recovery and incident response procedures.

**Workstream D: Quality gates**
1. Add a package lockfile and CI workflow.
2. Add typecheck, build, lint and automated tests.
3. Test public routes, admin APIs, draft privacy, media delivery and publishing.
4. Test mobile, tablet, keyboard navigation and accessibility.
5. Verify the latest main commit is deployed and accepted in the browser.

### Phase 2A completion gate

Do not proceed to broad CMS expansion until:

- Production has a dedicated, verified database.
- Preview cannot be used as an unauthenticated admin workspace.
- All published media has an approved rights status or a documented not-required reason.
- The runtime database role and permission boundaries are verified.
- Named administrator sign-in and role boundaries pass tests.
- Build, typecheck and core automated checks pass.
- A production deployment from the accepted main commit is verified.

## 9. Assessment limitations and decisions still needed

This report does not claim that:

- Every public route was tested in a live browser.
- Production login and every admin API were tested end to end.
- The actual Vercel runtime role was confirmed by a live application request.
- All media rights or personal-data consents were independently reviewed.
- The current production database separation is safe.
- Branch protection is enabled; the GitHub integration could not retrieve that setting.

The assessment made no code, database or Vercel configuration changes. The report itself is the only intended repository write.

## 10. Source references

- [Repository main branch](https://github.com/Divinesymphonyorchestra20/Divine-Symphony-Orchestra/tree/main)
- [Route-by-route CMS audit](https://github.com/Divinesymphonyorchestra20/Divine-Symphony-Orchestra/blob/main/docs/DSO_CMS_Route_by_Route_Audit.md)
- [Next development stage plan](https://github.com/Divinesymphonyorchestra20/Divine-Symphony-Orchestra/blob/main/docs/DSO_Next_Development_Stage_Plan.md)
- [Database setup and migration notes](https://github.com/Divinesymphonyorchestra20/Divine-Symphony-Orchestra/blob/main/docs/DSO_DATABASE_SETUP.md)
- [Temporary open administrator mode](https://github.com/Divinesymphonyorchestra20/Divine-Symphony-Orchestra/blob/main/docs/DSO_TEMPORARY_OPEN_ADMIN_DEVELOPMENT_MODE.md)
- [Current production deployment](https://vercel.com/divine-symphony-orchestra/divine-symphony-orchestra/7rz8ArKPQ8BRkkfREbYjG1qzhyrE)

---

**Assessment conclusion:** The DSO website has a substantial working foundation, and the shared CMS/security work is no longer merely planned. The immediate task is to make the existing foundation safe, separated by environment and verifiable. Phase 2A should therefore be Production Isolation and Security Hardening before further expansion of the public website.
