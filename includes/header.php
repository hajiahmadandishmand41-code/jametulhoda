<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/member-auth.php';
require_once __DIR__ . '/interactions.php';
require_once __DIR__ . '/notifications.php';

/**
 * HTML cache policy.
 *
 * Browsers still never reuse a page blindly (`max-age=0`): a redeploy or an
 * edit must reach the visitor on the next navigation. What changes here is the
 * *shared* cache. An anonymous GET of a public page is identical for every
 * visitor, so the Vercel edge may hold it for a short window and answer repeat
 * traffic without invoking PHP or PostgreSQL at all — this is what turns the
 * measured `x-vercel-cache: MISS` on every single homepage hit into a HIT.
 *
 * Nothing personalised is ever shared: the shared-cache policy is only applied
 * to a request that carried no cookie at all, started no session and emitted no
 * Set-Cookie. Anything else keeps `no-cache`. Admin pages set their own
 * `no-store` and are not touched here.
 *
 * The decision is taken at the END of the request, because a controller may
 * still start a session while rendering (a CSRF-protected form, a flash
 * message). Only a response that is still carrying exactly this default
 * `no-cache` is ever upgraded, so a page that deliberately set `no-store`
 * (the whole admin panel) keeps its own policy untouched.
 */
header('Cache-Control: no-cache');
// View-counted detail pages must reach PHP on every navigation; do not cache
// their HTML at Vercel's shared edge, or repeat views never execute PHP.
if (!empty($GLOBALS['JHD_DISABLE_PUBLIC_CACHE'])) {
    header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
    header('Vercel-CDN-Cache-Control: no-store');
    header('CDN-Cache-Control: no-store');
}
if (!function_exists('jhd_register_public_cache_policy')) {
    function jhd_register_public_cache_policy(): void {
        static $registered = false;
        if ($registered) return;
        $registered = true;
        $seconds = (int)env_value('JHD_PUBLIC_CACHE_SECONDS', '60');
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($seconds <= 0 || !in_array($method, ['GET', 'HEAD'], true)) return;
        register_shutdown_function(static function () use ($seconds): void {
            if (headers_sent()) return;
            if (http_response_code() !== 200) return;
            // A session was materialised, or a cookie is being issued/was sent:
            // the response is visitor-specific and must not enter a shared cache.
            if (session_status() === PHP_SESSION_ACTIVE) return;
            // The pseudonymous visitor ID is used only by the tracking POST;
            // it never changes public HTML and must not disable shared page caching.
            $cacheRelevantCookies = $_COOKIE;
            unset($cacheRelevantCookies['jhd_vid']);
            if (!empty($cacheRelevantCookies)) return;
            $current = '';
            foreach (headers_list() as $line) {
                if (stripos($line, 'Set-Cookie:') === 0) return;
                if (stripos($line, 'Cache-Control:') === 0) $current = trim(substr($line, 14));
            }
            if (strtolower($current) !== 'no-cache') return; // controller set its own policy
            /**
             * Browsers must always revalidate (a signed-in visitor must never
             * reuse the anonymous shell from their own cache).
             *
             * The shared cache is driven by `Vercel-CDN-Cache-Control`, which
             * Vercel consumes and does not forward to the browser.
             *
             * Measured reason for not using `Vary: Cookie` here: Vercel's CDN
             * refuses to cache any response whose Vary names Cookie — six
             * sequential GETs of "/" returned `x-vercel-cache: MISS` every
             * time with Vary set. This response is only produced for a request
             * that carried no cookie at all and started no session, so there
             * is nothing visitor-specific in it to leak.
             */
            header('Cache-Control: public, max-age=0, must-revalidate');
            header(sprintf(
                'Vercel-CDN-Cache-Control: public, s-maxage=%d, stale-while-revalidate=%d',
                $seconds,
                max($seconds * 10, 600)
            ));
            header(sprintf(
                'CDN-Cache-Control: public, s-maxage=%d, stale-while-revalidate=%d',
                $seconds,
                max($seconds * 10, 600)
            ));
        });
    }
}
jhd_register_public_cache_policy();

