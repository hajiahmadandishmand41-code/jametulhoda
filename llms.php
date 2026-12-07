<?php
/** Dynamic llms.txt / llms-full.txt endpoint; see includes/llms.php. */
declare(strict_types=1);
require_once __DIR__ . '/includes/llms.php';

header('Content-Type: text/plain; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=300, s-maxage=300, stale-while-revalidate=600');

$full = (($_GET['full'] ?? '') === '1')
    || str_contains((string)($_SERVER['JHD_ROUTE_PATH'] ?? ''), 'llms-full')
    || str_contains((string)($_SERVER['REQUEST_URI'] ?? ''), 'llms-full');

try {
    $body = jhd_llms_text($full);
} catch (Throwable $e) {
    // The identity core must survive any content-query failure: serve the
    // same document without its best-effort recent-content sections.
    error_log('llms.txt generation failed, serving identity-only fallback: ' . get_class($e));
    $body = "# مدرسه علمیه جامعه‌الهدی کابل\n\n"
        . '> وب‌سایت رسمی مدرسه علمیه جامعه‌الهدی در کابل، افغانستان.' . "\n\n"
        . '- صفحه رسمی معرفی: ' . jhd_llms_abs('about') . "\n"
        . '- اخبار رسمی: ' . jhd_llms_abs('news') . "\n"
        . '- نقشه سایت: ' . jhd_llms_abs('sitemap.xml') . "\n";
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') echo $body;
