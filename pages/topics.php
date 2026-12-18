<?php
/**
 * topics.php — آرشیو واقعی «موضوعات علمی».
 *
 * موضوعات فعال را با اولویت «ویژه» نشان می‌دهد؛ هر کاشی مستقیماً به صفحهٔ
 * اختصاصی همان موضوع (pages/topic.php) می‌رود. هیچ تغییرمسیر به آرشیو مقالات
 * وجود ندارد.
 */
$pageTitle = 'موضوعات علمی';
$metaTitleOverride = 'موضوعات علمی | مدرسه جامعه‌الهدی';
$pageDesc = 'آرشیو موضوعات علمی مدرسه جامعه‌الهدی: قرآن، حدیث، فقه، مهدویت، اخلاق و سایر حوزه‌های علوم اسلامی.';
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';

// نشانی‌های قدیمی «فهرست + ?slug=» (مثل /topic.php?slug=...) باید مانند
// /post.php?slug=... صفحهٔ اختصاصی همان موضوع را نشان دهند، نه فهرست را.
if (trim((string)($_GET['slug'] ?? '')) !== '') {
    require __DIR__ . '/topic.php';
    return;
}

startPublicSession();

$search = trim((string)($_GET['q'] ?? ''));
$topicsPageCfg = jhd_internal_page_config('topics');
$topicsMode = (string)($topicsPageCfg['mode'] ?? 'grid');
$topicsSort = isset($_GET['sort']) && is_string($_GET['sort']) ? trim($_GET['sort']) : (string)($topicsPageCfg['sort'] ?? 'featured');
if (!in_array($topicsSort, ['newest', 'oldest', 'featured', 'manual'], true)) $topicsSort = 'featured';

$rawTopics = getTopics(['active' => 1]);
$topics = [];
foreach ($rawTopics as $rt) {
    $tid = (int)$rt['id'];
    $disp = jhd_topic_display($tid);
    if (($disp['visibility'] ?? 'public') !== 'public') continue;
    if (!in_array('topics_archive', $disp['placements'] ?? ['topics_archive'], true)) continue;
    $topics[] = $rt;
}

/** تاریخ واقعی مرتب‌سازی: created_at دیتابیس (id فقط پشتیبان است). */
$topicDate = static fn(array $t): int => strtotime((string)($t['created_at'] ?? '')) ?: (strtotime((string)($t['updated_at'] ?? '')) ?: (int)($t['id'] ?? 0));

usort($topics, static function (array $a, array $b) use ($topicsSort, $topicDate): int {
    if ($topicsSort === 'newest') {
        return $topicDate($b) <=> $topicDate($a) ?: ((int)($b['id'] ?? 0) <=> (int)($a['id'] ?? 0));
    }
    if ($topicsSort === 'oldest') {
        return $topicDate($a) <=> $topicDate($b) ?: ((int)($a['id'] ?? 0) <=> (int)($b['id'] ?? 0));
    }
    if ($topicsSort === 'manual') {
        return (int)($a['sort_order'] ?? 0) <=> (int)($b['sort_order'] ?? 0)
            ?: strcasecmp((string)($a['name'] ?? ''), (string)($b['name'] ?? ''));
    }
    $fa = (int)($a['is_featured'] ?? 0);
    $fb = (int)($b['is_featured'] ?? 0);
    if ($fa !== $fb) return $fb <=> $fa;
    return (int)($a['sort_order'] ?? 0) <=> (int)($b['sort_order'] ?? 0)
        ?: strcasecmp((string)($a['name'] ?? ''), (string)($b['name'] ?? ''));
});