// The homepage is intentionally DB-optional before installation. Controllers
// other than index.php keep the normal authenticated/database behavior.
// Every controller (not just the homepage) shares one readiness check.
$jhdPublicDbReady = array_key_exists('JHD_PUBLIC_DB_READY', $GLOBALS)
    ? (bool)$GLOBALS['JHD_PUBLIC_DB_READY']
    : jhd_db_ready();
$GLOBALS['JHD_PUBLIC_DB_READY'] = $jhdPublicDbReady;
$jhdDbNotice = $jhdPublicDbReady ? '' : jhd_db_notice();

if ($jhdPublicDbReady) {
    startPublicSession();
    $isAdminLoggedIn = isLoggedIn();
    $isMemberLoggedIn = isMemberLoggedIn();
    $memberUnreadNotifications = 0;
    if ($isMemberLoggedIn && !$isAdminLoggedIn) {
        try { $memberUnreadNotifications = jhd_notification_unread_count(getDB(), (int)currentUser()['id']); }
        catch (Throwable) { $memberUnreadNotifications = 0; } // Older schemas remain usable until migration.
    }
} else {
    $isAdminLoggedIn = false;
    $isMemberLoggedIn = false;
    $memberUnreadNotifications = 0;
}

/*
 * Public branding is fixed in code, on every public page, in both the
 * database-ready and the degraded path.
 *
 * The stored `site_name` setting used to win here. Its value is a *variant* of
 * the brand, so the same request rendered one name in the <title>, another in
 * og:site_name and a third in the Organization JSON-LD — exactly the mixed
 * identity that keeps a brand from consolidating. The brand is now a single
 * constant, the same way the public logo is.
 *
 * (Previously the `$siteLogo` assignment below was swallowed by a literal `\n`
 * inside a `//` comment, so on a database-ready page the variable was never
 * defined and the header rendered no logo at all. Both branches now set it.)
 */
$siteName   = SITE_NAME;
$siteSlogan = SITE_SLOGAN;
$siteLogo   = SITE_LOGO_PATH;

$currentPath = current_path();
$isLoggedIn = $isAdminLoggedIn; // backward compatible for existing templates


/*
 * Title.
 *
 * The brand is the site's identity, so it is the suffix of every page title
 * and the leading token of the homepage title. A page may set
 * `$metaTitleOverride` when it needs the full string (the homepage, where the
 * brand must come first rather than last).
 */
if (!empty($metaTitleOverride)) {
    $metaTitle = $metaTitleOverride;
} elseif (!empty($pageTitle)) {
    $metaTitle = $pageTitle . ' | ' . $siteName;
} else {
    $metaTitle = $siteName . ' | ' . $siteSlogan;
}
$metaDesc = trim((string)($pageDesc ?? '')) !== '' ? trim((string)$pageDesc) : $siteSlogan;
if (mb_strlen($metaDesc, 'UTF-8') > 160) {
    $metaDesc = mb_substr($metaDesc, 0, 157, 'UTF-8') . '...';
}

