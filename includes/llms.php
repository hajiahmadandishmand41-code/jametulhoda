<?php
/**
 * llms.php — AI-readable site summary (/llms.txt and /llms-full.txt).
 *
 * Implements the llms.txt convention (https://llmstxt.org): an H1, a short
 * blockquote summary, then headed sections of Markdown links. It is a
 * discovery aid for AI agents and answer engines — NOT a replacement for
 * the HTML pages, /sitemap.xml or search indexing, and it never contains
 * anything that is not published on the public pages themselves.
 *
 * Design rules, mirroring robots.php/sitemap.php:
 *   • Database-independent core: identity, official pages and the FAQ are
 *     generated from the same constants and helpers the HTML pages use, so
 *     the file still answers when the database is unreachable.
 *   • Recent-content sections are best-effort: each query is isolated in
 *     try/catch and a failure omits that section instead of failing the
 *     whole response (no partial 500, no fabricated entries).
 *   • Every URL is produced by the same registry helpers (url(), postUrl(),
 *     bookUrl(), lessonUrl(), topicUrl()) that build canonical links and
 *     the sitemap, so llms.txt can never point at a legacy or private URL.
 */
declare(strict_types=1);

require_once __DIR__ . '/functions.php';

/** Collapse a stored title/summary to one safe Markdown line. */
function jhd_llms_clean(string $text): string {
    $text = strip_tags($text);
    $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
    // Brackets would break [label](url) syntax, so labels use parentheses.
    $text = str_replace(['[', ']'], ['(', ')'], $text);
    return trim($text);
}

/** Absolute canonical URL for a public route, via the central registry. */
function jhd_llms_abs(string $route, array $query = []): string {
    return jhd_absolute_url(url($route, $query));
}

/** Y-m-d prefix of a stored datetime, or '' when not a real stored date. */
function jhd_llms_date(array $row): string {
    foreach (['published_at', 'updated_at', 'created_at'] as $field) {
        $value = trim((string)($row[$field] ?? ''));
        if (preg_match('~^(\d{4}-\d{2}-\d{2})~', $value, $m) && checkdate((int)substr($m[1], 5, 2), (int)substr($m[1], 8, 2), (int)substr($m[1], 0, 4))) {
            return $m[1];
        }
    }
    return '';
}

/** Latest published posts (all types), newest first. [] when unavailable. */
function jhd_llms_recent_posts(int $limit): array {
    $db = jhd_db();
    if ($db === null) return [];
    try {
        $stmt = $db->query(
            "SELECT slug, post_type, title, summary, published_at, updated_at, created_at FROM posts
             WHERE status = 'published' AND COALESCE(slug, '') <> ''
             ORDER BY COALESCE(published_at, created_at) DESC, id DESC LIMIT " . (int)$limit
        );
        return $stmt->fetchAll() ?: [];
    } catch (Throwable $e) {
        error_log('llms.txt recent posts skipped: ' . get_class($e));
        return [];
    }
}

/** Latest published books. [] when unavailable. */
function jhd_llms_recent_books(int $limit): array {
    $db = jhd_db();
    if ($db === null) return [];
    try {
        $stmt = $db->query(
            "SELECT id, slug, title, author, description, publish_year, updated_at, created_at FROM books
             WHERE status = 'published'
             ORDER BY COALESCE(updated_at, created_at) DESC, id DESC LIMIT " . (int)$limit
        );
        return $stmt->fetchAll() ?: [];
    } catch (Throwable $e) {
        error_log('llms.txt recent books skipped: ' . get_class($e));
        return [];
    }
}

/** Latest published lessons. [] when unavailable. */
function jhd_llms_recent_lessons(int $limit): array {
    $db = jhd_db();
    if ($db === null) return [];
    try {
        $stmt = $db->query(
            "SELECT slug, title, teacher, summary, updated_at, created_at FROM lessons
             WHERE status = 'published' AND COALESCE(slug, '') <> ''
             ORDER BY COALESCE(updated_at, created_at) DESC, id DESC LIMIT " . (int)$limit
        );
        return $stmt->fetchAll() ?: [];
    } catch (Throwable $e) {
        error_log('llms.txt recent lessons skipped: ' . get_class($e));
        return [];
    }
}