if ($search !== '') {
    // جست‌وجو روی همهٔ سطوح (ریشه و زیرموضوع) انجام می‌شود.
    $topics = array_values(array_filter($topics, static function (array $t) use ($search): bool {
        $hay = (string)($t['name'] ?? '') . ' ' . (string)($t['description'] ?? '') . ' ' . (string)($t['intro'] ?? '');
        return mb_stripos($hay, $search) !== false;
    }));
} else {
    // نمای سلسله‌مراتبی: فقط موضوع‌های ریشه کاشی می‌شوند؛ زیرموضوع‌ها
    // روی همان کاشی (چیپ) و در صفحهٔ اختصاصی موضوع دیده می‌شوند.
    $topics = array_values(array_filter($topics, static fn(array $t): bool => empty($t['parent_id'])));
}

$totalTopics = count($topics);
// صفحه‌بندی آرشیو (ثبت در بودجهٔ هر صفحه؛ تنظیمات مدیریت سقف را می‌دهد).
$perPage = max(4, min(96, (int)($topicsPageCfg['per_page'] ?? 24)));
$page = max(1, (int)($_GET['page'] ?? 1));
$pagesTotal = (int)ceil(max(1, $totalTopics) / $perPage);
$keepParams = static fn(array $extra = []): array => array_filter(
    array_replace(array_filter(['q' => $search, 'sort' => $topicsSort !== 'featured' ? $topicsSort : ''], static fn($v) => $v !== ''), $extra),
    static fn($v) => $v !== '' && $v !== null
);
jhd_validate_pagination($page, $totalTopics, $perPage, 'موضوعات علمی', url('topics', $keepParams()), 'موضوعات علمی');
$topics = array_slice($topics, ($page - 1) * $perPage, $perPage);

// زیرموضوع‌ها و شمارش محتوا فقط برای همین صفحه — بدون N+1.
$childrenMap = getTopicChildrenMap();
$pageTopicIds = array_map(static fn(array $t): int => (int)$t['id'], $topics);
$contentCounts = jhd_topic_content_counts($pageTopicIds);
foreach ($topics as &$t) {
    $t['children'] = $childrenMap[(int)$t['id']] ?? [];
}
unset($t);

$breadcrumbs = [
    ['name' => 'صفحه اصلی', 'url' => url()],
    ['name' => 'موضوعات علمی', 'url' => url('topics')],
];
$breadcrumbsJsonLd = breadcrumbsJsonLd($breadcrumbs);

$canonicalParts = $page > 1 ? ['page' => $page] : [];
$canonicalOverride = url('topics', $canonicalParts);

require_once __DIR__ . '/../includes/header.php';
?>
<div class="breadcrumb-bar">
  <div class="container">
    <nav aria-label="breadcrumb">
      <ol class="breadcrumb mb-0">
        <?php foreach ($breadcrumbs as $i => $bc): $isLast = ($i === count($breadcrumbs) - 1); ?>
        <li class="breadcrumb-item <?= $isLast ? 'active' : '' ?>" <?= $isLast ? 'aria-current="page"' : '' ?>>
          <?php if (!$isLast): ?><a href="<?= sanitize($bc['url']) ?>"><?= sanitize($bc['name']) ?></a><?php else: ?><?= sanitize($bc['name']) ?><?php endif; ?>
        </li>
        <?php endforeach; ?>
      </ol>
    </nav>
  </div>
</div>

