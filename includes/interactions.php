<?php
/**
 * interactions.php — لایک و نظرات محتوا (هستهٔ مشترک وب و API)
 *
 * این فایل تنها مرجع منطق «تعامل اجتماعی» است:
 *   • لایک: همان جدول موجود `content_likes` (قید یکتایی user/ref) — هیچ شمارندهٔ
 *     ساختگی پذیرفته نمی‌شود و همیشه از COUNT(*) خوانده می‌شود.
 *   • نظر: جدول افزایشی `content_comments` با وضعیت pending/approved/rejected.
 *   • رندر نوار تعامل و حباب‌های نظرات، برای صفحهٔ جزئیات و پاسخ JSON یکسان.
 *
 * اصول امنیتی
 * ────────────
 *   • هر نوشتن: کاربر واردشده + توکن CSRF + محدودیت نرخ + اعتبارسنجی سمت سرور.
 *   • متن نظر فقط متن ساده است؛ خروجی با htmlspecialchars و nl2br چاپ می‌شود.
 *   • نوع محتوا (ref_type) و شناسه (ref_id) فقط از allowlist و عدد صحیح می‌آیند؛
 *     هیچ رشتهٔ کاربری داخل SQL قرار نمی‌گیرد.
 *   • نام نمایشی و تصویر نمایه تنها فیلدهای هویتی هستند که منتشر می‌شوند؛ ایمیل
 *     و شمارهٔ تلفن هرگز به خروجی عمومی راه نمی‌یابند.
 *   • حذف: مدیر/کارمند هر نظری را (با پاسخ‌هایش) حذف می‌کند؛ نویسنده فقط نظر
 *     خودش را و تنها وقتی پاسخ ندارد.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/auth.php';

if (!defined('JHD_INTERACTION_TYPES')) {
    /** انواع محتوایی که لایک و نظر می‌پذیرند — همان allowlist اپ موبایل. */
    define('JHD_INTERACTION_TYPES', ['post', 'book', 'lesson', 'media']);
}
if (!defined('JHD_COMMENT_MAX_LENGTH')) define('JHD_COMMENT_MAX_LENGTH', 1500);
if (!defined('JHD_COMMENT_MIN_LENGTH')) define('JHD_COMMENT_MIN_LENGTH', 2);

// ─── ابزارهای عمومی ─────────────────────────────────────────────────────────

/** رقم‌های لاتین را فارسی نمایش می‌دهد (برای شمارنده‌ها و زمان نسبی). */
function jhd_fa_digits(string $value): string
{
    return strtr($value, [
        '0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴',
        '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹',
    ]);
}

/** شمارندهٔ خوانا: ۱٬۲۳۴ (فارسی، با جداکنندهٔ هزارگان). */
function jhd_count_label(int $number): string
{
    return jhd_fa_digits(number_format(max(0, $number), 0, '.', '٬'));
}

function jhd_interaction_type_valid(string $refType): bool
{
    return in_array($refType, JHD_INTERACTION_TYPES, true);
}

/** آیا جدول‌های تعامل ساخته شده‌اند؟ (یک کوئری و یک‌بار در هر درخواست) */
function jhd_interactions_ready(): bool
{
    static $ready = null;
    if ($ready !== null) return $ready;
    $db = tryGetDB();
    if ($db === null) return $ready = false;
    try {
        switch (databaseDriver()) {
            case 'sqlite':
                $stmt = $db->prepare("SELECT COUNT(DISTINCT name) FROM sqlite_master WHERE type='table' AND name IN (?, ?)");
                break;
            case 'mysql':
                $stmt = $db->prepare('SELECT COUNT(DISTINCT TABLE_NAME) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?)');
                break;
            default:
                $stmt = $db->prepare('SELECT COUNT(DISTINCT table_name) FROM information_schema.tables WHERE table_schema = current_schema() AND table_name IN (?, ?)');
                break;
        }
        $stmt->execute(['content_likes', 'content_comments']);
        return $ready = ((int)$stmt->fetchColumn() === 2);
    } catch (Throwable $e) {
        error_log('Interaction schema check failed: ' . get_class($e));
        return $ready = false;
    }
}

/** آیا این جدول از پیش ساخته شده است؟ نام جدول فقط از allowlist می‌آید. */
function jhd_interaction_table_exists(string $table): bool
{
    if (!in_array($table, ['content_likes', 'content_comments'], true)) return false;
    static $cache = [];
    if (array_key_exists($table, $cache)) return $cache[$table];
    $db = tryGetDB();
    if ($db === null) return $cache[$table] = false;
    try {
        switch (databaseDriver()) {
            case 'sqlite':
                $stmt = $db->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name=?");
                $stmt->execute([$table]);
                return $cache[$table] = (int)$stmt->fetchColumn() > 0;
            case 'mysql':
                $stmt = $db->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
                $stmt->execute([$table]);
                return $cache[$table] = (int)$stmt->fetchColumn() > 0;
            default:
                $stmt = $db->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = ?');
                $stmt->execute([$table]);
                return $cache[$table] = (int)$stmt->fetchColumn() > 0;
        }
    } catch (Throwable $e) {
        error_log('Interaction schema check failed: ' . get_class($e));
        return $cache[$table] = false;
    }
}

/** آیا محتوای موردنظر موجود و منتشرشده است؟ */
function jhd_interaction_content_exists(string $refType, int $refId): bool
{
    if ($refId < 1 || !jhd_interaction_type_valid($refType)) return false;
    $db = tryGetDB();
    if ($db === null) return false;
    try {
        $sql = match ($refType) {
            'post'   => "SELECT COUNT(*) FROM posts WHERE id = ? AND status = 'published'",
            'book'   => "SELECT COUNT(*) FROM books WHERE id = ? AND status = 'published'",
            'lesson' => "SELECT COUNT(*) FROM lessons WHERE id = ? AND status = 'published'",
            default  => "SELECT COUNT(*) FROM media_files m WHERE m.id = ? AND m.kind IN ('audio','video')
                          AND ((m.ref_type = 'post' AND EXISTS (SELECT 1 FROM posts p WHERE p.id = m.ref_id AND p.status = 'published'))
                            OR (m.ref_type = 'lesson' AND EXISTS (SELECT 1 FROM lessons l WHERE l.id = m.ref_id AND l.status = 'published'))
                            OR (m.ref_type = 'book' AND EXISTS (SELECT 1 FROM books b WHERE b.id = m.ref_id AND b.status = 'published')))",
        };
        $stmt = $db->prepare($sql);
        $stmt->execute([$refId]);
        return (int)$stmt->fetchColumn() > 0;
    } catch (Throwable $e) {
        return false;
    }
}

