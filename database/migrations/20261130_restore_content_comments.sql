-- Additive Production repair for the existing interaction feature.
-- Does not alter or delete existing rows/tables.
BEGIN;

CREATE TABLE IF NOT EXISTS public.content_comments (
  id BIGSERIAL PRIMARY KEY,
  ref_type VARCHAR(20) NOT NULL,
  ref_id INTEGER NOT NULL,
  user_id INTEGER NOT NULL REFERENCES public.users(id) ON DELETE CASCADE,
  parent_id BIGINT NULL REFERENCES public.content_comments(id) ON DELETE CASCADE,
  body TEXT NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'pending',
  is_pinned SMALLINT NOT NULL DEFAULT 0,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  moderated_by INTEGER NULL REFERENCES public.users(id) ON DELETE SET NULL,
  moderated_at TIMESTAMPTZ NULL,
  CONSTRAINT content_comments_status_check
    CHECK (status IN ('pending', 'approved', 'rejected'))
);

CREATE INDEX IF NOT EXISTS content_comments_ref
  ON public.content_comments(ref_type, ref_id, status, created_at);
CREATE INDEX IF NOT EXISTS content_comments_parent
  ON public.content_comments(parent_id);
CREATE INDEX IF NOT EXISTS content_comments_user
  ON public.content_comments(user_id, created_at);

ALTER TABLE public.content_comments ENABLE ROW LEVEL SECURITY;

-- This table is accessed only by the trusted PHP backend. The database role
-- used by that backend is project-scoped; public API roles get no direct access.
REVOKE ALL ON TABLE public.content_comments FROM PUBLIC, anon, authenticated;
GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public.content_comments
  TO jhd_runtime_caf1b3d2f6;
GRANT USAGE, SELECT ON SEQUENCE public.content_comments_id_seq
  TO jhd_runtime_caf1b3d2f6;

DROP POLICY IF EXISTS jhd_runtime_comments_select ON public.content_comments;
DROP POLICY IF EXISTS jhd_runtime_comments_insert ON public.content_comments;
DROP POLICY IF EXISTS jhd_runtime_comments_update ON public.content_comments;
DROP POLICY IF EXISTS jhd_runtime_comments_delete ON public.content_comments;
CREATE POLICY jhd_runtime_comments_select ON public.content_comments
  FOR SELECT TO jhd_runtime_caf1b3d2f6 USING (true);
CREATE POLICY jhd_runtime_comments_insert ON public.content_comments
  FOR INSERT TO jhd_runtime_caf1b3d2f6 WITH CHECK (true);
CREATE POLICY jhd_runtime_comments_update ON public.content_comments
  FOR UPDATE TO jhd_runtime_caf1b3d2f6 USING (true) WITH CHECK (true);
CREATE POLICY jhd_runtime_comments_delete ON public.content_comments
  FOR DELETE TO jhd_runtime_caf1b3d2f6 USING (true);

COMMIT;