<div class="jhd-section" data-display-mode="<?= sanitize($topicsMode) ?>">
  <div class="container">
    <?= jhd_page_head([
        'eyebrow' => 'هاب علمی',
        'icon' => 'bi-diagram-3',
        'title' => 'موضوعات علمی',
        'lead' => 'حوزه‌های علوم اسلامی را یک‌جا ببینید؛ هر موضوع مقالات، کتاب‌ها، درس‌ها و زیرموضوع‌های مرتبط را گرد می‌آورد.',
        'actions' => $totalTopics > 0 ? '<span class="jhd-chip"><i class="bi bi-collection"></i>' . number_format($totalTopics) . ' موضوع</span>' : '',
    ]) ?>

    <form method="get" action="<?= formUrl('topics') ?>" class="mb-3" role="search">
      <?= formRouteFields('topics') ?>
      <div class="input-group" style="max-width:420px">
        <input type="search" name="q" class="form-control" placeholder="جستجو در موضوعات..." value="<?= sanitize($search) ?>">
        <button class="btn btn-primary" type="submit" aria-label="جستجو"><i class="bi bi-search"></i></button>
        <?php if ($search): ?>
        <a href="<?= sanitize(url('topics')) ?>" class="btn btn-outline-secondary" title="حذف فیلتر"><i class="bi bi-x-lg"></i></a>
        <?php endif; ?>
      </div>
    </form>

    <?php if ($totalTopics > 1): ?>
    <nav class="d-flex flex-wrap align-items-center gap-1 small mb-4" aria-label="مرتب‌سازی موضوعات">
      <span class="text-muted ms-1">مرتب‌سازی:</span>
      <?php foreach (['featured' => 'ویژه‌ها', 'manual' => 'دستی', 'newest' => 'جدیدترین', 'oldest' => 'قدیمی‌ترین'] as $sKey => $sLbl): ?>
        <a href="<?= sanitize(url('topics', $keepParams(['sort' => $sKey === 'featured' ? '' : $sKey, 'page' => '']))) ?>"
           class="jhd-chip <?= $topicsSort === $sKey ? 'active' : '' ?>"<?= $topicsSort === $sKey ? ' aria-current="true"' : '' ?>><?= sanitize($sLbl) ?></a>
      <?php endforeach; ?>
    </nav>
    <?php endif; ?>

    <?php if (empty($topics)): ?>
      <?= renderEmptyState('bi-diagram-3', $search ? 'موضوعی مطابق با جستجوی شما یافت نشد.' : 'هنوز موضوع فعالی ثبت نشده است.', url(), 'صفحه اصلی') ?>
    <?php else: ?>
      <div class="row <?= $topicsMode === 'slider' ? 'jhd-home-slider' : 'g-2' ?>"<?= $topicsMode === 'slider' ? ' tabindex="0" aria-label="فهرست موضوعات قابل پیمایش"' : '' ?>>
        <?php foreach ($topics as $t):
            $id = (int)$t['id'];
            $counts = [
                ['icon' => 'bi-file-text', 'label' => 'مطلب', 'value' => (int)($contentCounts[$id]['posts'] ?? 0)],
                ['icon' => 'bi-book', 'label' => 'کتاب', 'value' => (int)($contentCounts[$id]['books'] ?? 0)],
                ['icon' => 'bi-mortarboard', 'label' => 'درس', 'value' => (int)($contentCounts[$id]['lessons'] ?? 0)],
            ];
            $counts = array_values(array_filter($counts, static fn($c) => (int)$c['value'] > 0));
            $colClass = match ($topicsMode) {
                'list', 'rows', 'horizontal', 'minimal' => 'col-12',
                'slider' => 'jhd-home-slide',
                default  => 'col-12 col-sm-6 col-lg-3',
            };
            echo renderTopicCard($t, [
                'compact'       => in_array($topicsMode, ['grid', 'rows', 'auto', 'minimal', 'slider'], true),
                'row'           => $topicsMode === 'horizontal',
                'minimal_title' => $topicsMode === 'minimal',
                'counts'        => $counts,
                'col'           => $colClass,
                'show_media'    => $topicsPageCfg['show_media'] ?? true,
                'show_excerpt'  => $topicsPageCfg['show_excerpt'] ?? true,
                'show_counts'   => $topicsPageCfg['show_counts'] ?? true,
            ]);
        endforeach; ?>
      </div>

      <?php if ($pagesTotal > 1): ?>
      <nav class="mt-4" aria-label="صفحه‌بندی موضوعات">
        <?= paginate($totalTopics, $perPage, $page, url('topics', $keepParams(['page' => '%d']))) ?>
      </nav>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
