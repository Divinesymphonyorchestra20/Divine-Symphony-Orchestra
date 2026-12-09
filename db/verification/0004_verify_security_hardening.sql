-- Read-only checks for 0004_security_hardening.sql. Run as the database owner.

-- Tables in public without RLS (expect zero rows).
SELECT tablename AS rls_disabled
FROM pg_tables
WHERE schemaname = 'public' AND NOT rowsecurity;

-- Rows that would fail the NOT VALID constraints (expect zero rows before VALIDATE).
SELECT 'admin_users.status' AS check_name, status AS value, count(*) FROM public.admin_users
WHERE status NOT IN ('invited', 'active', 'suspended', 'disabled') GROUP BY status
UNION ALL
SELECT 'media_assets.status', status, count(*) FROM public.media_assets
WHERE status NOT IN ('draft', 'published', 'archived') GROUP BY status
UNION ALL
SELECT 'content_entries.status', status, count(*) FROM public.content_entries
WHERE status NOT IN ('draft', 'published', 'unpublished', 'archived', 'submitted', 'reviewing', 'contacted', 'closed') GROUP BY status
UNION ALL
SELECT 'admin_sessions.expiry', 'expires_at <= created_at', count(*) FROM public.admin_sessions
WHERE expires_at <= created_at HAVING count(*) > 0;

-- When the query above returns nothing, the constraints can be validated:
--   ALTER TABLE public.admin_users VALIDATE CONSTRAINT admin_users_status_check;
--   ALTER TABLE public.admin_users VALIDATE CONSTRAINT admin_users_failed_login_count_check;
--   ALTER TABLE public.media_assets VALIDATE CONSTRAINT media_assets_status_check;
--   ALTER TABLE public.content_entries VALIDATE CONSTRAINT content_entries_status_check;
--   ALTER TABLE public.admin_sessions VALIDATE CONSTRAINT admin_sessions_expiry_check;

-- Application role privileges (expect no UPDATE/DELETE on audit or revision tables).
SELECT table_name, string_agg(privilege_type, ', ' ORDER BY privilege_type) AS privileges
FROM information_schema.role_table_grants
WHERE grantee = 'dso_app' AND table_schema = 'public'
GROUP BY table_name
ORDER BY table_name;

-- Function ACLs (expect no '=X/' entry, which would mean EXECUTE for PUBLIC).
SELECT p.proname, p.proacl
FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
WHERE n.nspname = 'public' AND p.proname LIKE 'dso_%';
