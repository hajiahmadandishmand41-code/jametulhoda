-- ═══════════════════════════════════════════════════════════════════════════
-- 0004 — نظرات کاربران (content_comments) — PostgreSQL / Supabase / Neon
-- ═══════════════════════════════════════════════════════════════════════════
-- افزایشی و قابل اجرای دوباره: هیچ جدول، ستون یا ردیف موجودی تغییر نمی‌کند.
-- نصب تازه: همان DDL در database/database.postgres.sql هم هست و
-- `php bin/migrate.php` آن را می‌سازد.
--
-- بازگشت (فقط دادهٔ نظرات را برمی‌دارد؛ مطالب/کاربران/لایک‌ها دست‌نخورده‌اند):
--   DROP TABLE IF EXISTS content_comments;
-- پیش از بازگشت از دیتابیس نسخهٔ پشتیبان بگیرید.

CREATE TABLE IF NOT EXISTS content_comments (
  id           BIGSERIAL PRIMARY KEY,
  ref_type     VARCHAR(20) NOT NULL,
  ref_id       INTEGER NOT NULL,
  user_id      INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  parent_id    BIGINT NULL REFERENCES content_comments(id) ON DELETE CASCADE,
  body         TEXT NOT NULL,
  status       VARCHAR(20) NOT NULL DEFAULT 'pending',
  is_pinned    SMALLINT NOT NULL DEFAULT 0,
  created_at   TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  updated_at   TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  moderated_by INTEGER NULL REFERENCES users(id) ON DELETE SET NULL,
  moderated_at TIMESTAMPTZ NULL,
  CONSTRAINT content_comments_status_check CHECK (status IN ('pending','approved','rejected'))
);
CREATE INDEX IF NOT EXISTS content_comments_ref ON content_comments(ref_type, ref_id, status, created_at);
CREATE INDEX IF NOT EXISTS content_comments_parent ON content_comments(parent_id);
CREATE INDEX IF NOT EXISTS content_comments_user ON content_comments(user_id, created_at);

-- RLS مثل content_view_receipts: دسترسی مستقیم با کلید عمومی مسدود،
-- برنامه با نقش سرور (owner) کار می‌کند.
ALTER TABLE content_comments ENABLE ROW LEVEL SECURITY;