// Canonical URL — always the single public URL for the page, never a physical
// file (pages/topic.php, router.php, index.php internals). Detail pages set
// $canonicalOverride to a registry-generated URL; listings derive it from the
// resolved route. In Query mode the canonical is the ?p=… form; in Pretty mode
// the /path form — exactly one version, matching what url() generates.
$responseIs404 = http_response_code() === 404;
$canonical = '';
if (SITE_URL && !$responseIs404) {
    if (!empty($canonicalOverride)) {
        $canonical = jhd_absolute_url($canonicalOverride);
    } else {
        $routeName = isset($_SERVER['JHD_ROUTE_NAME']) ? (string)$_SERVER['JHD_ROUTE_NAME'] : '';
        if (JHD_PRETTY_URLS) {
            $routePath = $_SERVER['JHD_ROUTE_PATH'] ?? current_path();
            $canonical = jhd_absolute_url(ltrim(substr($routePath, strlen(BASE_PATH)), '/'));

            // Real pagination pages have their own crawlable canonical URL.
            // Filter/search parameters are noindex and intentionally do not
            // receive a separate pagination canonical signal.
            $requestKeys = array_keys($_GET);
            $pageOnly = isset($_GET['page'])
                && count(array_diff($requestKeys, ['page'])) === 0
                && ctype_digit((string)$_GET['page']);
            $pageNumber = $pageOnly ? (int)$_GET['page'] : 1;
            if ($pageOnly && $pageNumber > 1 && $pageNumber <= 1000000) {
                $canonical .= '?page=' . $pageNumber;
            }
        } else {
            $canonical = jhd_absolute_url(jhd_query_canonical($routeName));
        }
    }
}
// Search, filter and 404 URLs stay out of the index while remaining crawlable.
$authRoutes = ['login', 'register', 'logout', 'account', 'profile', 'password-change', 'notifications'];
$routeNameForRobots = isset($_SERVER['JHD_ROUTE_NAME']) ? (string)$_SERVER['JHD_ROUTE_NAME'] : (string)($_GET['p'] ?? '');
$authNoindex = in_array(preg_replace('~^admin/~', '', $routeNameForRobots), $authRoutes, true)
    || preg_match('~^/(?:admin/)?(login|register|logout|account|profile|password-change)(?:[/.]|$)~', $currentPath);

// Authentication forms contain per-session CSRF tokens and error messages.
// They must never be cached by a browser or a shared/Vercel cache.
if ($authNoindex) header('Cache-Control: private, no-store');

// The page parameter alone is intentionally not a noindex signal: real
// pagination pages can be indexed when they contain content. Search/filter
// parameters are noindex.
$seoFilterParams = ['q', 'search', 'topic', 'type', 'section', 'sort', 'cat', 'year', 'author'];
$hasSeoFilter = false;
foreach ($seoFilterParams as $filterKey) {
    if (array_key_exists($filterKey, $_GET) && is_scalar($_GET[$filterKey]) && trim((string)$_GET[$filterKey]) !== '') {
        $hasSeoFilter = true;
        break;
    }
}
$noindexSeo = !empty($noindexSeo)
    || $responseIs404
    || $authNoindex
    || $routeNameForRobots === 'search'
    || $currentPath === '/search'
    || $hasSeoFilter;
$ogType = isset($post) || isset($book) || isset($lesson) ? 'article' : 'website';

// Helper for active navigation link
$isActiveNav = function (string $route) use ($currentPath): bool {
    if ($route === '/') return $currentPath === '/' || $currentPath === '';
    return str_starts_with($currentPath, '/' . trim($route, '/'));
};

/*
 * هر سه ناوبری (نوار دسکتاپ، کشوی موبایل، ستون پیوندهای فوتر) از یک registry
 * می‌آیند: jhd_nav_sections(). گروه «بیشتر» هم‌زمان با یک هاب روشن نمی‌شود،
 * چون مسیرهای `/topic/…` (مفرد) در جدول بالا با `…/topics` جور نمی‌شوند و
 * صفحهٔ موضوع بی‌نشانک می‌ماند.
 */
$navSections = jhd_nav_sections();
$navMoreActive = false;
foreach ($navSections['more'] as $navSection) {
    $navRoute = (string)($navSection['route'] ?? '');
    if ($navRoute !== '' && $isActiveNav($navRoute)) { $navMoreActive = true; break; }
}
unset($navRoute);
?>
<!doctype html>
<html lang="fa-AF" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="theme-color" content="#104b37">
<meta name="plyr-sprite" content="<?= asset('vendor/plyr.svg') ?>">
<?php
/**
 * CSRF meta tag.
 *
 * It is emitted only when a session already exists. Measured reason: no script
 * in this project reads `meta[name=csrf-token]` (grep over assets/js, admin,
 * includes, pages finds zero consumers), yet generateCsrfToken() force-starts
 * a database-backed session. That single tag was opening a SECOND PostgreSQL
 * connection, running two CREATE TABLE IF NOT EXISTS statements and taking a
 * `SELECT … FOR UPDATE` row lock on every anonymous page view.
 *
 * Forms keep using csrfField(), which still creates the session on demand, so
 * CSRF protection is unchanged.
 */