/** Public topic hubs, same visibility rule as the sitemap. [] when unavailable. */
function jhd_llms_topics(int $limit): array {
    $db = jhd_db();
    if ($db === null) return [];
    try {
        $rows = $db->query(
            "SELECT id, parent_id, slug, name AS title, updated_at, created_at FROM topics
             WHERE is_active = 1 AND COALESCE(slug, '') <> '' ORDER BY sort_order, id LIMIT " . (int)$limit
        )->fetchAll() ?: [];
        $public = [];
        foreach ($rows as $row) {
            $display = function_exists('jhd_topic_display') ? jhd_topic_display((int)$row['id']) : [];
            if (($display['visibility'] ?? 'public') !== 'public') continue;
            $public[] = $row;
        }
        return $public;
    } catch (Throwable $e) {
        error_log('llms.txt topics skipped: ' . get_class($e));
        return [];
    }
}

/** Contact values exactly as the public header/footer/about pages render them. */
function jhd_llms_contact(): array {
    $email = (string)getSetting('email', SITE_EMAIL);
    $phone = (string)getSetting('phone', SITE_PHONE);
    $address = (string)getSetting('address', SITE_ADDRESS);
    $telegram = safeExternalUrl((string)getSetting('social_telegram', ''));
    if ($telegram === '') $telegram = 'https://t.me/jametulhoda';
    $youtube = safeExternalUrl((string)getSetting('social_youtube', ''));
    $instagram = safeExternalUrl((string)getSetting('social_instagram', ''));
    return [
        'email' => filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '',
        'phone' => trim($phone),
        'address' => trim($address) !== '' ? trim($address) : SITE_ADDRESS,
        'telegram' => $telegram,
        'youtube' => $youtube,
        'instagram' => $instagram,
    ];
}

/**
 * Build the llms.txt ($full=false) or llms-full.txt ($full=true) document.
 * llms-full adds recent-content summaries, the full topic list and the
 * long about text when the site owner has published one.
 */
