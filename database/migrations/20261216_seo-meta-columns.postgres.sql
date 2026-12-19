-- 20261216_seo-meta-columns.postgres.sql
-- افزودن فیلدهای اختیاری SEO (قابل بازگشت: حذف ستون‌ها وضعیت قبلی را بازمی‌گرداند).
-- افزودنی و سازگار با داده‌های قبلی؛ هیچ داده‌ای بازنویسی یا حذف نمی‌شود.

ALTER TABLE posts   ADD COLUMN IF NOT EXISTS seo_title       VARCHAR(300) NULL;
ALTER TABLE posts   ADD COLUMN IF NOT EXISTS seo_description VARCHAR(500) NULL;
ALTER TABLE books   ADD COLUMN IF NOT EXISTS seo_title       VARCHAR(300) NULL;
ALTER TABLE books   ADD COLUMN IF NOT EXISTS seo_description VARCHAR(500) NULL;
ALTER TABLE lessons ADD COLUMN IF NOT EXISTS seo_title       VARCHAR(300) NULL;
ALTER TABLE lessons ADD COLUMN IF NOT EXISTS seo_description VARCHAR(500) NULL;

-- rollback:
-- ALTER TABLE posts   DROP COLUMN IF EXISTS seo_title, DROP COLUMN IF EXISTS seo_description;
-- ALTER TABLE books   DROP COLUMN IF EXISTS seo_title, DROP COLUMN IF EXISTS seo_description;
-- ALTER TABLE lessons DROP COLUMN IF EXISTS seo_title, DROP COLUMN IF EXISTS seo_description;