if ($jhdPublicDbReady && session_status() === PHP_SESSION_ACTIVE): ?><meta name="csrf-token" content="<?= sanitize(generateCsrfToken()) ?>"><?php endif; ?>
<title><?= sanitize($metaTitle) ?></title>
<meta name="description" content="<?= sanitize($metaDesc) ?>">
<?php if ($noindexSeo): ?><meta name="robots" content="noindex,follow,max-image-preview:large,max-snippet:-1,max-video-preview:-1"><?php else: ?><meta name="robots" content="index,follow,max-image-preview:large,max-snippet:-1,max-video-preview:-1"><?php endif; ?>
<?php if ($canonical): ?>
<link rel="canonical" href="<?= sanitize($canonical) ?>">
<meta property="og:url" content="<?= sanitize($canonical) ?>">
<?php if (!$noindexSeo): ?>
<?php /*
 * Self-referencing hreflang: this site publishes exactly one language
 * version (fa-AF, Dari Persian), so the canonical URL is its own alternate.
 * No other hreflang is declared — there is no second version to point at,
 * and inventing one would be a false signal.
 */ ?>
<link rel="alternate" hreflang="fa-AF" href="<?= sanitize($canonical) ?>">
<link rel="alternate" hreflang="x-default" href="<?= sanitize($canonical) ?>">
<?php endif; ?>
<?php endif; ?>
<link rel="alternate" type="text/plain; charset=utf-8" title="<?= sanitize($siteName) ?> — خلاصهٔ رسمی برای ایجنت‌های هوش مصنوعی (llms.txt)" href="<?= sanitize(canonicalUrl('llms.txt')) ?>">
<meta property="og:locale" content="fa_AF">
<meta property="og:type" content="<?= $ogType ?>">
<meta property="og:title" content="<?= sanitize($metaTitle) ?>">
<meta property="og:description" content="<?= sanitize($metaDesc) ?>">
<meta property="og:site_name" content="<?= sanitize($siteName) ?>">
<?php if (!empty($post['published_at'])): ?><meta property="article:published_time" content="<?= sanitize((string)$post['published_at']) ?>"><?php endif; ?>
<?php if (!empty($post['updated_at'])): ?><meta property="article:modified_time" content="<?= sanitize((string)$post['updated_at']) ?>"><?php endif; ?>
<?php if (!empty($post['author_name'])): ?><meta property="article:author" content="<?= sanitize((string)$post['author_name']) ?>"><?php endif; ?>
<?php if (!empty($post['cat_name'])): ?><meta property="article:section" content="<?= sanitize((string)$post['cat_name']) ?>"><?php endif; ?>
<?php
/*
 * Social preview image.
 *
 * Listing/static pages can use the real school logo. Content detail pages must
 * never advertise the logo as their own featured image when no real content
 * image exists; the Article JSON-LD follows the same rule.
 */
