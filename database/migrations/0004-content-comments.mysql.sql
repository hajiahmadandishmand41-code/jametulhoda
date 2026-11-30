-- ═══════════════════════════════════════════════════════════════════════════
-- 0004 — نظرات کاربران (content_comments) — MySQL / MariaDB (InfinityFree)
-- ═══════════════════════════════════════════════════════════════════════════
-- افزایشی و قابل اجرای دوباره (CREATE TABLE IF NOT EXISTS).
-- نصب تازه: همان DDL در database/database.mysql.sql هم هست و
-- `php bin/migrate.php` آن را می‌سازد.
--
-- بازگشت (فقط دادهٔ نظرات را برمی‌دارد):
--   DROP TABLE IF EXISTS content_comments;

CREATE TABLE IF NOT EXISTS content_comments (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  ref_type     VARCHAR(20) NOT NULL,
  ref_id       INT NOT NULL,
  user_id      INT NOT NULL,
  parent_id    BIGINT UNSIGNED NULL,
  body         TEXT NOT NULL,
  status       VARCHAR(20) NOT NULL DEFAULT 'pending',
  is_pinned    TINYINT NOT NULL DEFAULT 0,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  moderated_by INT NULL,
  moderated_at DATETIME NULL,
  PRIMARY KEY (id),
  KEY content_comments_ref (ref_type, ref_id, status, created_at),
  KEY content_comments_parent (parent_id),
  KEY content_comments_user (user_id, created_at),
  CONSTRAINT content_comments_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT content_comments_parent_fk FOREIGN KEY (parent_id) REFERENCES content_comments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
