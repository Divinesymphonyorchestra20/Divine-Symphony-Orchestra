-- 0004 Security hardening
--
-- Safe to apply to a database that already ran Supabase's ad-hoc
-- `secure_shared_admin_tables` migration: every statement is idempotent.
-- New CHECK constraints are added NOT VALID so existing Production rows are
-- never rejected; run db/verification/0004_verify_security_hardening.sql and
-- then VALIDATE them separately once the data has been reviewed.
-- Rollback: db/rollbacks/0004_security_hardening.down.sql

-- 1. Row Level Security on the shared tables (mirrors secure_shared_admin_tables).
ALTER TABLE "roles" ENABLE ROW LEVEL SECURITY;
ALTER TABLE "permissions" ENABLE ROW LEVEL SECURITY;
ALTER TABLE "role_permissions" ENABLE ROW LEVEL SECURITY;
ALTER TABLE "admin_users" ENABLE ROW LEVEL SECURITY;
ALTER TABLE "user_roles" ENABLE ROW LEVEL SECURITY;
ALTER TABLE "admin_sessions" ENABLE ROW LEVEL SECURITY;
ALTER TABLE "content_entries" ENABLE ROW LEVEL SECURITY;
ALTER TABLE "content_revisions" ENABLE ROW LEVEL SECURITY;
ALTER TABLE "media_assets" ENABLE ROW LEVEL SECURITY;
ALTER TABLE "media_usage" ENABLE ROW LEVEL SECURITY;
ALTER TABLE "audit_events" ENABLE ROW LEVEL SECURITY;
ALTER TABLE "site_settings" ENABLE ROW LEVEL SECURITY;
--> statement-breakpoint

-- 2. Rate-limit buckets for login, Owner activation and public forms.
--    Shared by every serverless instance, so limits hold across cold starts.
CREATE TABLE IF NOT EXISTS "security_rate_limits" (
  "bucket_key" varchar(128) PRIMARY KEY,
  "window_started_at" timestamptz NOT NULL DEFAULT now(),
  "hit_count" integer NOT NULL DEFAULT 0,
  "updated_at" timestamptz NOT NULL DEFAULT now(),
  CONSTRAINT "security_rate_limits_hit_count_check" CHECK ("hit_count" >= 0)
);
CREATE INDEX IF NOT EXISTS "security_rate_limits_updated_idx" ON "security_rate_limits" ("updated_at");
ALTER TABLE "security_rate_limits" ENABLE ROW LEVEL SECURITY;
--> statement-breakpoint

-- 3. Per-account lockout and password metadata.
ALTER TABLE "admin_users"
  ADD COLUMN IF NOT EXISTS "failed_login_count" integer NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS "locked_until" timestamptz,
  ADD COLUMN IF NOT EXISTS "password_changed_at" timestamptz;
--> statement-breakpoint

-- 4. Revoke direct access from Supabase's public API roles (no-op elsewhere).
DO $$
DECLARE
  table_name text;
  role_name text;
BEGIN
  FOREACH role_name IN ARRAY ARRAY['anon', 'authenticated'] LOOP
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = role_name) THEN
      FOREACH table_name IN ARRAY ARRAY[
        'roles', 'permissions', 'role_permissions', 'admin_users', 'user_roles', 'admin_sessions',
        'content_entries', 'content_revisions', 'media_assets', 'media_usage', 'audit_events',
        'site_settings', 'security_rate_limits'
      ] LOOP
        EXECUTE format('REVOKE ALL PRIVILEGES ON TABLE public.%I FROM %I', table_name, role_name);
      END LOOP;
    END IF;
  END LOOP;
END $$;
--> statement-breakpoint