$isContentDetail = !empty($post) || !empty($book) || !empty($lesson);
$ogImg = !empty($ogImage) && is_string($ogImage) ? trim($ogImage) : '';
if ($ogImg === '' && !$isContentDetail) {
    $ogImg = canonicalUrl(SITE_LOGO_PATH);
}
$ogImgAlt = !empty($ogImageAlt) && is_string($ogImageAlt) ? $ogImageAlt : $siteName;
$ogImgType = $ogImg !== '' ? imageMimeFromUrl($ogImg) : '';
?>
<?php if ($ogImg !== ''): ?>
<meta property="og:image" content="<?= sanitize($ogImg) ?>">
<meta property="og:image:secure_url" content="<?= sanitize($ogImg) ?>">
<meta property="og:image:type" content="<?= sanitize($ogImgType) ?>">
<meta property="og:image:alt" content="<?= sanitize($ogImgAlt) ?>">
<?php if ($ogImg === canonicalUrl(SITE_LOGO_PATH)): ?>
<meta property="og:image:width" content="<?= (int)SITE_LOGO_WIDTH ?>">
<meta property="og:image:height" content="<?= (int)SITE_LOGO_HEIGHT ?>">
<?php endif; ?>
<?php endif; ?>
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="<?= sanitize($metaTitle) ?>">
<meta name="twitter:description" content="<?= sanitize($metaDesc) ?>">
<?php if ($ogImg !== ''): ?>
<meta name="twitter:image" content="<?= sanitize($ogImg) ?>">
<meta name="twitter:image:alt" content="<?= sanitize($ogImgAlt) ?>">
<?php endif; ?>
<?php if (SITE_URL): ?>
<?php
/*
 * Site identity graph.
 *
 * Organization + WebSite are emitted on every indexable page with stable @ids.
 * Publishing one identical entity everywhere (instead of re-describing it per
 * page) is what lets a crawler attribute every page of this site to a single
 * organisation with one name, one URL and one logo.
 */
$jsonLdFlags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
if (!$noindexSeo) {
    echo '<script type="application/ld+json">' . json_encode(organizationJsonLd(), $jsonLdFlags) . '</script>';
    echo '<script type="application/ld+json">' . json_encode(websiteJsonLd(), $jsonLdFlags) . '</script>';
}
?>
<?php endif; ?>
<?php if (!empty($breadcrumbsJsonLd)): ?><script type="application/ld+json"><?= $breadcrumbsJsonLd ?></script><?php endif; ?>
<?php if (!empty($articleJsonLd)): ?><script type="application/ld+json"><?= $articleJsonLd ?></script><?php endif; ?>
<?php if (!empty($qaJsonLd)): ?><script type="application/ld+json"><?= $qaJsonLd ?></script><?php endif; ?>
<?php if (!empty($bookJsonLd)): ?><script type="application/ld+json"><?= $bookJsonLd ?></script><?php endif; ?>
<?php if (!empty($lessonJsonLd)): ?><script type="application/ld+json"><?= $lessonJsonLd ?></script><?php endif; ?>
<?php if (!empty($mediaJsonLd)): ?><script type="application/ld+json"><?= $mediaJsonLd ?></script><?php endif; ?>
<?php
/*
 * Favicon / icon set.
 *
 * Three separate assets cover the three roles Google and browsers actually
 * use:
 *
 *   1. /favicon.ico                    → the legacy, universal fallback.
 *                                        Served by router.php as image/x-icon
 *                                        (ICO container with 16, 32, 48 px).
 *   2. favicon-48.png                  → the smallest PNG size Google's
 *                                        favicon pipeline accepts (>= 48 px).
 *                                        Explicitly typed and sized so the
 *                                        parser never has to guess.
 *   3. favicon-192.png                 → Android / PWA / Apple touch icon.
 *                                        Large enough that downscaling by the
 *                                        device yields a crisp result.
 *
 * The school's branding photo (logo.png, 702×723) is used only as og:image
 * and the social preview. It is NOT square, so it cannot be a favicon —
 * Google's favicon parser requires a square image and falls back to a
 * generic globe icon when it receives a rectangular one.
 */
