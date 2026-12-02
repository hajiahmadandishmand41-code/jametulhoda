-- Additive browser visitor registry for the public site.
-- No existing users, content, counters or stored objects are changed.
BEGIN;

CREATE TABLE IF NOT EXISTS public.site_visitors (
  visitor_hash CHAR(64) PRIMARY KEY,
  user_id INTEGER NULL REFERENCES public.users(id) ON DELETE SET NULL,
  first_seen TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  last_seen TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  visit_count BIGINT NOT NULL DEFAULT 1 CHECK (visit_count >= 1),
  last_path VARCHAR(255) NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS site_visitors_last_seen_idx
  ON public.site_visitors(last_seen DESC);
ALTER TABLE public.site_visitors ENABLE ROW LEVEL SECURITY;

-- Keep public Data API roles out; the trusted PHP runtime role uses an
-- explicit RLS policy, matching the existing content_comments access model.
DO $jhd_site_visitors_access$
BEGIN
  IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'anon')
     AND EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'authenticated')
     AND EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'jhd_runtime_caf1b3d2f6') THEN
    EXECUTE 'REVOKE ALL ON TABLE public.site_visitors FROM PUBLIC, anon, authenticated';
    EXECUTE 'GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public.site_visitors TO jhd_runtime_caf1b3d2f6';
    EXECUTE 'DROP POLICY IF EXISTS jhd_runtime_site_visitors_select ON public.site_visitors';
    EXECUTE 'DROP POLICY IF EXISTS jhd_runtime_site_visitors_insert ON public.site_visitors';
    EXECUTE 'DROP POLICY IF EXISTS jhd_runtime_site_visitors_update ON public.site_visitors';
    EXECUTE 'DROP POLICY IF EXISTS jhd_runtime_site_visitors_delete ON public.site_visitors';
    EXECUTE 'CREATE POLICY jhd_runtime_site_visitors_select ON public.site_visitors FOR SELECT TO jhd_runtime_caf1b3d2f6 USING (true)';
    EXECUTE 'CREATE POLICY jhd_runtime_site_visitors_insert ON public.site_visitors FOR INSERT TO jhd_runtime_caf1b3d2f6 WITH CHECK (true)';
    EXECUTE 'CREATE POLICY jhd_runtime_site_visitors_update ON public.site_visitors FOR UPDATE TO jhd_runtime_caf1b3d2f6 USING (true) WITH CHECK (true)';
    EXECUTE 'CREATE POLICY jhd_runtime_site_visitors_delete ON public.site_visitors FOR DELETE TO jhd_runtime_caf1b3d2f6 USING (true)';
  END IF;
END
$jhd_site_visitors_access$;

COMMIT;