-- 5. Indexes for foreign keys that had none (speeds up joins and ON DELETE checks).
CREATE INDEX IF NOT EXISTS "user_roles_role_idx" ON "user_roles" ("role_id");
CREATE INDEX IF NOT EXISTS "user_roles_assigned_by_idx" ON "user_roles" ("assigned_by");
CREATE INDEX IF NOT EXISTS "content_entries_created_by_idx" ON "content_entries" ("created_by");
CREATE INDEX IF NOT EXISTS "content_entries_updated_by_idx" ON "content_entries" ("updated_by");
CREATE INDEX IF NOT EXISTS "content_revisions_created_by_idx" ON "content_revisions" ("created_by");
CREATE INDEX IF NOT EXISTS "site_settings_updated_by_idx" ON "site_settings" ("updated_by");
CREATE INDEX IF NOT EXISTS "people_musicians_portrait_idx" ON "people_musicians" ("portrait_media_id");
CREATE INDEX IF NOT EXISTS "people_alumni_portrait_idx" ON "people_alumni" ("portrait_media_id");
CREATE INDEX IF NOT EXISTS "people_contributors_image_idx" ON "people_contributors" ("image_media_id");
CREATE INDEX IF NOT EXISTS "people_record_revisions_created_by_idx" ON "people_record_revisions" ("created_by");
CREATE INDEX IF NOT EXISTS "admin_sessions_revoked_idx" ON "admin_sessions" ("revoked_at") WHERE "revoked_at" IS NOT NULL;
--> statement-breakpoint

-- 6. Status vocabularies. NOT VALID: enforced for new writes only.
DO $$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'admin_users_status_check') THEN
    ALTER TABLE "admin_users" ADD CONSTRAINT "admin_users_status_check"
      CHECK ("status" IN ('invited', 'active', 'suspended', 'disabled')) NOT VALID;
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'admin_users_failed_login_count_check') THEN
    ALTER TABLE "admin_users" ADD CONSTRAINT "admin_users_failed_login_count_check"
      CHECK ("failed_login_count" >= 0) NOT VALID;
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'media_assets_status_check') THEN
    ALTER TABLE "media_assets" ADD CONSTRAINT "media_assets_status_check"
      CHECK ("status" IN ('draft', 'published', 'archived')) NOT VALID;
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'content_entries_status_check') THEN
    ALTER TABLE "content_entries" ADD CONSTRAINT "content_entries_status_check"
      CHECK ("status" IN ('draft', 'published', 'unpublished', 'archived', 'submitted', 'reviewing', 'contacted', 'closed')) NOT VALID;
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'admin_sessions_expiry_check') THEN
    ALTER TABLE "admin_sessions" ADD CONSTRAINT "admin_sessions_expiry_check"
      CHECK ("expires_at" > "created_at") NOT VALID;
  END IF;
END $$;
--> statement-breakpoint

-- 7. Keep updated_at accurate even when a query forgets to set it.
CREATE OR REPLACE FUNCTION public.dso_touch_updated_at()
RETURNS trigger
LANGUAGE plpgsql
SET search_path = ''
AS $$
BEGIN
  NEW.updated_at := now();
  RETURN NEW;
END;
$$;
--> statement-breakpoint
DO $$
DECLARE
  table_name text;
BEGIN
  FOREACH table_name IN ARRAY ARRAY[
    'admin_users', 'content_entries', 'media_assets', 'site_settings',
    'people_instrument_groups', 'people_instruments', 'people_musicians',
    'people_leadership_assignments', 'people_alumni', 'people_contributors'
  ] LOOP
    EXECUTE format(
      'CREATE OR REPLACE TRIGGER %I BEFORE UPDATE ON public.%I FOR EACH ROW EXECUTE FUNCTION public.dso_touch_updated_at()',
      table_name || '_touch_updated_at', table_name
    );
  END LOOP;
END $$;
--> statement-breakpoint

-- 8. Housekeeping: drop sessions and rate-limit buckets that can never be used again.
--    Active sessions are never touched.
CREATE OR REPLACE FUNCTION public.dso_purge_security_records(retain interval DEFAULT interval '30 days')
RETURNS TABLE (sessions_deleted bigint, rate_limits_deleted bigint)
LANGUAGE plpgsql
SET search_path = ''
AS $$
DECLARE
  s bigint;
  r bigint;
BEGIN
  DELETE FROM public.admin_sessions
  WHERE expires_at < now() - retain
     OR (revoked_at IS NOT NULL AND revoked_at < now() - retain);
  GET DIAGNOSTICS s = ROW_COUNT;

  DELETE FROM public.security_rate_limits WHERE updated_at < now() - interval '1 day';
  GET DIAGNOSTICS r = ROW_COUNT;

  RETURN QUERY SELECT s, r;