?>
<link rel="icon" href="<?= sanitize(canonicalUrl('favicon.ico')) ?>" type="image/x-icon">
<link rel="icon" href="<?= sanitize(canonicalUrl('assets/img/favicon-48.png')) ?>" type="image/png" sizes="48x48">
<link rel="icon" href="<?= sanitize(canonicalUrl('assets/img/favicon-192.png')) ?>" type="image/png" sizes="192x192">
<link rel="apple-touch-icon" href="<?= sanitize(canonicalUrl('assets/img/favicon-192.png')) ?>" type="image/png" sizes="192x192">
<link rel="shortcut icon" href="<?= sanitize(canonicalUrl('favicon.ico')) ?>" type="image/x-icon">
<link rel="manifest" href="<?= sanitize(jhd_web_path('site.webmanifest')) ?>">
<script src="<?= asset('js/theme.js') ?>"></script>
<link rel="preload" href="<?= asset('fonts/Vazirmatn-Regular.woff2') ?>" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="<?= asset('vendor/bootstrap.rtl.min.css') ?>">
<link rel="stylesheet" href="<?= asset('vendor/icons/bootstrap-icons.min.css') ?>">
<link rel="stylesheet" href="<?= asset('vendor/plyr.css') ?>">
<link rel="stylesheet" href="<?= asset('css/design-system.css') ?>">
<link rel="stylesheet" href="<?= asset('css/modern-theme.css') ?>">
<?php if (!empty($GLOBALS['JHD_NEEDS_MAHDI_BANNER'])): ?>
<link rel="stylesheet" href="<?= asset('css/mahdi-banner.css') ?>">
<?php endif; ?>
<script src="<?= asset('js/interface.js') ?>" defer></script>
<script src="<?= asset('js/reading-progress.js') ?>" defer></script>
<script src="<?= asset('js/visitor-tracking.js') ?>" data-jhd-visitor-tracking data-endpoint="<?= sanitize(url('api/visitor/ping')) ?>" defer></script>
</head>
<body class="jhd-public-site<?= !empty($authNoindex) ? ' jhd-login-site' : '' ?>">
<a class="skip-link" href="#main-content">رفتن به محتوای اصلی</a>

<!-- نوار بسمله: امضای بصری یک پایگاه دینی (بسیار باریک) -->
<div class="bismillah-bar" aria-hidden="true">بِسْمِ اللَّهِ الرَّحْمَٰنِ الرَّحِيمِ</div>