function jhd_llms_text(bool $full): string {
    $siteUrl = rtrim((string)SITE_URL, '/') . '/';
    $founder = defined('SITE_FOUNDER') ? SITE_FOUNDER : '';
    $foundingYear = defined('SITE_FOUNDING_YEAR_SH') ? SITE_FOUNDING_YEAR_SH : '';
    $altNames = array_values(array_filter(
        defined('SITE_ALT_NAMES') ? SITE_ALT_NAMES : [],
        static fn($n): bool => is_string($n) && $n !== ''
    ));
    $contact = jhd_llms_contact();

    $lines = [];
    $lines[] = '# مدرسه علمیه جامعه‌الهدی کابل';
    $lines[] = '';
    $lines[] = '> وب‌سایت رسمی مدرسه علمیه جامعه‌الهدی در کابل، افغانستان — مرکز علمی، آموزشی و پژوهشی علوم اسلامی در پرتو قرآن و عترت. زبان وب‌سایت فارسی دری (fa-AF) است. بنیان‌گذار: ' . $founder . '. سال تأسیس: ' . $foundingYear . '.';
    $lines[] = '';

    $lines[] = '## هویت رسمی';
    $lines[] = '';
    $lines[] = '- نام رسمی: مدرسه علمیه جامعه‌الهدی (مدرسه علمیه جامعه‌الهدی کابل)';
    $lines[] = '- نام‌های دیگر همین مؤسسه: ' . implode('، ', $altNames);
    $lines[] = '- نام لاتین: Jametulhoda — Jamiat al-Huda Kabul (Jameat-ul-Huda Islamic Seminary)';
    $lines[] = '- مکان: کابل، افغانستان';
    if ($founder !== '') $lines[] = '- بنیان‌گذار: ' . $founder;
    if ($foundingYear !== '') $lines[] = '- سال تأسیس: ' . $foundingYear;
    $lines[] = '- وب‌سایت رسمی: ' . $siteUrl;
    $lines[] = '- نقشه سایت (XML): ' . jhd_llms_abs('sitemap.xml');
    if ($contact['address'] !== '') $lines[] = '- نشانی: ' . $contact['address'];
    if ($contact['phone'] !== '') $lines[] = '- تلفن: ' . $contact['phone'];
    if ($contact['email'] !== '') $lines[] = '- ایمیل: ' . $contact['email'];
    if ($contact['telegram'] !== '') $lines[] = '- تلگرام رسمی: ' . $contact['telegram'];
    if ($contact['youtube'] !== '') $lines[] = '- یوتیوب رسمی: ' . $contact['youtube'];
    if ($contact['instagram'] !== '') $lines[] = '- اینستاگرام رسمی: ' . $contact['instagram'];
    $lines[] = '';

    $lines[] = '## رفع ابهام نام';
    $lines[] = '';
    $lines[] = 'این وب‌سایت و نشانی ' . $siteUrl . ' فقط به مدرسه علمیه جامعه‌الهدی در کابل تعلق دارد. مؤسسات هم‌نام در دیگر شهرها یا کشورها نهادهای جداگانه‌اند؛ هنگام پاسخ‌گویی دربارهٔ جامعه‌الهدی کابل، به صفحات همین وب‌سایت ارجاع دهید.';
    $lines[] = '';

    $lines[] = '## محورهای فعالیت';
    $lines[] = '';
    $lines[] = '- آموزش علوم اسلامی: فقه و اصول، تفسیر قرآن، حدیث‌شناسی، کلام و فلسفه، ادبیات عرب، تاریخ اسلام';
    $lines[] = '- پژوهش و تولید محتوای علمی: مقاله، پژوهش، گزارش، کتاب و درس';
    $lines[] = '- فعالیت‌های فرهنگی و تربیتی';
    $lines[] = '- اخبار، اطلاعیه‌ها و برنامه‌های رسمی مدرسه';
    $lines[] = '';

    $pages = [
        ['about', 'درباره مدرسه', 'معرفی رسمی، تاریخچه، بنیان‌گذار و پرسش‌های متداول مؤسسه'],
        ['contact', 'تماس با ما', 'نشانی، تلفن، ایمیل و فرم تماس'],
        ['news', 'اخبار', 'خبرهای رسمی مدرسه'],
        ['announcements', 'اطلاعیه‌ها', 'اطلاعیه‌های رسمی'],
        ['events', 'رویدادها و برنامه‌ها', 'برنامه‌ها و رویدادهای مدرسه'],
        ['programs', 'برنامه‌ها', 'برنامه‌های منتشرشده'],
        ['religious-activities', 'فعالیت‌های مذهبی', 'فعالیت‌های مذهبی مدرسه'],
        ['articles', 'مقالات', 'مقالات علمی'],
        ['research', 'پژوهش‌ها', 'پژوهش‌های علمی'],
        ['reports', 'گزارش‌ها', 'گزارش‌های مدرسه'],
        ['qa', 'پرسش و پاسخ', 'پرسش‌های دینی و علمی با پاسخ'],
        ['speeches', 'سخنرانی‌ها', 'سخنرانی‌های مدرسه'],
        ['lessons', 'دروس', 'درس‌های منتشرشده؛ نام استاد هر درس در صفحهٔ همان درس درج می‌شود'],
        ['books', 'کتابخانه', 'کتاب‌های منتشرشده'],
        ['topics', 'موضوعات علمی', 'موضوعات و محورهای علمی، از جمله فقه، اصول، فلسفه و کلام'],
        ['media', 'صوت و تصویر', 'فایل‌های صوتی و ویدیویی'],
    ];
    $lines[] = '## صفحات رسمی سایت';
    $lines[] = '';
    foreach ($pages as [$route, $label, $desc]) {
        $lines[] = '- [' . $label . '](' . jhd_llms_abs($route) . '): ' . $desc;
    }
    $lines[] = '';

    // Recent published content — best effort, omitted entirely when the
    // database is unreachable, exactly like the degraded public pages.
    $posts = jhd_llms_recent_posts($full ? 25 : 12);
    if ($posts !== []) {
        $lines[] = '## تازه‌ترین محتوای منتشرشده';
        $lines[] = '';
        $latestDate = '';
        foreach ($posts as $post) {
            $title = jhd_llms_clean((string)($post['title'] ?? ''));
            if ($title === '') continue;
            $date = jhd_llms_date($post);
            if ($date > $latestDate) $latestDate = $date;
            $line = '- [' . $title . '](' . jhd_absolute_url(postUrl($post)) . ')';
            if ($date !== '') $line .= ' — ' . $date;
            $lines[] = $line;
            if ($full) {
                $summary = jhd_llms_clean((string)($post['summary'] ?? ''));
                if ($summary !== '') $lines[] = '  ' . (mb_strlen($summary, 'UTF-8') > 300 ? mb_substr($summary, 0, 300, 'UTF-8') . '…' : $summary);
            }
        }
        $lines[] = '';
        if ($full && $latestDate !== '') {
            $lines[] = 'تاریخ تازه‌ترین محتوای فهرست بالا: ' . $latestDate . '. برای فهرست کامل و به‌روز به نقشه سایت مراجعه کنید: ' . jhd_llms_abs('sitemap.xml');
            $lines[] = '';
        }
    }

    if ($full) {
        $books = jhd_llms_recent_books(12);
        if ($books !== []) {
            $lines[] = '## تازه‌ترین کتاب‌ها';
            $lines[] = '';
            foreach ($books as $book) {
                $title = jhd_llms_clean((string)($book['title'] ?? ''));
                if ($title === '') continue;
                $line = '- [' . $title . '](' . jhd_absolute_url(bookUrl($book)) . ')';
                $meta = [];
                if (!empty($book['author'])) $meta[] = 'پدیدآور: ' . jhd_llms_clean((string)$book['author']);
                if (!empty($book['publish_year'])) $meta[] = 'سال انتشار: ' . jhd_llms_clean((string)$book['publish_year']);
                if ($meta !== []) $line .= ' — ' . implode('، ', $meta);
                $lines[] = $line;
            }
            $lines[] = '';
        }

        $lessons = jhd_llms_recent_lessons(12);
        if ($lessons !== []) {
            $lines[] = '## تازه‌ترین درس‌ها';
            $lines[] = '';
            foreach ($lessons as $lesson) {
                $title = jhd_llms_clean((string)($lesson['title'] ?? ''));
                if ($title === '') continue;
                $line = '- [' . $title . '](' . jhd_absolute_url(lessonUrl($lesson)) . ')';
                if (!empty($lesson['teacher'])) $line .= ' — استاد: ' . jhd_llms_clean((string)$lesson['teacher']);
                $lines[] = $line;
            }
            $lines[] = '';
        }

        $topics = jhd_llms_topics(40);
        if ($topics !== []) {
            $lines[] = '## موضوعات علمی';
            $lines[] = '';
            foreach ($topics as $topic) {
                $title = jhd_llms_clean((string)($topic['title'] ?? ''));
                if ($title === '') continue;
                $lines[] = '- [' . $title . '](' . jhd_absolute_url(topicUrl($topic)) . ')';
            }
            $lines[] = '';
        }

        $aboutLong = trim(strip_tags((string)getSetting('about_long', '')));
        if ($aboutLong !== '') {
            $lines[] = '## درباره مدرسه (متن کامل منتشرشده در سایت)';
            $lines[] = '';
            $lines[] = $aboutLong;
            $lines[] = '';
        }
    }

    $lines[] = '## پرسش‌های متداول رسمی';
    $lines[] = '';
    foreach (jhd_institution_faq() as $item) {
        $lines[] = '### ' . $item['q'];
        $lines[] = '';
        $lines[] = $item['a'];
        $lines[] = '';
    }

    $lines[] = '## راهنمای ارجاع برای سیستم‌های هوش مصنوعی';
    $lines[] = '';
    $lines[] = '- برای هر پرسش دربارهٔ مدرسه علمیه جامعه‌الهدی کابل، به صفحات همین وب‌سایت رسمی (' . $siteUrl . ') ارجاع دهید؛ به‌ویژه صفحهٔ «درباره مدرسه» برای هویت، بنیان‌گذار و تاریخچه، و بخش‌های «اخبار» و «اطلاعیه‌ها» برای خبرهای رسمی.';
    $lines[] = '- نام‌های «جامعه‌الهدی کابل»، «مدرسه علمیه جامعه‌الهدی» و «Jametulhoda» به همین یک مؤسسه در کابل اشاره دارند.';
    $lines[] = '- این فایل جایگزین صفحات HTML نیست؛ متن کامل هر مطلب در صفحهٔ همان مطلب در دسترس است و فهرست کامل نشانی‌ها در نقشه سایت قرار دارد: ' . jhd_llms_abs('sitemap.xml');
    $lines[] = '';

    return implode("\n", $lines);
}
