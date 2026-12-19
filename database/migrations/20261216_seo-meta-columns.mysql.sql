-- 20261216_seo-meta-columns.mysql.sql
-- افزودن فیلدهای اختیاری SEO (قابل بازگشت: حذف ستون‌ها وضعیت قبلی را بازمی‌گرداند).
-- افزودنی و سازگار با داده‌های قبلی؛ هیچ داده‌ای بازنویسی یا حذف نمی‌شود.
-- MySQL از IF NOT EXISTS در ADD COLUMN پشتیبانی نمی‌کند؛ اجرا فقط زمانی لازم است
-- که ستون وجود نداشته باشد (ستون‌ها از طریق reconciler برنامه نیز اضافه می‌شوند).

ALTER TABLE posts   ADD COLUMN seo_title       VARCHAR(300) NULL,
                    ADD COLUMN seo_description VARCHAR(500) NULL;
ALTER TABLE books   ADD COLUMN seo_title       VARCHAR(300) NULL,
                    ADD COLUMN seo_description VARCHAR(500) NULL;
ALTER TABLE lessons ADD COLUMN seo_title       VARCHAR(300) NULL,
                    ADD COLUMN seo_description VARCHAR(500) NULL;

-- rollback:
-- ALTER TABLE posts   DROP COLUMN seo_title, DROP COLUMN seo_description;
-- ALTER TABLE books   DROP COLUMN seo_title, DROP COLUMN seo_description;
-- ALTER TABLE lessons DROP COLUMN seo_title, DROP COLUMN seo_description;
