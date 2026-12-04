<?php
/**
 * pages/notifications.php — private member notification inbox.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/member-auth.php';
require_once __DIR__ . '/../includes/notifications.php';

startSecureSession();
requireMember();
$user = currentUser();
$userId = (int)$user['id'];
$filter = (($_GET['filter'] ?? '') === 'unread') ? 'unread' : 'all';
$error = '';
$notificationReady = true;
$db = null;

try {
    $db = getDB();
} catch (Throwable) {
    $notificationReady = false;
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!$notificationReady || !($db instanceof PDO)) {
        $error = 'مرکز اعلان‌ها هنوز فعال نشده است؛ ساختار دیتابیس باید به‌روزرسانی شود.';
    } else {
        try {
            requirePostCsrf();
            if (isset($_POST['mark_all_read'])) {
                jhd_notification_mark_all_read($db, $userId);
            } elseif (isset($_POST['mark_read'])) {
                $rawId = $_POST['mark_read'] ?? null;
                $recipientId = is_scalar($rawId) ? filter_var((string)$rawId, FILTER_VALIDATE_INT) : false;
                if ($recipientId !== false && $recipientId > 0) {
                    jhd_notification_mark_read($db, $userId, (int)$recipientId);
                }
            }
            redirect(url('notifications', $filter === 'unread' ? ['filter' => 'unread'] : []));
        } catch (Throwable) {
            $notificationReady = false;
            $error = 'ثبت وضعیت اعلان انجام نشد. دوباره تلاش کنید یا وضعیت دیتابیس را بررسی کنید.';
        }
    }
}

$pageRaw = $_GET['page'] ?? 1;
$page = max(1, min(100000, is_scalar($pageRaw) ? (int)$pageRaw : 1));
$limit = 25;
$total = 0;
$unread = 0;
$pages = 1;
$items = [];
if ($notificationReady && $db instanceof PDO) {
    try {
        $total = jhd_notification_total_count($db, $userId, $filter === 'unread');
        $unread = jhd_notification_unread_count($db, $userId);
        $pages = max(1, (int)ceil($total / $limit));
        $page = min($page, $pages);
        $items = jhd_notification_list($db, $userId, $limit, ($page - 1) * $limit, $filter === 'unread');
    } catch (Throwable) {
        $notificationReady = false;
        $error = 'ساختار اعلان‌ها هنوز در دیتابیس نصب نشده است.';
        $items = [];
    }
}

$pageTitle = 'اعلان‌های حساب کاربری';
$pageDesc = 'اعلان‌ها و اطلاعیه‌های اختصاصی حساب کاربری شما.';
$canonicalOverride = url('notifications');
$noindexSeo = true;
$GLOBALS['JHD_DISABLE_PUBLIC_CACHE'] = true;
require_once __DIR__ . '/../includes/header.php';
?>
<section class="jhd-auth-page">
  <div class="container">
    <div class="jhd-auth-card jhd-auth-card-wide">
      <p class="jhd-kicker">مرکز اعلان‌ها</p>
      <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
        <div>
          <h1 class="mb-1">اعلان‌های من</h1>
          <p class="jhd-auth-lead mb-0"><?= number_format($unread) ?> اعلان خوانده‌نشده</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
          <a class="jhd-button jhd-button-ghost" href="<?= sanitize(url('notifications')) ?>">همه</a>
          <a class="jhd-button jhd-button-ghost" href="<?= sanitize(url('notifications', ['filter' => 'unread'])) ?>">خوانده‌نشده‌ها</a>
          <?php if ($unread > 0 && $notificationReady): ?>
          <form method="post" class="m-0"><?= csrfField() ?><button class="jhd-button" type="submit" name="mark_all_read" value="1">همه را خواندم</button></form>
          <?php endif; ?>
        </div>
      </div>
      <?php if (!$notificationReady): ?>
      <div class="alert alert-warning mt-4" role="status"><?= sanitize($error !== '' ? $error : 'مرکز اعلان‌ها هنوز در دیتابیس نصب نشده است.') ?></div>
      <?php elseif (!$items): ?>
      <div class="text-center py-5">
        <i class="bi bi-bell-slash display-5 text-muted" aria-hidden="true"></i>
        <h2 class="h5 mt-3">اعلانی برای نمایش وجود ندارد</h2>
        <p class="text-muted mb-0"><?= $filter === 'unread' ? 'همهٔ اعلان‌ها خوانده شده‌اند.' : 'اطلاعیه‌های تازهٔ مدرسه در همین بخش نمایش داده می‌شوند.' ?></p>
      </div>
      <?php else: ?>
      <div class="d-grid gap-3 mt-4">
        <?php foreach ($items as $item): ?>
        <?php
          $kind = in_array($item['type'], ['info','success','warning','urgent'], true) ? $item['type'] : 'info';
          $kindLabel = ['info'=>'اطلاعیه','success'=>'موفقیت','warning'=>'هشدار','urgent'=>'مهم'][$kind];
        ?>
        <article class="border rounded-3 p-3" style="background:<?= $item['read_at'] === null ? 'rgba(22,101,52,.045)' : 'transparent' ?>">
          <div class="d-flex justify-content-between align-items-start gap-2">
            <div class="min-w-0">
              <span class="badge <?= $kind === 'urgent' ? 'bg-danger' : ($kind === 'warning' ? 'bg-warning text-dark' : ($kind === 'success' ? 'bg-success' : 'bg-primary')) ?>"><?= sanitize($kindLabel) ?></span>
              <?php if ($item['read_at'] === null): ?><span class="badge bg-secondary">تازه</span><?php endif; ?>
              <h2 class="h6 mt-2 mb-1"><?= sanitize((string)$item['title']) ?></h2>
            </div>
            <time class="small text-muted text-nowrap" datetime="<?= sanitize((string)$item['created_at']) ?>"><?= sanitize(persianDate((string)$item['created_at'])) ?></time>
          </div>
          <p class="mb-2" style="white-space:pre-wrap"><?= sanitize((string)$item['body']) ?></p>
          <div class="d-flex flex-wrap align-items-center gap-2">
            <?php if (is_string($item['link']) && $item['link'] !== ''): ?><a class="btn btn-sm btn-outline-primary" href="<?= sanitize($item['link']) ?>">مشاهدهٔ پیوند <i class="bi bi-arrow-left-short"></i></a><?php endif; ?>
            <?php if ($item['read_at'] === null): ?>
            <form method="post" class="m-0"><?= csrfField() ?><input type="hidden" name="mark_read" value="<?= (int)$item['recipient_id'] ?>"><button class="btn btn-sm btn-outline-success" type="submit"><i class="bi bi-check2 ms-1"></i>خواندم</button></form>
            <?php else: ?><span class="small text-muted">خوانده‌شده</span><?php endif; ?>
          </div>
        </article>
        <?php endforeach; ?>
      </div>
      <?php if ($pages > 1): ?>
      <nav class="d-flex justify-content-center gap-2 mt-4" aria-label="صفحه‌بندی اعلان‌ها">
        <?php if ($page > 1): ?><a class="btn btn-outline-secondary btn-sm" href="<?= sanitize(url('notifications', array_filter(['filter'=>$filter === 'unread' ? 'unread' : null,'page'=>$page-1]))) ?>">قبلی</a><?php endif; ?>
        <span class="small text-muted align-self-center">صفحهٔ <?= number_format($page) ?> از <?= number_format($pages) ?></span>
        <?php if ($page < $pages): ?><a class="btn btn-outline-secondary btn-sm" href="<?= sanitize(url('notifications', array_filter(['filter'=>$filter === 'unread' ? 'unread' : null,'page'=>$page+1]))) ?>">بعدی</a><?php endif; ?>
      </nav>
      <?php endif; ?>
      <?php endif; ?>
    </div>
  </div>
</section>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
