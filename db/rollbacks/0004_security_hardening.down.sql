-- Rollback for 0004_security_hardening.sql
-- Leaves RLS enabled and the anon/authenticated revokes in place: those existed in
-- Production before 0004 (secure_shared_admin_tables) and must not be undone.
-- Run inside a transaction as the database owner, then delete the 0004 row from
-- drizzle.__drizzle_migrations if the migration was applied with drizzle-kit.

BEGIN;

DO $$
DECLARE
  t text;
BEGIN
  FOR t IN SELECT tablename FROM pg_policies WHERE schemaname = 'public' AND policyname = 'dso_app_access' LOOP
    EXECUTE format('DROP POLICY dso_app_access ON public.%I', t);
  END LOOP;
  IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'dso_app') THEN
    REVOKE ALL ON ALL TABLES IN SCHEMA public FROM dso_app;
    REVOKE ALL ON ALL FUNCTIONS IN SCHEMA public FROM dso_app;
    REVOKE USAGE ON SCHEMA public FROM dso_app;
  END IF;
END $$;

DO $$
DECLARE
  t text;
BEGIN
  FOREACH t IN ARRAY ARRAY[
    'admin_users', 'content_entries', 'media_assets', 'site_settings',
    'people_instrument_groups', 'people_instruments', 'people_musicians',
    'people_leadership_assignments', 'people_alumni', 'people_contributors'
  ] LOOP
    EXECUTE format('DROP TRIGGER IF EXISTS %I ON public.%I', t || '_touch_updated_at', t);
  END LOOP;
END $$;

DROP FUNCTION IF EXISTS public.dso_purge_security_records(interval);
DROP FUNCTION IF EXISTS public.dso_touch_updated_at();

ALTER TABLE public.admin_users DROP CONSTRAINT IF EXISTS admin_users_status_check;
ALTER TABLE public.admin_users DROP CONSTRAINT IF EXISTS admin_users_failed_login_count_check;
ALTER TABLE public.media_assets DROP CONSTRAINT IF EXISTS media_assets_status_check;
ALTER TABLE public.content_entries DROP CONSTRAINT IF EXISTS content_entries_status_check;
ALTER TABLE public.admin_sessions DROP CONSTRAINT IF EXISTS admin_sessions_expiry_check;

DROP INDEX IF EXISTS public.user_roles_role_idx;
DROP INDEX IF EXISTS public.user_roles_assigned_by_idx;
DROP INDEX IF EXISTS public.content_entries_created_by_idx;
DROP INDEX IF EXISTS public.content_entries_updated_by_idx;
DROP INDEX IF EXISTS public.content_revisions_created_by_idx;
DROP INDEX IF EXISTS public.site_settings_updated_by_idx;
DROP INDEX IF EXISTS public.people_musicians_portrait_idx;
DROP INDEX IF EXISTS public.people_alumni_portrait_idx;
DROP INDEX IF EXISTS public.people_contributors_image_idx;
DROP INDEX IF EXISTS public.people_record_revisions_created_by_idx;
DROP INDEX IF EXISTS public.admin_sessions_revoked_idx;

ALTER TABLE public.admin_users
  DROP COLUMN IF EXISTS failed_login_count,
  DROP COLUMN IF EXISTS locked_until,
  DROP COLUMN IF EXISTS password_changed_at;

DROP TABLE IF EXISTS public.security_rate_limits;

-- The dso_app role is cluster-wide. Drop it only if nothing else uses it:
-- DROP ROLE IF EXISTS dso_app;

COMMIT;