/** نام نمایشی محتوا برای پنل مدیریت: «عنوان» — بدون هیچ دادهٔ خصوصی. */
function jhd_interaction_content_title(string $refType, int $refId): string
{
    if ($refId < 1 || !jhd_interaction_type_valid($refType)) return '';
    $db = tryGetDB();
    if ($db === null) return '';
    try {
        $sql = match ($refType) {
            'book'   => 'SELECT title FROM books WHERE id = ?',
            'lesson' => 'SELECT title FROM lessons WHERE id = ?',
            'media'  => "SELECT COALESCE(NULLIF(title,''), file_path) FROM media_files WHERE id = ?",
            default  => 'SELECT title FROM posts WHERE id = ?',
        };
        $stmt = $db->prepare($sql);
        $stmt->execute([$refId]);
        $title = (string)($stmt->fetchColumn() ?: '');
        return $title;
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * نشانی عمومی محتوای تعامل‌دار برای پیوند از پنل مدیریت.
 * صفحه‌های جزئیات با slug (و رسانه با kind/id) کار می‌کنند، نه با id خالی؛
 * بنابراین پیش از ساخت نشانی، همان کلید یکتا خوانده می‌شود.
 */
function jhd_interaction_content_url(string $refType, int $refId): string
{
    if ($refId < 1 || !jhd_interaction_type_valid($refType)) return url();
    $db = tryGetDB();
    if ($db === null) return url();
    try {
        if ($refType === 'media') {
            $stmt = $db->prepare("SELECT kind FROM media_files WHERE id = ? AND kind IN ('audio','video') LIMIT 1");
            $stmt->execute([$refId]);
            $kind = (string)($stmt->fetchColumn() ?: '');
            return $kind !== '' ? mediaUrl($kind, $refId) : url('media');
        }
        if ($refType === 'book') {
            $stmt = $db->prepare('SELECT slug FROM books WHERE id = ? LIMIT 1');
            $stmt->execute([$refId]);
            $slug = (string)($stmt->fetchColumn() ?: '');
            return $slug !== '' ? url('book', ['slug' => $slug]) : url('book', ['id' => $refId]);
        }
        if ($refType === 'lesson') {
            $stmt = $db->prepare('SELECT slug FROM lessons WHERE id = ? LIMIT 1');
            $stmt->execute([$refId]);
            $slug = (string)($stmt->fetchColumn() ?: '');
            return $slug !== '' ? lessonUrl($slug) : url('lessons');
        }
        $stmt = $db->prepare('SELECT slug, post_type FROM posts WHERE id = ? LIMIT 1');
        $stmt->execute([$refId]);
        $row = $stmt->fetch();
        if ($row && (string)$row['slug'] !== '') return postUrl($row);
        return url('articles');
    } catch (Throwable $e) {
        error_log('Interaction content URL failed: ' . get_class($e));
        return url();
    }
}

// ─── تنظیمات تعامل (همان جدول settings؛ بدون جدول تازه) ─────────────────────

/** @return array{likes:bool,comments:bool,require_approval:bool,replies:bool,per_page:int} */
function jhd_interaction_settings(): array
{
    static $cache = null;
    if ($cache !== null) return $cache;
    $perPage = (int)getSetting('comments_per_page', '5');
    if ($perPage < 3) $perPage = 3;
    if ($perPage > 20) $perPage = 20;
    $cache = [
        'likes'            => getSetting('likes_enabled', '1') !== '0',
        'comments'         => getSetting('comments_enabled', '1') !== '0',
        'require_approval' => getSetting('comments_require_approval', '1') !== '0',
        'replies'          => getSetting('comments_allow_replies', '1') !== '0',
        'per_page'         => $perPage,
    ];
    return $cache;
}

function jhd_likes_enabled(): bool { return jhd_interaction_settings()['likes']; }
function jhd_comments_enabled(): bool { return jhd_interaction_settings()['comments']; }
function jhd_comments_require_approval(): bool { return jhd_interaction_settings()['require_approval']; }

/** جایگزین درخواست‌های تکراری/سریع؛ الگوی موجود login_limits. */
function jhd_interaction_rate_limited(string $bucket, string $identity, int $limit): bool
{
    if ($limit < 1) return false;
    $db = tryGetDB();
    if ($db === null) return true; // بدون دیتابیس، نوشتن ممکن نیست
    try {
        $key = hash('sha256', 'engage:' . $bucket . ':' . $identity);
        return recordLoginAttempt($db, $key) > $limit;
    } catch (Throwable $e) {
        error_log('Interaction limiter unavailable: ' . get_class($e));
        return false; // خطای محدودکننده نباید کل قابلیت را ببندد
    }
}

// ─── لایک ───────────────────────────────────────────────────────────────────

function jhd_like_count(string $refType, int $refId): int
{
    if (!jhd_interaction_type_valid($refType) || $refId < 1) return 0;
    try {
        $stmt = getDB()->prepare('SELECT COUNT(*) FROM content_likes WHERE ref_type = ? AND ref_id = ?');
        $stmt->execute([$refType, $refId]);
        return (int)$stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

function jhd_viewer_liked(string $refType, int $refId, ?array $viewer): bool
{
    if ($viewer === null || (int)($viewer['id'] ?? 0) < 1) return false;
    if (!jhd_interaction_type_valid($refType) || $refId < 1) return false;
    try {
        $stmt = getDB()->prepare('SELECT COUNT(*) FROM content_likes WHERE user_id = ? AND ref_type = ? AND ref_id = ?');
        $stmt->execute([(int)$viewer['id'], $refType, $refId]);
        return (int)$stmt->fetchColumn() > 0;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * ثبت/برداشتن لایک — idempotent و مقاوم در برابر درخواست هم‌زمان.
 * قید یکتایی جدول تضمین می‌کند یک کاربر یک محتوا را فقط یک‌بار بپسندد.
 */
function jhd_set_like(string $refType, int $refId, int $userId, bool $liked): bool
{
    if ($userId < 1 || $refId < 1 || !jhd_interaction_type_valid($refType)) return false;
    try {
        $db = getDB();
        if ($liked) {
            if (databaseDriver() === 'mysql') {
                $db->prepare('INSERT IGNORE INTO content_likes (user_id, ref_type, ref_id) VALUES (?, ?, ?)')
                   ->execute([$userId, $refType, $refId]);
            } elseif (databaseDriver() === 'sqlite') {
                $db->prepare('INSERT OR IGNORE INTO content_likes (user_id, ref_type, ref_id) VALUES (?, ?, ?)')
                   ->execute([$userId, $refType, $refId]);
            } else {
                $db->prepare('INSERT INTO content_likes (user_id, ref_type, ref_id) VALUES (?, ?, ?) ON CONFLICT (user_id, ref_type, ref_id) DO NOTHING')
                   ->execute([$userId, $refType, $refId]);
            }
        } else {
            $db->prepare('DELETE FROM content_likes WHERE user_id = ? AND ref_type = ? AND ref_id = ?')
               ->execute([$userId, $refType, $refId]);
        }
        return true;
    } catch (Throwable $e) {
        error_log('Like write failed: ' . get_class($e));
        return false;
    }
}

// ─── نظرات: خواندن ──────────────────────────────────────────────────────────

function jhd_comment_count(string $refType, int $refId): int
{
    if (!jhd_interaction_type_valid($refType) || $refId < 1) return 0;
    try {
        $stmt = getDB()->prepare("SELECT COUNT(*) FROM content_comments WHERE ref_type = ? AND ref_id = ? AND status = 'approved'");
        $stmt->execute([$refType, $refId]);
        return (int)$stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

function jhd_comment_status_labels(): array
{
    return [
        'pending'  => 'در انتظار تأیید',
        'approved' => 'منتشرشده',
        'rejected' => 'ردشده',
    ];
}

/**
 * یک صفحه از نظرات (جدیدترین‌ها اول) + پاسخ‌های همان صفحه.
 *
 * @return array{items:array<int,array<string,mixed>>,total:int,page:int,per_page:int,has_more:bool}
 */
function jhd_comment_page(string $refType, int $refId, ?array $viewer, int $page = 1, int $perPage = 5): array
{
    $empty = ['items' => [], 'total' => 0, 'page' => 1, 'per_page' => max(1, $perPage), 'has_more' => false];
    if (!jhd_interaction_type_valid($refType) || $refId < 1) return $empty;
    $page = max(1, $page);
    $perPage = max(1, min(20, $perPage));
    $viewerId = (int)($viewer['id'] ?? 0);
    $isStaff = $viewerId > 0 && jhd_role_is_staff((string)($viewer['role'] ?? ''));
    $db = tryGetDB();
    if ($db === null) return $empty;

    // دیدپذیری: نظرات تأییدشده برای همه؛ نظر در انتظار فقط برای نویسنده‌اش؛
    // کارکنان (مدیران) همه را برای بازبینی می‌بینند.
    $visibility = "status = 'approved'";
    $visibilityParams = [];
    if ($viewerId > 0) {
        if ($isStaff) {
            $visibility = "status IN ('approved','pending')";
        } else {
            $visibility = "(status = 'approved' OR (user_id = ? AND status = 'pending'))";
            $visibilityParams[] = $viewerId;
        }
    }

    try {
        $countStmt = $db->prepare("SELECT COUNT(*) FROM content_comments WHERE ref_type = ? AND ref_id = ? AND status = 'approved'");
        $countStmt->execute([$refType, $refId]);
        $total = (int)$countStmt->fetchColumn();

        $offset = ($page - 1) * $perPage;
        $listStmt = $db->prepare(
            "SELECT c.id, c.parent_id, c.body, c.status, c.created_at, c.user_id,
                    u.full_name, u.avatar
             FROM content_comments c
             JOIN users u ON u.id = c.user_id
             WHERE c.ref_type = ? AND c.ref_id = ? AND c.parent_id IS NULL AND $visibility
             ORDER BY c.created_at DESC, c.id DESC
             LIMIT " . (int)$perPage . ' OFFSET ' . (int)$offset
        );
        $listStmt->execute(array_merge([$refType, $refId], $visibilityParams));
        $rows = $listStmt->fetchAll();
        if (!$rows) {
            return ['items' => [], 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'has_more' => false];
        }

        $ids = array_map(static fn(array $r): int => (int)$r['id'], $rows);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $replyStmt = $db->prepare(
            "SELECT c.id, c.parent_id, c.body, c.status, c.created_at, c.user_id,
                    u.full_name, u.avatar
             FROM content_comments c
             JOIN users u ON u.id = c.user_id
             WHERE c.parent_id IN ($placeholders) AND $visibility
             ORDER BY c.created_at ASC, c.id ASC"
        );
        $replyStmt->execute(array_merge($ids, $visibilityParams));
        $replies = [];
        foreach ($replyStmt->fetchAll() as $reply) {
            $replies[(int)$reply['parent_id']][] = $reply;
        }

        $items = [];
        foreach ($rows as $row) {
            $item = jhd_comment_shape($row, $viewerId, $isStaff);
            $item['replies'] = array_map(
                static fn(array $reply): array => jhd_comment_shape($reply, $viewerId, $isStaff),
                $replies[(int)$row['id']] ?? []
            );
            $items[] = $item;
        }

        return [
            'items'    => $items,
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
            'has_more' => ($offset + count($rows)) < $total,
        ];
    } catch (Throwable $e) {
        error_log('Comment page failed: ' . get_class($e));
        return $empty;
    }
}

/** یک ردیف نظر را به آرایهٔ خروجی (امن برای JSON و رندر) تبدیل می‌کند. */
function jhd_comment_shape(array $row, int $viewerId, bool $isStaff): array
{
    $authorId = (int)$row['user_id'];
    $name = trim((string)($row['full_name'] ?? ''));
    if ($name === '') $name = 'کاربر جامعه‌الهدی';
    $status = (string)($row['status'] ?? 'approved');
    $created = (string)($row['created_at'] ?? '');
    $own = $viewerId > 0 && $authorId === $viewerId;
    $body = (string)($row['body'] ?? '');
    return [
        'id'         => (int)$row['id'],
        'parent_id'  => $row['parent_id'] !== null ? (int)$row['parent_id'] : null,
        'body'       => $body,
        'status'     => $status,
        'author'     => $name,
        'initial'    => mb_substr($name, 0, 1, 'UTF-8'),
        'avatar'     => (string)($row['avatar'] ?? ''),
        'created_at' => $created,
        'time_label' => $created !== '' ? jhd_fa_digits(timeAgo($created)) : '',
        'date_label' => $created !== '' ? persianDate($created) : '',
        'is_own'     => $own,
        'can_delete' => $own || $isStaff,
        'pending'    => $status === 'pending',
    ];
}

// ─── نظرات: نوشتن ───────────────────────────────────────────────────────────

/**
 * اعتبارسنجی متن نظر. فقط متن ساده؛ HTML و کاراکترهای کنترلی پذیرفته نمی‌شوند.
 *
 * @return array{ok:bool,body?:string,error?:string}
 */
function jhd_normalize_comment_body(mixed $raw): array
{
    if (!is_string($raw)) return ['ok' => false, 'error' => 'متن نظر معتبر نیست.'];
    if (strlen($raw) > 20000) return ['ok' => false, 'error' => 'متن نظر بیش از حد طولانی است.'];
    $text = str_replace(["\r\n", "\r"], "\n", $raw);
    $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? $text;
    $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
    $text = trim($text);
    $length = mb_strlen($text, 'UTF-8');
    if ($length < JHD_COMMENT_MIN_LENGTH) return ['ok' => false, 'error' => 'متن نظر خیلی کوتاه است.'];
    if ($length > JHD_COMMENT_MAX_LENGTH) {
        return ['ok' => false, 'error' => 'متن نظر باید حداکثر ' . jhd_count_label(JHD_COMMENT_MAX_LENGTH) . ' نویسه باشد.'];
    }
    return ['ok' => true, 'body' => $text];
}

/**
 * ثبت نظر. همهٔ قواعد (ورود، فعال‌بودن، نوع محتوا، نرخ، تکراری) اینجا اعمال
 * می‌شود تا وب و API یک رفتار داشته باشند.
 *
 * @return array{ok:bool,comment?:array<string,mixed>,status?:string,error?:string,code?:string,http?:int}
 */
function jhd_create_comment(string $refType, int $refId, mixed $rawBody, mixed $rawParent, ?array $viewer): array
{
    $settings = jhd_interaction_settings();
    if (!$settings['comments']) return ['ok' => false, 'error' => 'بخش نظرات در این سایت غیرفعال است.', 'code' => 'comments_disabled', 'http' => 403];
    if ($viewer === null || (int)($viewer['id'] ?? 0) < 1) {
        return ['ok' => false, 'error' => 'برای ثبت نظر باید وارد حساب کاربری شوید.', 'code' => 'auth_required', 'http' => 401];
    }
    if (!jhd_interaction_type_valid($refType) || $refId < 1) {
        return ['ok' => false, 'error' => 'نوع یا شناسهٔ محتوا معتبر نیست.', 'code' => 'invalid_request', 'http' => 422];
    }
    if (!jhd_interaction_content_exists($refType, $refId)) {
        return ['ok' => false, 'error' => 'محتوای موردنظر پیدا نشد.', 'code' => 'not_found', 'http' => 404];
    }
    $body = jhd_normalize_comment_body($rawBody);
    if (empty($body['ok'])) {
        return ['ok' => false, 'error' => (string)($body['error'] ?? 'متن نظر معتبر نیست.'), 'code' => 'invalid_body', 'http' => 422];
    }

    $userId = (int)$viewer['id'];
    // محدودیت نرخ: هم حساب و هم نشانی شبکه؛ اسپم دکمه و ربات ساده را می‌بندد.
    if (jhd_interaction_rate_limited('comment-user', (string)$userId, 12)
        || jhd_interaction_rate_limited('comment-ip', clientIp(), 30)) {
        return ['ok' => false, 'error' => 'تعداد نظرات ارسالی بیش از حد مجاز است. کمی بعد دوباره تلاش کنید.', 'code' => 'rate_limited', 'http' => 429];
    }

    try {
        $db = getDB();

        // تکرار ارسال (همان متن، همان محتوا، کمتر از ۹۰ ثانیه) accepted نمی‌شود.
        $dupe = $db->prepare('SELECT created_at FROM content_comments WHERE user_id = ? AND ref_type = ? AND ref_id = ? AND body = ? ORDER BY id DESC LIMIT 1');
        $dupe->execute([$userId, $refType, $refId, (string)$body['body']]);
        $lastAt = $dupe->fetchColumn();
        if ($lastAt !== false && $lastAt !== null && (time() - (int)strtotime((string)$lastAt)) < 90) {
            return ['ok' => false, 'error' => 'همین نظر را چند لحظه پیش ثبت کرده‌اید.', 'code' => 'duplicate', 'http' => 409];
        }

        // پاسخ فقط به نظر موجودِ همان محتوا و فقط یک سطح عمق.
        $parentId = null;
        if ($rawParent !== null && $rawParent !== '' && $settings['replies']) {
            $candidate = is_numeric($rawParent) ? (int)$rawParent : 0;
            if ($candidate > 0) {
                $parentStmt = $db->prepare("SELECT id, parent_id, user_id, status FROM content_comments WHERE id = ? AND ref_type = ? AND ref_id = ? LIMIT 1");
                $parentStmt->execute([$candidate, $refType, $refId]);
                $parent = $parentStmt->fetch();
                if ($parent && (string)$parent['status'] === 'approved') {
                    $parentId = $parent['parent_id'] !== null ? (int)$parent['parent_id'] : (int)$parent['id'];
                }
            }
        }

        $status = $settings['require_approval'] ? 'pending' : 'approved';
        // SQLite (فقط توسعهٔ محلی) CURRENT_TIMESTAMP را UTC می‌نویسد، در حالی که
        // بقیهٔ سایت زمان محلی کابل را مبنا دارد؛ برای یکدستی زمانِ نمایش،
        // مقدار را صریح می‌نویسیم. PostgreSQL/MySQL همان DEFAULT خودشان را دارند.
        if (databaseDriver() === 'sqlite') {
            $now = date('Y-m-d H:i:s');
            $insert = $db->prepare('INSERT INTO content_comments (ref_type, ref_id, user_id, parent_id, body, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?) RETURNING id');
            $insert->execute([$refType, $refId, $userId, $parentId, (string)$body['body'], $status, $now, $now]);
            $newId = (int)$insert->fetchColumn();
        } elseif (databaseDriver() === 'mysql') {
            // MySQL/MariaDB: RETURNING ندارد؛ lastInsertId همان اتصال را می‌خواند.
            $insert = $db->prepare('INSERT INTO content_comments (ref_type, ref_id, user_id, parent_id, body, status) VALUES (?, ?, ?, ?, ?, ?)');
            $insert->execute([$refType, $refId, $userId, $parentId, (string)$body['body'], $status]);
            $newId = (int)$db->lastInsertId();
        } else {
            // PostgreSQL: RETURNING id تنها راه قابل‌اعتماد برای شناسهٔ تازه است.
            $insert = $db->prepare('INSERT INTO content_comments (ref_type, ref_id, user_id, parent_id, body, status) VALUES (?, ?, ?, ?, ?, ?) RETURNING id');
            $insert->execute([$refType, $refId, $userId, $parentId, (string)$body['body'], $status]);
            $newId = (int)$insert->fetchColumn();
        }

        $rowStmt = $db->prepare('SELECT c.id, c.parent_id, c.body, c.status, c.created_at, c.user_id, u.full_name, u.avatar
                                 FROM content_comments c JOIN users u ON u.id = c.user_id WHERE c.id = ?');
        $rowStmt->execute([$newId]);
        $row = $rowStmt->fetch();
        if (!$row) return ['ok' => false, 'error' => 'ثبت نظر انجام نشد.', 'code' => 'insert_failed', 'http' => 500];

        return [
            'ok'      => true,
            'comment' => jhd_comment_shape($row, $userId, jhd_role_is_staff((string)($viewer['role'] ?? ''))),
            'status'  => $status,
        ];
    } catch (Throwable $e) {
        error_log('Comment insert failed: ' . get_class($e));
        return ['ok' => false, 'error' => 'ثبت نظر در این لحظه ممکن نیست. بعداً دوباره تلاش کنید.', 'code' => 'unavailable', 'http' => 503];
    }
}

/**
 * حذف نظر: مدیر/کارمند هر نظری را با پاسخ‌هایش؛ نویسنده فقط نظر خودش را و
 * تنها اگر پاسخی ندارد (تا نوشتهٔ دیگران پاک نشود).
 *
 * @return array{ok:bool,error?:string,code?:string,http?:int}
 */
function jhd_delete_comment(int $commentId, ?array $viewer): array
{
    if ($viewer === null || (int)($viewer['id'] ?? 0) < 1) {
        return ['ok' => false, 'error' => 'برای حذف نظر باید وارد شوید.', 'code' => 'auth_required', 'http' => 401];
    }
    if ($commentId < 1) return ['ok' => false, 'error' => 'شناسهٔ نظر معتبر نیست.', 'code' => 'invalid_request', 'http' => 422];
    $userId = (int)$viewer['id'];
    $isStaff = jhd_role_is_staff((string)($viewer['role'] ?? ''));
    try {
        $db = getDB();
        $stmt = $db->prepare('SELECT id, user_id FROM content_comments WHERE id = ? LIMIT 1');
        $stmt->execute([$commentId]);
        $row = $stmt->fetch();
        if (!$row) return ['ok' => false, 'error' => 'نظر پیدا نشد.', 'code' => 'not_found', 'http' => 404];
        $own = (int)$row['user_id'] === $userId;
        if (!$own && !$isStaff) {
            return ['ok' => false, 'error' => 'اجازهٔ حذف این نظر را ندارید.', 'code' => 'forbidden', 'http' => 403];
        }
        if ($own && !$isStaff) {
            $replyStmt = $db->prepare('SELECT COUNT(*) FROM content_comments WHERE parent_id = ?');
            $replyStmt->execute([$commentId]);
            if ((int)$replyStmt->fetchColumn() > 0) {
                return ['ok' => false, 'error' => 'این نظر پاسخ دارد و قابل حذف نیست.', 'code' => 'has_replies', 'http' => 409];
            }
        }
        $db->prepare('DELETE FROM content_comments WHERE id = ?')->execute([$commentId]);
        return ['ok' => true];
    } catch (Throwable $e) {
        error_log('Comment delete failed: ' . get_class($e));
        return ['ok' => false, 'error' => 'حذف نظر انجام نشد.', 'code' => 'unavailable', 'http' => 503];
    }
}

// ─── API helpers (JSON) ─────────────────────────────────────────────────────

/** پاسخ JSON با هدرهای امن و بدون کش. */
function jhd_json_response(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    exit;
}

/** بدنهٔ درخواست: JSON یا فرم؛ فقط آرایهٔ انجمنی و با سقف اندازه. */
function jhd_request_payload(): array
{
    $length = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($length > 32768) {
        jhd_json_response(['ok' => false, 'error' => 'حجم درخواست بیش از حد مجاز است.', 'code' => 'payload_too_large'], 413);
    }
    $type = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
    if (str_contains($type, 'application/json')) {
        $raw = file_get_contents('php://input');
        if (!is_string($raw) || $raw === '') return [];
        $data = json_decode($raw, true, 8);
        return is_array($data) ? $data : [];
    }
    return $_POST;
}

/** توکن CSRF از هدر یا بدنه؛ هیچ‌گاه از کوکی خوانده نمی‌شود. */
function jhd_request_csrf(): string
{
    $header = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($header !== '') return $header;
    $payload = $_POST;
    $token = $payload[CSRF_TOKEN_NAME] ?? '';
    return is_string($token) ? $token : '';
}

/** پاسخ ۴۰۳ استاندارد برای CSRF نامعتبر. */
function jhd_require_api_csrf(): void
{
    if (!verifyCsrfToken(jhd_request_csrf())) {
        jhd_json_response(['ok' => false, 'error' => 'نشست شما منقضی شده است. صفحه را تازه کنید.', 'code' => 'invalid_csrf'], 403);
    }
}

// ─── رندر نوار تعامل و نظرات ────────────────────────────────────────────────

function jhd_comment_avatar_html(array $comment): string
{
    $avatar = trim((string)($comment['avatar'] ?? ''));
    if ($avatar !== '') {
        return '<span class="jhd-comment__avatar" aria-hidden="true"><img src="' . sanitize(imgUrl($avatar)) . '" alt="" width="34" height="34" loading="lazy" decoding="async"></span>';
    }
    return '<span class="jhd-comment__avatar" aria-hidden="true">' . sanitize((string)($comment['initial'] ?? '؟')) . '</span>';
}

function jhd_comment_body_html(string $body): string
{
    return nl2br(sanitize($body), false);
}

/** رندر یک نظر (و پاسخ‌هایش) — همان مارک‌آپ برای صفحه و پاسخ JSON. */
function jhd_comment_html(array $comment, bool $allowReplies, bool $isStaff): string
{
    $id = (int)$comment['id'];
    $classes = 'jhd-comment' . (!empty($comment['pending']) ? ' jhd-comment--pending' : '');
    $html = '<article class="' . $classes . '" data-comment-id="' . $id . '" id="comment-' . $id . '">'
        . '<div class="jhd-comment__row">'
        . jhd_comment_avatar_html($comment)
        . '<div class="jhd-comment__main">'
        . '<div class="jhd-comment__bubble">'
        . '<div class="jhd-comment__head">'
        . '<strong class="jhd-comment__name">' . sanitize((string)$comment['author']) . '</strong>'
        . '<time class="jhd-comment__time" datetime="' . sanitize((string)$comment['created_at']) . '" title="' . sanitize((string)$comment['date_label']) . '">' . sanitize((string)$comment['time_label']) . '</time>'
        . (!empty($comment['pending']) ? '<span class="jhd-comment__badge"><i class="bi bi-hourglass-split" aria-hidden="true"></i> در انتظار تأیید</span>' : '')
        . ($isStaff && !empty($comment['pending']) ? '<span class="jhd-comment__badge jhd-comment__badge--mod">فقط مدیران</span>' : '')
        . '</div>'
        . '<div class="jhd-comment__body">' . jhd_comment_body_html((string)$comment['body']) . '</div>'
        . '</div>'
        . '<div class="jhd-comment__actions">'
        . ($allowReplies ? '<button type="button" class="jhd-comment__action" data-reply-to="' . $id . '" data-reply-name="' . sanitize((string)$comment['author']) . '">پاسخ</button>' : '')
        . (!empty($comment['can_delete']) ? '<button type="button" class="jhd-comment__action jhd-comment__action--danger" data-delete-comment="' . $id . '">حذف</button>' : '')
        . '</div>'
        . '<div class="jhd-comment__replies" data-replies-for="' . $id . '">';
    foreach ((array)($comment['replies'] ?? []) as $reply) {
        $html .= jhd_comment_html($reply, false, $isStaff);
    }
    $html .= '</div></div></div></article>';
    return $html;
}

/** رندر فهرست نظرات یک صفحه. */
function jhd_comment_list_html(array $page): string
{
    $isStaff = jhd_role_is_staff(currentUserRole());
    $allowReplies = jhd_interaction_settings()['replies'];
    $html = '';
    foreach ((array)($page['items'] ?? []) as $comment) {
        $html .= jhd_comment_html($comment, $allowReplies, $isStaff);
    }
    return $html;
}

/**
 * نوار تعامل + بخش نظرات یک محتوا.
 *
 * opts:
 *   type (post|book|lesson|media) — الزامی
 *   id   — الزامی
 *   url  — نشانی اشتراک‌گذاری (پیش‌فرض: currentUrl)
 *   title — عنوان محتوا (برای aria)
 *   views — شمار بازدید اختیاری
 *   compact — فقط نوار، بدون بخش نظرات (برای کارت‌ها/فهرست‌ها)
 */
function jhd_render_interactions(array $opts): string
{
    $refType = (string)($opts['type'] ?? '');
    $refId = (int)($opts['id'] ?? 0);
    if (!jhd_interaction_type_valid($refType) || $refId < 1) return '';
    $settings = jhd_interaction_settings();
    if (!$settings['likes'] && !$settings['comments'] && !array_key_exists('views', $opts)) return '';
    if (!jhd_interactions_ready()) return '';
    $GLOBALS['JHD_NEEDS_INTERACTIONS'] = true;

    $viewer = currentUser();
    $viewerId = (int)($viewer['id'] ?? 0);
    if ($viewerId < 1) $viewer = null;

    $likeCount = $settings['likes'] ? jhd_like_count($refType, $refId) : 0;
    $liked = $viewer !== null && $settings['likes'] ? jhd_viewer_liked($refType, $refId, $viewer) : false;
    $perPage = $settings['per_page'];
    // یک کوئری صفحه، هم فهرست و هم شمار تأییدشده‌ها را می‌دهد (بدون COUNT تکراری).
    $page = $settings['comments'] ? jhd_comment_page($refType, $refId, $viewer, 1, $perPage) : ['items' => [], 'total' => 0, 'has_more' => false, 'page' => 1, 'per_page' => $perPage];
    $commentCount = (int)($page['total'] ?? 0);
    $shareUrl = (string)($opts['url'] ?? currentUrl());
    $title = (string)($opts['title'] ?? '');
    $views = (int)($opts['views'] ?? 0);

    $initialHtml = jhd_comment_list_html($page);
    $hasComments = $commentCount > 0 || $initialHtml !== '';

    $csrf = $viewer !== null ? generateCsrfToken() : '';
    // بازگشت پس از ورود: همان نشانی جاری، نسبی و بدون BASE_PATH تا در هر دو
    // حالت Query و Pretty دقیقاً همان صفحه‌ای باشد که کاربر در آن بوده است.
    $sharePath = (string)parse_url($shareUrl, PHP_URL_PATH);
    $shareQuery = (string)parse_url($shareUrl, PHP_URL_QUERY);
    $returnTo = $sharePath !== '' ? $sharePath . ($shareQuery !== '' ? '?' . $shareQuery : '') : current_path();
    $check = jhd_safe_redirect_target($returnTo, '/');
    $loginTarget = url('login', ['redirect' => $check]);
    $registerTarget = url('register', ['redirect' => $check]);
    $isStaff = $viewer !== null && jhd_role_is_staff(currentUserRole());
    $commentsOpen = $hasComments || $viewer !== null;

    $attrs = [
        'class' => 'jhd-engage' . (!empty($opts['compact']) ? ' jhd-engage--compact' : ''),
        'id' => 'jhd-engage-' . $refType . '-' . $refId,
        'data-jhd-engage' => '',
        'data-ref-type' => $refType,
        'data-ref-id' => (string)$refId,
        'data-like-url' => jhd_web_path('api/interactions/likes.php'),
        'data-comments-url' => jhd_web_path('api/interactions/comments.php'),
        'data-csrf' => $csrf,
        'data-logged-in' => $viewer !== null ? '1' : '0',
        'data-login-url' => $loginTarget,
        'data-register-url' => $registerTarget,
        'data-per-page' => (string)$perPage,
        'data-allow-replies' => $settings['replies'] ? '1' : '0',
        'data-require-approval' => $settings['require_approval'] ? '1' : '0',
        'data-comments-enabled' => $settings['comments'] ? '1' : '0',
        'data-likes-enabled' => $settings['likes'] ? '1' : '0',
        'data-share-url' => jhd_absolute_url($shareUrl),
        'data-share-title' => $title,
    ];
    $attrHtml = '';
    foreach ($attrs as $name => $value) {
        $attrHtml .= ' ' . $name . '="' . sanitize((string)$value) . '"';
    }

    $html = '<section' . $attrHtml . ' aria-label="تعامل با این محتوا">';

    // ── نوار تعامل ──
    $html .= '<div class="jhd-engage-bar">';
    if ($settings['likes']) {
        $countHtml = '<span class="jhd-reaction__count" data-like-count>' . jhd_count_label($likeCount) . '</span>';
        if ($viewer !== null) {
            $html .= '<button type="button" class="jhd-reaction jhd-reaction--like' . ($liked ? ' is-liked' : '') . '" data-like-button aria-pressed="' . ($liked ? 'true' : 'false') . '">'
                . '<span class="jhd-reaction__icon" aria-hidden="true"><i class="bi ' . ($liked ? 'bi-hand-thumbs-up-fill' : 'bi-hand-thumbs-up') . '"></i></span>'
                . '<span class="jhd-reaction__label" data-like-label>' . ($liked ? 'پسندیدید' : 'پسندیدن') . '</span>'
                . $countHtml
                . '</button>';
        } else {
            $html .= '<a class="jhd-reaction jhd-reaction--like" href="' . sanitize($registerTarget) . '" title="برای پسندیدن ثبت‌نام کنید یا وارد حساب شوید">'
                . '<span class="jhd-reaction__icon" aria-hidden="true"><i class="bi bi-hand-thumbs-up"></i></span>'
                . '<span class="jhd-reaction__label">پسندیدن</span>'
                . $countHtml
                . '</a>';
        }
    }
    if ($settings['comments']) {
        $html .= '<button type="button" class="jhd-reaction jhd-reaction--comment" data-comments-toggle aria-expanded="' . ($commentsOpen ? 'true' : 'false') . '" aria-controls="jhd-comments-' . $refType . '-' . $refId . '">'
            . '<span class="jhd-reaction__icon" aria-hidden="true"><i class="bi bi-chat-right-text"></i></span>'
            . '<span class="jhd-reaction__label">نظر</span>'
            . '<span class="jhd-reaction__count" data-comment-count>' . jhd_count_label($commentCount) . '</span>'
            . '</button>';
    }
    $html .= '<button type="button" class="jhd-reaction jhd-reaction--share" data-share-button aria-label="اشتراک‌گذاری" title="اشتراک‌گذاری یا کپی نشانی">'
        . '<span class="jhd-reaction__icon" aria-hidden="true"><i class="bi bi-share"></i></span>'
        . '<span class="jhd-reaction__label">اشتراک‌گذاری</span>'
        . '</button>';
    $html .= '</div>';
    $html .= '<p class="jhd-share-status" role="status" aria-live="polite" data-share-status hidden></p>';

    // Preserve direct Telegram/WhatsApp links without a second visible share bar.
    // If interaction is unavailable, detail pages keep their standalone fallback.
    if (function_exists('jhd_share_row')) {
        $html .= '<details class="jhd-engage-share"><summary>روش‌های دیگر اشتراک‌گذاری</summary>'
            . jhd_share_row($shareUrl, $title) . '</details>';
    }

    // ── خلاصهٔ اجتماعی ──
    $summary = [];
    if ($settings['likes']) {
        $summary[] = '<span class="jhd-engage-summary__likes" data-summary-likes' . ($likeCount > 0 ? '' : ' hidden') . '><i class="bi bi-hand-thumbs-up-fill" aria-hidden="true"></i> ' . jhd_count_label($likeCount) . ' نفر پسندیدند</span>';
    }
    if ($settings['comments']) {
        $summary[] = '<span data-summary-comments' . ($commentCount > 0 ? '' : ' hidden') . '>' . jhd_count_label($commentCount) . ' نظر</span>';
    }
    if (array_key_exists('views', $opts)) $summary[] = '<span><i class="bi bi-eye" aria-hidden="true"></i> ' . jhd_count_label($views) . ' بازدید</span>';
    $separator = '<span class="jhd-engage-summary__dot" aria-hidden="true">·</span>';
    $html .= '<div class="jhd-engage-summary" aria-live="polite" data-engage-summary>' . implode($separator, $summary) . '</div>';

    if ($settings['comments']) {
        $html .= '<div class="jhd-comments" id="jhd-comments-' . $refType . '-' . $refId . '" data-comments-panel' . ($commentsOpen ? '' : ' hidden') . '>';
        $html .= '<div class="jhd-comments__head"><h2 class="jhd-comments__title"><i class="bi bi-chat-square-text" aria-hidden="true"></i> نظرات <span class="jhd-comments__count" data-comment-count-head>' . jhd_count_label($commentCount) . '</span></h2>'
            . ($settings['require_approval'] ? '<p class="jhd-comments__note">نظرات پس از تأیید مدیر منتشر می‌شوند.</p>' : '')
            . '</div>';

        if ($viewer !== null) {
            $html .= '<form class="jhd-comment-form" data-comment-form novalidate>'
                . '<div class="jhd-comment-form__avatar" aria-hidden="true">'
                . (trim((string)($viewer['avatar'] ?? '')) !== ''
                    ? '<img src="' . sanitize(imgUrl((string)$viewer['avatar'])) . '" alt="" width="34" height="34" loading="lazy" decoding="async">'
                    : sanitize(mb_substr((string)($viewer['full_name'] ?: 'کاربر'), 0, 1, 'UTF-8')))
                . '</div>'
                . '<div class="jhd-comment-form__field">'
                . '<label class="visually-hidden" for="comment-body-' . $refType . '-' . $refId . '">متن نظر</label>'
                . '<textarea id="comment-body-' . $refType . '-' . $refId . '" name="body" rows="2" maxlength="' . JHD_COMMENT_MAX_LENGTH . '" placeholder="نظر خود را بنویسید…" data-comment-input required></textarea>'
                . '<div class="jhd-comment-form__tools">'
                . '<span class="jhd-comment-form__hint" data-comment-hint>حداکثر ' . jhd_count_label(JHD_COMMENT_MAX_LENGTH) . ' نویسه</span>'
                . '<span class="jhd-comment-reply-chip" data-reply-chip hidden>پاسخ به <strong data-reply-name></strong><button type="button" class="jhd-comment-reply-chip__x" data-cancel-reply aria-label="لغو پاسخ">×</button></span>'
                . '<button type="submit" class="btn btn-sm btn-primary jhd-comment-form__submit" data-comment-submit disabled><i class="bi bi-send" aria-hidden="true"></i> ارسال نظر</button>'
                . '</div>'
                . '</div>'
                . '<input type="hidden" name="parent_id" value="" data-comment-parent>'
                . '<div class="jhd-hp" aria-hidden="true"><label>سایت شما<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>'
                . '</form>';
        } else {
            $html .= '<div class="jhd-comment-login">'
                . '<i class="bi bi-person-circle" aria-hidden="true"></i>'
                . '<p>برای ثبت نظر، وارد حساب کاربری خود شوید.</p>'
                . '<a class="btn btn-sm btn-outline-primary" href="' . sanitize($loginTarget) . '">ورود / ثبت‌نام</a>'
                . '</div>';
        }

        $html .= '<p class="jhd-engage-status" role="status" aria-live="polite" data-engage-status></p>';

        $html .= '<div class="jhd-comment-list" data-comment-list>' . $initialHtml . '</div>';
        $html .= '<p class="jhd-comments__empty" data-comments-empty' . ($initialHtml !== '' ? ' hidden' : '') . '>هنوز نظری ثبت نشده است. اولین نفر باشید.</p>';
        $html .= '<button type="button" class="btn btn-sm btn-outline-secondary jhd-comments__more" data-load-more' . (!empty($page['has_more']) ? '' : ' hidden') . '>نمایش نظرات بیشتر</button>';
        $html .= '</div>';
    }

    $html .= '</section>';
    return $html;
}

// ─── پشتیبانی پنل مدیریت (کوئری دسته‌ای، بدون N+1) ──────────────────────────

/**
 * عنوان محتواهای متعدد با یک کوئری برای هر نوع.
 *
 * @param array<int,array{0:string,1:int}> $refs جفت‌های [type, id]
 * @return array<string,string> کلید "type:id" ⇒ عنوان
 */
function jhd_interaction_titles_batch(array $refs): array
{
    $grouped = [];
    foreach ($refs as $ref) {
        $type = (string)($ref[0] ?? '');
        $id = (int)($ref[1] ?? 0);
        if ($id < 1 || !jhd_interaction_type_valid($type)) continue;
        $grouped[$type][] = $id;
    }
    $out = [];
    $db = tryGetDB();
    if ($db === null) return $out;
    $tables = ['post' => ['posts', 'title'], 'book' => ['books', 'title'], 'lesson' => ['lessons', 'title'], 'media' => ['media_files', "COALESCE(NULLIF(title,''), file_path)"]];
    foreach ($grouped as $type => $ids) {
        $ids = array_values(array_unique($ids));
        if (!$ids) continue;
        [$table, $column] = $tables[$type];
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        try {
            $stmt = $db->prepare("SELECT id, $column AS label FROM $table WHERE id IN ($placeholders)");
            $stmt->execute($ids);
            foreach ($stmt->fetchAll() as $row) {
                $out[$type . ':' . (int)$row['id']] = (string)$row['label'];
            }
        } catch (Throwable $e) {
            error_log('Interaction title batch failed: ' . get_class($e));
        }
    }
    return $out;
}

/**
 * شمار لایک/نظر برای مجموعه‌ای از محتواها (یک کوئری GROUP BY به‌ازای هر نوع).
 *
 * @param array<int,array{0:string,1:int}> $refs
 * @return array<string,array{likes:int,comments:int}>
 */
function jhd_interaction_counts_batch(array $refs): array
{
    $grouped = [];
    foreach ($refs as $ref) {
        $type = (string)($ref[0] ?? '');
        $id = (int)($ref[1] ?? 0);
        if ($id < 1 || !jhd_interaction_type_valid($type)) continue;
        $grouped[$type][] = $id;
    }
    $out = [];
    $db = tryGetDB();
    if ($db === null) return $out;
    foreach ($grouped as $type => $ids) {
        $ids = array_values(array_unique($ids));
        if (!$ids) continue;
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        try {
            $likes = [];
            $stmt = $db->prepare("SELECT ref_id, COUNT(*) AS c FROM content_likes WHERE ref_type = ? AND ref_id IN ($placeholders) GROUP BY ref_id");
            $stmt->execute(array_merge([$type], $ids));
            foreach ($stmt->fetchAll() as $row) $likes[(int)$row['ref_id']] = (int)$row['c'];

            $comments = [];
            $stmt = $db->prepare("SELECT ref_id, COUNT(*) AS c FROM content_comments WHERE ref_type = ? AND ref_id IN ($placeholders) AND status = 'approved' GROUP BY ref_id");
            $stmt->execute(array_merge([$type], $ids));
            foreach ($stmt->fetchAll() as $row) $comments[(int)$row['ref_id']] = (int)$row['c'];

            foreach ($ids as $id) {
                $out[$type . ':' . $id] = [
                    'likes' => $likes[$id] ?? 0,
                    'comments' => $comments[$id] ?? 0,
                ];
            }
        } catch (Throwable $e) {
            error_log('Interaction count batch failed: ' . get_class($e));
        }
    }
    return $out;
}
