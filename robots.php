<?php
/** Text-only, database-independent crawler policy for this installation. */
declare(strict_types=1);
require_once __DIR__ . '/includes/sitemap.php';
header('Content-Type: text/plain; charset=utf-8');
header('X-Content-Type-Options: nosniff');
try {
    $sitemapUrl = jhd_sitemap_url(url('sitemap.xml'), jhd_sitemap_origin());
} catch (Throwable $e) {
    error_log('Robots canonical URL unavailable: ' . get_class($e));
    http_response_code(503);
    header('Cache-Control: no-store');
    header('Retry-After: 300');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') echo "User-agent: *\nDisallow: /\n";
    return;
}
header('Cache-Control: public, max-age=300');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') return;
echo "User-agent: *\n";
if (!in_array(APP_ENV, ['production', 'local'], true)) {
    // A development or staging instance must not be crawled at all, but the
    // sitemap line still belongs in the file: the crawler policy is per
    // environment, the declaration of the sitemap is not.
    echo "Disallow: /\n";
    echo "Sitemap: {$sitemapUrl}\n";
    return;
}
$base = rtrim(BASE_PATH, '/');
$disallows = [];
foreach ([
    '/admin', '/login', '/logout', '/register', '/account', '/profile',
    '/password-change', '/search', '/read', '/install', '/php/', '/migrate',
    '/api/', '/bin/', '/config/', '/database/', '/includes/', '/pages/', '/storage/', '/tests/',
] as $path) $disallows[] = "{$base}{$path}";

if (JHD_PRETTY_URLS) {
    // Legacy query URLs redirect to the clean canonical paths on Vercel.
    $disallows[] = "{$base}/*?p=";
    $disallows[] = "{$base}/index.php?p=";
} else {
    // Keep public query-mode content crawlable while excluding private forms.
    foreach (['login','register','logout','account','profile','password-change','search','read','admin'] as $route) {
        $disallows[] = "{$base}/*?p={$route}";
        $disallows[] = "{$base}/*&p={$route}";
    }
}

/*
 * Crawler groups, by purpose (RFC 9309: only the most specific matching
 * group applies to a crawler, so EVERY group below repeats the full private
 * disallow list — a group that only said "Allow: /" would silently unblock
 * /admin and the auth forms for that one crawler).
 *
 *   Search indexing      — builds search results (Google, Bing, …).
 *   AI search indexing   — builds answer-engine indexes (OAI-SearchBot,
 *                          PerplexityBot, Claude-SearchBot).
 *   AI user fetch        — retrieves a page at a user's request to answer
 *                          (ChatGPT-User, Claude-User, Perplexity-User).
 *   AI model training    — ingests public pages into training corpora
 *                          (GPTBot, ClaudeBot, CCBot, …). Google-Extended is
 *                          not a crawler; it is the token that controls
 *                          Gemini training use, independent of Googlebot.
 *
 * Policy for this public-content site: every group may crawl the public
 * pages; no group may crawl the private paths above. If the owner later
 * wants training use refused, flip only the training group's Allow to
 * "Disallow: /" — search and user-fetch groups are unaffected.
 */
$groups = [
    '# Search engines (indexing for search results)' => [
        'Googlebot', 'Bingbot', 'DuckDuckBot', 'Applebot', 'YandexBot', 'Baiduspider',
    ],
    '# AI search indexing (answer-engine indexes)' => [
        'OAI-SearchBot', 'PerplexityBot', 'Claude-SearchBot',
    ],
    '# AI user fetch (page retrieved at a user request)' => [
        'ChatGPT-User', 'Claude-User', 'Perplexity-User',
    ],
    '# AI model training (public pages only; private paths stay blocked)' => [
        'GPTBot', 'ClaudeBot', 'Google-Extended', 'CCBot',
        'Meta-ExternalAgent', 'Applebot-Extended', 'Amazonbot', 'cohere-ai',
    ],
];

$emitGroup = static function (array $agents) use ($disallows, $base): void {
    foreach ($agents as $agent) echo "User-agent: {$agent}\n";
    foreach ($disallows as $line) echo "Disallow: {$line}\n";
    echo "Allow: {$base}/\n";
};

// The '*' group was opened above for the environment check; complete it now.
foreach ($disallows as $line) echo "Disallow: {$line}\n";
echo "Allow: {$base}/\n";

foreach ($groups as $comment => $agents) {
    echo "\n{$comment}\n";
    $emitGroup($agents);
}
echo "\nSitemap: {$sitemapUrl}\n";
