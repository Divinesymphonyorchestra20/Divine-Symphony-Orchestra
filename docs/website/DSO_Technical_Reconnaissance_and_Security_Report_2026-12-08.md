# Divine Symphony Orchestra Website
## Technical Reconnaissance and Security Assessment — Corrected

**Assessment date:** 8 December 2026  
**Repository:** [Divinesymphonyorchestra20/Divine-Symphony-Orchestra](https://github.com/Divinesymphonyorchestra20/Divine-Symphony-Orchestra)  
**Branch assessed:** `main`  
**Main commit at assessment:** `c8b2f0dc127934822a86bb102da318a36c23df13`  
**Assessment type:** Repository, deployment-configuration, authentication and database inspection  
**Status:** Read-only assessment. No application code, production content, database schema or Vercel configuration was changed during this assessment.

---

## 1. Executive summary

The Divine Symphony Orchestra website has a substantial Next.js foundation, multiple public route families, several content-management modules, a PostgreSQL-backed content foundation, named administrator authentication, a People CMS, a shared media library, private Vercel Blob storage and database audit/revision records.

The website is partly self-managed rather than fully self-managed. Several content types can be edited through the admin workspace, while some page copy, layouts, navigation, footer elements, templates and design controls remain fixed in source code or are only partly connected to the editors.

### Confirmed Production database decision

**The Supabase project `dso-website-dev` is the intended database for the live Production website. It is to remain the Production database. It must not be replaced, renamed, migrated away from, or treated as an accidental development database.**

The owner has explicitly instructed that the current Production, Preview and Development database setup is to remain unchanged for now. The environment mapping is therefore **deferred**, not an implementation target for this phase. No connection strings or secret values were inspected or changed.

Vercel metadata shows `POSTGRES_URL` targeted to Production, Preview and Development, and a project comment says Production uses `dso-website-dev`. The actual host behind each environment variable was not independently confirmed because secret values were not decrypted. This is recorded as an item for a later, separately approved review; it is not a reason to change the current Production database.

### Main security and operational work outside the deferred database setup

The main areas requiring work are:

1. Remove or properly protect the temporary unauthenticated administrator mode in Preview, without changing the working Production login.
2. Add effective login abuse protection and monitoring.
3. review session lifecycle and cleanup, including expired session records.
4. Review the Owner setup-token lifecycle and remove unnecessary exposure only after confirming the activation path is no longer needed.
5. Verify the actual Vercel runtime database role and effective privileges without changing database mappings.
6. Reconcile media usage and review 62 published assets whose permission status is `not_recorded`; do not automatically unpublish or delete them.
7. Add reliable automated quality checks and deployment verification.
8. Correct stale technical documentation and maintain a clear implementation log.

No media rights decision, account change, schema change, deployment setting change or code change is authorised by this assessment report alone.

---

## 2. Scope and method

The assessment covered:

- GitHub repository metadata, branch information, recent commits, open issues and pull requests.
- Repository source for administrator authentication, login, logout, Owner activation and database connection handling.
- Existing CMS, database and project documentation.
- Vercel project metadata, Production deployment state, domain and environment-variable names/targets. Secret values were not decrypted or displayed.
- Supabase project status, migration history, table/RLS state, security findings and aggregate record counts. Password hashes, session tokens, personal application details and media binaries were not queried.

This is a source/configuration/database assessment, not a penetration test or full browser acceptance test. A READY deployment is not proof that every page, form or administrator workflow works end to end.

---

## 3. Repository and deployment position

### 3.1 GitHub

- Repository: `Divinesymphonyorchestra20/Divine-Symphony-Orchestra`.
- Working branch: `main`.
- The corrected assessment was prepared against the current `main` commit shown above.
- The abandoned branch `build/flexible-photo-first-gallery` remains present. It is not part of the approved working branch. The available GitHub connection did not expose a branch-deletion operation, so deletion could not be completed through this inspection.
- The repository's branch protection settings were not verified in this assessment.
- No open issues or pull requests were returned in the earlier repository inspection.
- No GitHub Actions workflow files were found in the repository tree inspected previously.

All future project work is to remain directly on `main`. Do not create branches or pull requests.

### 3.2 Vercel

- Vercel project: `divine-symphony-orchestra`.
- Framework: Next.js.
- Production domain: `divine-symphony-orchestra.vercel.app` (verified).
- Latest Production deployment inspected: **READY**.
- Deployment commit: `c8b2f0dc127934822a86bb102da318a36c23df13`, on `main`.
- Vercel reports SSO protection for deployment URLs except custom domains; password protection is disabled.

The deployment is built from the current `main` commit. Public-site visual acceptance and full route-level browser checks remain separate tasks.

---

## 4. Production database and environment configuration — deferred by owner

### 4.1 Confirmed decision

The active Supabase project named `dso-website-dev` is the intended **Production database**. This is the owner's explicit architecture decision. Its project name does not change its assigned purpose.

The project must remain in place as Production. This phase must not:
- replace it with another Supabase project;
- migrate Production data to a different database;
- rename or deactivate the project;
- change Vercel Production database connection variables;
- alter Preview or Development database connection variables;
- provision another database without separate approval.

### 4.2 Observed state

- Supabase project `dso-website-dev`: `ACTIVE_HEALTHY`, region `eu-west-1`, PostgreSQL 17.12.
- Vercel has `DSO_CMS_BACKEND=postgres` configured for Production and Preview.
- Vercel has `POSTGRES_URL` targeted to Production, Preview and Development.
- The Vercel environment-variable comment states that Production uses `dso-website-dev`.
- Secret values were not decrypted. The actual database host behind each environment target was therefore not independently confirmed.

### 4.3 Status and handling

The current environment mapping is **intentionally left unchanged** at the owner's request. The fact that the same variable name is assigned to several environments is a reason to verify actual environment-specific values at a later stage, but not authority to alter them now.

Any future review or proposal to separate Preview/Development from Production must be presented separately, with the current Production database preserved, and must receive explicit approval before any configuration or database action.

---

## 5. Database foundation and access controls

The active Production database currently reports:

- 20 public tables, all with Row Level Security enabled.
- Five applied migrations:
  1. `shared_admin_foundation`
  2. `secure_shared_admin_tables`
  3. `people_cms_foundation`
  4. `people_review_revisions_and_registry`
  5. `people_leadership_musical_roles`
- 3 seeded roles and 13 permissions.
- 1 active administrator assigned the Owner role.
- 5 shared content entries.
- 26 general content revisions.
- 260 People record revisions.
- 293 audit events.
- 115 media assets and 63 rows in the shared media-usage table.

### 5.1 RLS and grants

- RLS is enabled on all 20 public tables.
- No public-schema RLS policies were found.
- The inspected `anon` and `authenticated` roles have no direct SELECT privilege on the 20 listed public tables.
- The `service_role` has SELECT privileges on those tables and bypasses RLS, as expected for that elevated Supabase role.
- Supabase's completed security checks returned no critical or warning findings, and 20 informational `rls_enabled_no_policy` findings.
- The SQL inspection connection ran as `postgres`. This does **not** prove which role the live Vercel application uses.

The application database client uses a server-side PostgreSQL connection and validates the Supabase CA certificate before connecting. It reads `DATABASE_URL` first and otherwise `POSTGRES_URL`.

**Next verification:** establish the effective role used by the actual Vercel Production application connection through a safe, read-only runtime diagnostic. Do not print connection strings, passwords, tokens or other secret material. Do not change environment mappings as part of this check.

---

## 6. Administrator authentication and access

### 6.1 Implemented controls

The inspected source includes:

- Named email/password administrator login.
- Password hashing with Node.js scrypt and a random salt.
- Cryptographically random session tokens.
- SHA-256 token hashes stored in the database rather than raw session tokens.
- Eight-hour database session expiry.
- Session revocation on logout.
- Server-side role and permission checks.
- HTTP-only, SameSite Strict cookies, with Secure enabled when `NODE_ENV=production`.
- A one-time Owner activation endpoint restricted to the invited Owner email and a private setup token.

The owner reports that Production administrator sign-in currently works. That working access must be preserved. No credentials were used during this assessment.

### 6.2 Temporary Preview administrator mode

The shared helper returns a temporary Owner identity when either:
- `NODE_ENV` is not `production`; or
- `VERCEL_ENV` is `preview`.

This allows routes that rely on the shared helper to be accessed without named administrator sign-in in local development and Vercel Preview. Production is excluded by the source condition when the Production environment variables are correct.

The repository's temporary-mode documentation explicitly warns that Preview users may be able to edit or publish content and access unpublished media when paths are known.

**Required implementation:** replace the unauthenticated Preview access with a controlled access model. Preserve local developer usability only where it cannot be deployed to a public or shared environment. Before changing the shared helper, trace every route and media-delivery path that depends on it and add tests for unauthenticated denial and authorised access. Do not change the Production login/session flow without separate approval.

### 6.3 Login abuse protection

The inspected login endpoint validates email and password input and verifies the stored scrypt hash. No effective rate limiter, progressive delay, lockout or login-abuse monitoring was found in the inspected route.

**Required implementation:** add a reliable rate-limiting and monitoring mechanism appropriate for serverless Production. Do not use a process-local in-memory counter as the sole Production control because requests may be served by different instances. Any implementation requiring a new external service, persistent schema, or paid plan must be proposed before setup or use.

### 6.4 Session lifecycle

At the time of the database query:
- 2 sessions were unrevoked and unexpired.
- 16 sessions were expired but not revoked.
- 0 sessions were marked revoked.

Expired sessions are not accepted by the session lookup because the query checks expiry. Their records remain in the database.

**Required implementation:** document session lifecycle and add a safe cleanup procedure. Do not revoke active sessions or alter existing session records as part of read-only inspection.

### 6.5 Owner setup token

Vercel environment metadata showed `DSO_OWNER_SETUP_TOKEN` configured for Production and Preview. The database already contains one active Owner account.

The activation endpoint requires an invited account with no existing password hash; it does not activate an already-active account. The setup token should be removed from environments where it is no longer needed, but only after confirming the Owner activation and recovery process and ensuring the working login is unaffected.

**Required action:** prepare a safe token-retirement procedure and verify whether the activation endpoint is still needed. Do not rotate, remove or replace the token until the owner approves that specific configuration change.

### 6.6 Role coverage

- One active Owner account exists.
- Editor and Publisher roles are seeded.
- No Editor or Publisher account assignments were found.

**Required implementation:** test the role/permission matrix and document how additional administrators are invited and deactivated. Do not create accounts or change roles without explicit approval.

---

## 7. Media rights, privacy and usage

The active database reports 115 media assets:

| Media state | Permission status | Count |
|---|---|---:|
| Published | Approved | 50 |
| Published | Not recorded | 62 |
| Published | Not required | 1 |
| Draft | Not recorded | 1 |
| Archived | Approved | 1 |

The media editor API prevents new publication unless permission status is approved or not required. The 62 already-published assets with `not_recorded` status require review.

The database has 63 shared media-usage rows for 115 assets. Other CMS relationships, including People portrait references, may be represented separately. Assets missing from the generic usage table must not automatically be classified as orphaned.

### Required work

1. Produce an inventory of the 62 published assets with missing permission records.
2. Reconcile usage across History, Homepage, Institutional, Site Content, People and Patron media.
3. Present the inventory for owner review.
4. Record permission approval or a supported not-required reason only after evidence/review.
5. Do not automatically unpublish, archive, replace or delete any existing asset.

The upload route accepts JPG, PNG, WebP and GIF, with a 12 MB limit. Files are stored in private Vercel Blob storage and delivery checks publication state. These existing controls should be covered by automated tests.

---

## 8. Public form and abuse controls

The orchestra-interest form validates required fields, email format, consent, payload size and a honeypot field. It checks the Origin header when one is supplied. No rate limiter was found in the inspected source.

**Required implementation:** add reliable abuse protection and monitoring to public submissions. Review the privacy notice, retention period and handling procedure for applicant personal information. Do not inspect or export applicant personal details as part of aggregate reporting.

---

## 9. CMS coverage and remaining product work

The repository contains public route families and corresponding CMS modules for Homepage, History, Institutional pages, People, Music, Events, News, Gallery, Contact, Music School, Ministry & Impact, Patron biography, orchestra applications and related pages.

The website remains partly self-managed. Known gaps include:

- Homepage editor fields do not all appear on the public page; some copy and sections remain hard-coded.
- Homepage draft preview is not yet a faithful preview using the exact public renderer.
- Institutional pages use a shared renderer with limited page-specific layouts.
- History combines editable records with fixed editorial narratives and presentation.
- People records are managed, but landing-page introductions and presentation remain partly fixed.
- Music School programme copy remains partly fixed.
- Gallery has overlapping History and Site Content models; one source of truth is needed.
- Patron biography uses a separate Blob-backed workflow and needs a shared revision/audit decision.
- Header, navigation, footer, global design tokens and SEO controls remain substantially fixed or only partly editable.
- The Site Pages register is not a full page editor.

These are product-completion items and should be prioritised after the security and verification work, in agreement with the owner.

---

## 10. Automated quality checks and release verification

The inspected `package.json` defines:
- `dev`
- `build`
- `start`
- `db:generate`
- `db:migrate`
- `db:studio`
- `typecheck`

No test or lint script was defined in the inspected package manifest. No package lockfile or GitHub Actions workflow file appeared in the repository tree inspected previously.

### Required implementation

1. Establish a reproducible dependency lockfile.
2. Add CI checks for typecheck and production build.
3. Add linting and automated tests with scripts appropriate to the existing project.
4. Add tests for admin authentication, Preview denial, role permissions, session expiry/revocation, private media delivery and public form validation/abuse controls.
5. Add route smoke tests and deployment acceptance checks.
6. Verify the deployed commit matches the accepted `main` commit.

Do not run database migrations or add schema changes without a separate reviewed migration and rollback plan. Do not add external services or incur new costs without approval.

---

## 11. Corrected implementation priorities

The owner has approved moving into implementation for the findings below, while explicitly deferring the Production/Preview/Development database mapping.

| Priority | Workstream | Scope and guardrail |
|---|---|---|
| P1 | Preview administrator access | Remove unauthenticated shared Preview access after route tracing and tests; preserve Production sign-in |
| P1 | Runtime database identity | Read-only verification of the Production app's effective DB role; no connection mapping changes |
| P1 | Media rights inventory | Prepare review inventory for 62 assets; no automatic publication changes |
| P1 | Media usage reconciliation | Map references across CMS modules; no deletion of assets |
| P1 | Login protection | Implement reliable serverless-compatible throttling/monitoring; no process-local-only control |
| P2 | Session lifecycle | Add safe cleanup approach and tests; do not revoke active sessions |
| P2 | Owner setup token | Verify activation/recovery dependency; propose retirement before changing Vercel settings |
| P2 | Public form abuse controls | Add reliable rate limiting and monitoring |
| P2 | Automated quality gates | Lockfile, CI, lint, typecheck, build and tests |
| P2 | Security and deployment documentation | Keep records aligned with source and current deployment |
| P3 | CMS completion | Align editor/public output, gallery model, Patron workflow and global site controls |

### Explicitly deferred

**Production, Preview and Development database setup/mapping is not part of this implementation phase.** Keep the current database project and Vercel environment configuration unchanged. Do not create, replace, migrate, rename or reassign a database without a new explicit approval.

---

## 12. Implementation controls and approval boundaries

The owner has instructed that all work must remain on `main`, with no new branches and no pull requests. Work must be documented and uploaded to GitHub.

The owner has also required advance notice and approval before actions. The current approval covers beginning the non-database implementation work described in this corrected report, subject to these boundaries:

- Preserve the working Production administrator sign-in.
- Do not change Production/Preview/Development database mappings.
- Do not expose or print secret values.
- Do not automatically unpublish, archive or delete media.
- Do not create, delete or change administrator accounts or roles without approval.
- Do not remove/rotate environment secrets without approval of that specific change.
- Do not run migrations or alter database schema without approval of the specific migration and rollback plan.
- Do not add paid external services or incur new costs without approval.
- Work only on `main`; no branches or pull requests.
- Record each implementation batch, tests, deployment result and any remaining limitation in project documentation.

---

## 13. Assessment limitations

This assessment does not claim that:
- Every public route was tested in a live browser.
- Production login and every admin API were tested end to end.
- The effective Vercel runtime database role has been independently confirmed.
- The actual database host behind each Vercel environment target was verified.
- All media rights or personal-data consents have been independently reviewed.
- Preview access has already been restricted.
- Login throttling or public form abuse controls are already implemented.
- Branch protection is enabled.
- Every CMS module is complete.

No application code, production data, database schema or Vercel configuration was changed during this assessment.

---

## 14. Source references

- [Repository main branch](https://github.com/Divinesymphonyorchestra20/Divine-Symphony-Orchestra/tree/main)
- [Route-by-route CMS audit](https://github.com/Divinesymphonyorchestra20/Divine-Symphony-Orchestra/blob/main/docs/DSO_CMS_Route_by_Route_Audit.md)
- [Next development stage plan](https://github.com/Divinesymphonyorchestra20/Divine-Symphony-Orchestra/blob/main/docs/DSO_Next_Development_Stage_Plan.md)
- [Database setup and migration notes](https://github.com/Divinesymphonyorchestra20/Divine-Symphony-Orchestra/blob/main/docs/DSO_DATABASE_SETUP.md)
- [Temporary open administrator mode](https://github.com/Divinesymphonyorchestra20/Divine-Symphony-Orchestra/blob/main/docs/DSO_TEMPORARY_OPEN_ADMIN_DEVELOPMENT_MODE.md)
- [Current Production deployment](https://vercel.com/divine-symphony-orchestra/divine-symphony-orchestra)

---

**Corrected assessment conclusion:** The active `dso-website-dev` Supabase project is the owner's intended Production database and remains in place. Database environment mapping is deferred by instruction. The next implementation work should focus on Preview administrator access, authentication protections, runtime-role verification, media rights and usage review, public form abuse controls, automated quality gates and accurate documentation, while preserving the working Production login and existing content.