<!-- Header اصلی: برند + جستجو + حساب + پوسته، در یک ردیف فشرده -->
<header class="jhd-header" role="banner">
    <div class="container jhd-header-row">
        <a class="jhd-brand" href="<?= url() ?>" aria-label="<?= sanitize($siteName) ?>، صفحه اصلی">
            <?php if ($siteLogo): ?><img src="<?= imgUrl($siteLogo) ?>" width="40" height="41" alt="نشان <?= sanitize($siteName) ?>"><?php endif; ?>
            <span>
                <strong><?= sanitize($siteName) ?></strong>
                <small>پایگاه رسمی علمی، آموزشی و پژوهشی</small>
            </span>
        </a>

        <form class="jhd-search d-none d-lg-flex" action="<?= formUrl('search') ?>" method="get" role="search">
            <?= formRouteFields('search') ?>
            <label class="visually-hidden" for="header-search">جستجو در مقالات، اخبار، کتاب‌ها و دروس</label>
            <input id="header-search" name="q" type="search" placeholder="جستجو در اخبار، مقالات، کتاب‌ها، دروس..." maxlength="200" value="<?= sanitize($_GET['q'] ?? '') ?>">
            <button type="submit" aria-label="جستجو"><i class="bi bi-search"></i></button>
        </form>

        <div class="jhd-header-actions">
            <a class="jhd-icon-btn d-lg-none" href="<?= url('search') ?>" aria-label="جستجو"><i class="bi bi-search"></i></a>
            <button class="jhd-icon-btn" data-theme-toggle aria-label="تغییر پوسته روشن و تیره" aria-pressed="false"><i class="bi bi-moon"></i></button>

            <?php if (!$isAdminLoggedIn): ?>
            <div class="jhd-account-cluster d-none d-md-flex">
            <?php if ($isMemberLoggedIn): ?>
            <a class="btn btn-sm btn-outline-primary d-inline-flex align-items-center gap-1" href="<?= accountUrl() ?>">
                <i class="bi bi-person-circle"></i><span>حساب من</span>
            </a>
            <a class="btn btn-sm btn-outline-primary d-inline-flex align-items-center gap-1" href="<?= sanitize(url('notifications')) ?>">
                <i class="bi bi-bell"></i><span>اعلان‌ها</span><?php if ($memberUnreadNotifications > 0): ?><span class="badge bg-danger"><?= number_format($memberUnreadNotifications) ?></span><?php endif; ?>
            </a>
            <?php else: ?>
            <a class="btn btn-sm btn-primary d-inline-flex align-items-center gap-1" href="<?= loginUrl() ?>">
                <i class="bi bi-box-arrow-in-left"></i><span>ورود</span>
            </a>
            <a class="btn btn-sm btn-outline-primary d-inline-flex align-items-center gap-1" href="<?= registerUrl() ?>">
                <span>ثبت‌نام</span>
            </a>
            <?php endif; ?>
            </div>
            <?php if ($isMemberLoggedIn): ?>
            <a class="jhd-icon-btn d-md-none position-relative" href="<?= sanitize(url('notifications')) ?>" aria-label="اعلان‌ها">
                <i class="bi bi-bell"></i><?php if ($memberUnreadNotifications > 0): ?><span class="badge bg-danger position-absolute top-0 start-0"><?= number_format($memberUnreadNotifications) ?></span><?php endif; ?>
            </a>
            <?php endif; ?>
            <a class="jhd-icon-btn d-md-none" href="<?= $isMemberLoggedIn ? accountUrl() : loginUrl() ?>" aria-label="حساب کاربری"><i class="bi bi-person-circle"></i></a>
            <?php endif; ?>

        </div>
        <button type="button" id="menuToggle" class="jhd-icon-btn d-lg-none" aria-label="باز کردن منو" aria-expanded="false" aria-controls="siteDrawer"><i class="bi bi-list" aria-hidden="true"></i></button>
    </div>

    <!--
        ناوبری اصلی: «خانه» + پنج هاب، و یک گروه «بیشتر».
        فهرست از jhd_nav_sections() می‌آید؛ همین جدول کشوی موبایل و ستون
        پیوندهای فوتر را هم تغذیه می‌کند، پس سه ناوبری هرگز از هم جدا نمی‌شوند.
    -->
    <nav class="jhd-navbar-desktop d-none d-lg-block" aria-label="ناوبری اصلی">
        <div class="container">
            <ul class="jhd-nav-list mb-0">
                <li><a href="<?= url() ?>" class="jhd-nav-link <?= $isActiveNav('/') ? 'active' : '' ?>" <?= $isActiveNav('/') ? 'aria-current="page"' : '' ?>>خانه</a></li>
                <?php foreach ($navSections['primary'] as $navSection): ?>
                <?= jhd_render_desktop_nav_item($navSection, $isActiveNav) ?>
                <?php endforeach; ?>
                <li class="jhd-has-sub jhd-nav-more">
                    <a href="<?= url('about') ?>" class="jhd-nav-link <?= $navMoreActive ? 'active' : '' ?>" aria-haspopup="true"<?= $navMoreActive ? ' aria-current="page"' : '' ?>>بیشتر</a>
                    <ul class="jhd-subnav jhd-subnav--align-end" role="menu">
                        <?php foreach ($navSections['more'] as $navSection): ?>
                        <li><a href="<?= sanitize(url((string)$navSection['route'])) ?>"><?= sanitize((string)$navSection['label']) ?></a></li>
                        <?php endforeach; ?>
                    </ul>
                </li>
            </ul>
        </div>
    </nav>
</header>

<!-- پس‌زمینه نیمه‌شفاف منوی همبرگر -->
<div id="drawerOverlay" class="jhd-drawer-overlay" hidden></div>

