-- 0003 — Book and standalone audio/video view counters
-- Additive and repeat-safe: preserves all existing rows and counters.

ALTER TABLE public.books
    ADD COLUMN IF NOT EXISTS view_count INTEGER NOT NULL DEFAULT 0;

ALTER TABLE public.media_files
    ADD COLUMN IF NOT EXISTS view_count INTEGER NOT NULL DEFAULT 0;