END;
$$;
--> statement-breakpoint
-- Functions in public are callable by PUBLIC (and Supabase's RPC API) by default.
REVOKE ALL ON FUNCTION public.dso_purge_security_records(interval) FROM PUBLIC;
REVOKE ALL ON FUNCTION public.dso_touch_updated_at() FROM PUBLIC;
DO $$
DECLARE
  role_name text;
BEGIN
  FOREACH role_name IN ARRAY ARRAY['anon', 'authenticated'] LOOP
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = role_name) THEN
      EXECUTE format('REVOKE ALL ON FUNCTION public.dso_purge_security_records(interval) FROM %I', role_name);
      EXECUTE format('REVOKE ALL ON FUNCTION public.dso_touch_updated_at() FROM %I', role_name);
    END IF;
  END LOOP;
END $$;
--> statement-breakpoint

-- 9. Least-privilege application role.
--    `dso_app` is a NOLOGIN group role. Create a separate LOGIN user that is a
--    member of it for the website runtime (see docs/DSO_SECURITY_HARDENING.md).
--    It cannot bypass RLS, cannot change roles/permissions, and cannot rewrite
--    audit history or revisions (append-only).
DO $$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'dso_app') THEN
    CREATE ROLE dso_app NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOBYPASSRLS;
  END IF;
EXCEPTION WHEN insufficient_privilege THEN
  RAISE NOTICE 'Skipping dso_app role creation: the migration user cannot create roles.';
END $$;
--> statement-breakpoint
DO $$
DECLARE
  table_name text;
BEGIN
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'dso_app') THEN
    RETURN;
  END IF;

  GRANT USAGE ON SCHEMA public TO dso_app;

  -- Read-only catalogue tables.
  FOREACH table_name IN ARRAY ARRAY['roles', 'permissions', 'role_permissions', 'user_roles'] LOOP
    EXECUTE format('GRANT SELECT ON TABLE public.%I TO dso_app', table_name);
  END LOOP;

  -- Append-only history.
  FOREACH table_name IN ARRAY ARRAY['audit_events', 'content_revisions', 'people_record_revisions'] LOOP
    EXECUTE format('GRANT SELECT, INSERT ON TABLE public.%I TO dso_app', table_name);
  END LOOP;

  -- Accounts: the app activates invitations and records logins, but never creates or deletes accounts.
  GRANT SELECT, UPDATE ON TABLE public.admin_users TO dso_app;

  -- Ordinary read/write tables.
  FOREACH table_name IN ARRAY ARRAY[
    'admin_sessions', 'content_entries', 'media_assets', 'media_usage', 'site_settings', 'security_rate_limits',
    'people_instrument_groups', 'people_instruments', 'people_musicians', 'people_musician_instruments',
    'people_leadership_assignments', 'people_alumni', 'people_contributors'
  ] LOOP
    EXECUTE format('GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public.%I TO dso_app', table_name);
  END LOOP;

  -- RLS policies that admit only the application role. Grants above decide which operations it may run.
  FOREACH table_name IN ARRAY ARRAY[
    'roles', 'permissions', 'role_permissions', 'user_roles', 'admin_users', 'admin_sessions',
    'content_entries', 'content_revisions', 'media_assets', 'media_usage', 'audit_events', 'site_settings',
    'security_rate_limits', 'people_instrument_groups', 'people_instruments', 'people_musicians',
    'people_musician_instruments', 'people_leadership_assignments', 'people_record_revisions',
    'people_alumni', 'people_contributors'
  ] LOOP
    IF NOT EXISTS (
      SELECT 1 FROM pg_policies WHERE schemaname = 'public' AND tablename = table_name AND policyname = 'dso_app_access'
    ) THEN
      EXECUTE format(
        'CREATE POLICY dso_app_access ON public.%I AS PERMISSIVE FOR ALL TO dso_app USING (true) WITH CHECK (true)',
        table_name
      );
    END IF;
  END LOOP;

  GRANT EXECUTE ON FUNCTION public.dso_purge_security_records(interval) TO dso_app;
END $$;