<!-- منوی کشویی موبایل (Hamburger Drawer) -->
<aside id="siteDrawer" class="jhd-drawer" role="dialog" aria-modal="true" aria-label="منوی اصلی" aria-hidden="true" inert>
    <div class="jhd-drawer-head">
        <span><i class="bi bi-grid ms-2"></i> فهرست بخش‌ها</span>
        <button id="drawerClose" class="jhd-icon-btn" aria-label="بستن منو"><i class="bi bi-x-lg"></i></button>
    </div>

    <div class="jhd-drawer-search">
        <form action="<?= formUrl('search') ?>" method="get" role="search">
            <?= formRouteFields('search') ?>
            <label class="visually-hidden" for="drawer-search">جستجو در محتوا</label>
            <input id="drawer-search" name="q" type="search" placeholder="جستجو در محتوا..." maxlength="200" value="<?= sanitize($_GET['q'] ?? '') ?>">
            <button type="submit" aria-label="جستجو"><i class="bi bi-search"></i></button>
        </form>
    </div>

    <div class="jhd-drawer-body">
        <div class="drawer-section">هاب‌های اصلی</div>
        <a href="<?= url() ?>" class="drawer-link <?= $isActiveNav('/') ? 'active' : '' ?>"><i class="bi bi-house"></i> خانه</a>
        <?php foreach ($navSections['primary'] as $navSection): ?>
        <?= jhd_render_drawer_nav_item($navSection, $isActiveNav) ?>
        <?php endforeach; ?>

        <div class="drawer-section">بخش‌های بیشتر</div>
        <details class="jhd-acc"<?= $navMoreActive ? ' open' : '' ?>>
            <summary><i class="bi bi-grid"></i> همهٔ بخش‌ها</summary>
            <div class="jhd-acc-body">
                <?php foreach ($navSections['more'] as $navSection): ?>
                <a href="<?= sanitize(url((string)$navSection['route'])) ?>" class="drawer-link">
                    <i class="bi <?= sanitize((string)$navSection['icon']) ?>"></i> <?= sanitize((string)$navSection['label']) ?>
                </a>
                <?php endforeach; ?>
            </div>
        </details>

        <div class="drawer-section">حساب کاربری</div>
        <?php if ($isAdminLoggedIn): ?>
        <!-- میان‌بر پنل مدیریت عمداً در ناوبری عمومی نمایش داده نمی‌شود. -->
        <a href="<?= adminProfileUrl() ?>" class="drawer-link"><i class="bi bi-person-gear"></i> پروفایل من</a>
        <a href="<?= adminLogoutUrl() ?>" class="drawer-link text-danger"><i class="bi bi-box-arrow-right"></i> خروج از حساب</a>
        <?php elseif ($isMemberLoggedIn): ?>
        <a href="<?= sanitize(url('notifications')) ?>" class="drawer-link"><i class="bi bi-bell"></i> اعلان‌ها<?php if ($memberUnreadNotifications > 0): ?> <span class="badge bg-danger"><?= number_format($memberUnreadNotifications) ?></span><?php endif; ?></a>
        <a href="<?= accountUrl() ?>" class="drawer-link"><i class="bi bi-person-circle"></i> حساب کاربری</a>
        <a href="<?= url('password-change') ?>" class="drawer-link"><i class="bi bi-key"></i> تغییر رمز</a>
        <a href="<?= logoutUrl() ?>" class="drawer-link text-danger"><i class="bi bi-box-arrow-right"></i> خروج از حساب</a>
        <?php else: ?>
        <a href="<?= loginUrl() ?>" class="drawer-link"><i class="bi bi-box-arrow-in-left"></i> ورود</a>
        <a href="<?= registerUrl() ?>" class="drawer-link"><i class="bi bi-person-plus"></i> ثبت‌نام</a>
        <?php endif; ?>
    </div>
</aside>

<main id="main-content" tabindex="-1">
<?php if (!empty($jhdDbNotice)): ?>
<div class="jhd-db-notice" role="status">
  <div class="container">
    <i class="bi bi-info-circle" aria-hidden="true"></i>
    <span><?= sanitize($jhdDbNotice) ?></span>
  </div>
</div>
<?php endif; ?>
