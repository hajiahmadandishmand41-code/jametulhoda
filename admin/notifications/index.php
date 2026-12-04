<?php
/**
 * admin/notifications/index.php — member announcement manager.
 */
declare(strict_types=1);

$adminTitle = 'مدیریت اعلان‌ها';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../../includes/notifications.php';
requireCapability('messages');

$db = getDB();
$error = '';
$notificationReady = true;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    requirePostCsrf();
    $rawAudience = $_POST['audience'] ?? 'all';
    $audience = is_string($rawAudience) ? $rawAudience : '';
    $targetId = null;
    if ($audience === 'member') {
        $rawTarget = $_POST['target_user_id'] ?? null;
        $parsedTarget = is_scalar($rawTarget) ? filter_var((string)$rawTarget, FILTER_VALIDATE_INT) : false;
        if ($parsedTarget === false || $parsedTarget < 1) {
            $error = 'شناسهٔ عضو را به‌درستی وارد کنید.';
        } else {
            $targetId = (int)$parsedTarget;
        }
    } elseif ($audience !== 'all') {
        $error = 'مخاطب انتخاب‌شده معتبر نیست.';
    }
    if ($error === '') {
        $getText = static function (string $key): string {
            $value = $_POST[$key] ?? '';
            return is_string($value) ? $value : '';
        };
        $result = jhd_notification_create(
            $db,
            (int)currentUser()['id'],
            $getText('title'),
            $getText('body'),
            $getText('link'),
            $getText('type') ?: 'info',
            $targetId
        );
        if (!empty($result['ok'])) {
            redirect(url('admin/notifications', ['sent' => (int)$result['recipients']]));
        }
        $error = (string)($result['error'] ?? 'ثبت اعلان ناموفق بود.');
    }
}

try {
    $history = jhd_notification_admin_history($db, 30);
} catch (Throwable) {
    $notificationReady = false;
    $history = [];
    if ($error === '') $error = 'جدول‌های اعلان هنوز در دیتابیس ساخته نشده‌اند؛ ابتدا migration این نسخه را اجرا کنید.';
}
$sentRaw = $_GET['sent'] ?? null;
$sentCount = is_scalar($sentRaw) ? filter_var((string)$sentRaw, FILTER_VALIDATE_INT) : false;
?>
<div class="admin-page-header">
  <div><h1 class="h4 mb-1">مرکز اعلان‌ها</h1><p class="text-muted mb-0">ارسال اطلاعیهٔ داخلی به اعضای فعال سایت و بررسی وضعیت خوانده‌شدن آن.</p></div>
</div>

<?php if ($sentCount !== false && $sentCount !== null && $sentCount > 0): ?>
<div class="alert alert-success" role="status">اعلان ثبت شد و برای <?= number_format((int)$sentCount) ?> عضو در صندوق داخلی قرار گرفت.</div>
<?php endif; ?>
<?php if ($error !== ''): ?><div class="alert <?= $notificationReady ? 'alert-danger' : 'alert-warning' ?>" role="alert"><?= sanitize($error) ?></div><?php endif; ?>

<?php if ($notificationReady): ?>
<section class="admin-card mb-4">
  <div class="admin-card-header">ارسال اعلان تازه</div>
  <div class="p-3">
    <p class="small text-muted">اعلان در صندوق داخلی حساب اعضا ثبت می‌شود. ارسال به همه فقط حساب‌های فعال با نقش «عضو سایت» را شامل می‌شود؛ پیام ایمیل یا اعلان مرورگر در این بخش ارسال نمی‌شود.</p>
    <form method="post" class="admin-form" onsubmit="return confirm(document.getElementById('notice-audience').value === 'all' ? 'این اعلان برای همهٔ اعضای فعال ارسال شود؟' : 'این اعلان برای عضو انتخاب‌شده ارسال شود؟')">
      <?= csrfField() ?>
      <div class="row g-3">
        <div class="col-12"><label for="notice-title">عنوان اعلان</label><input id="notice-title" class="form-control" name="title" maxlength="180" minlength="3" required value="<?= sanitize(is_string($_POST['title'] ?? null) ? $_POST['title'] : '') ?>"></div>
        <div class="col-12"><label for="notice-body">متن اعلان</label><textarea id="notice-body" class="form-control" name="body" rows="5" maxlength="3000" minlength="5" required><?= sanitize(is_string($_POST['body'] ?? null) ? $_POST['body'] : '') ?></textarea><div class="form-text">متن ساده؛ HTML و کد اجرا نمی‌شود.</div></div>
        <div class="col-md-4"><label for="notice-type">نوع اعلان</label><select id="notice-type" name="type" class="form-select"><option value="info">اطلاعیه</option><option value="success">خبر خوش</option><option value="warning">هشدار</option><option value="urgent">مهم</option></select></div>
        <div class="col-md-4"><label for="notice-audience">مخاطب</label><select id="notice-audience" name="audience" class="form-select"><option value="all" <?= (($_POST['audience'] ?? 'all') === 'all') ? 'selected' : '' ?>>همهٔ اعضای فعال</option><option value="member" <?= (($_POST['audience'] ?? '') === 'member') ? 'selected' : '' ?>>یک عضو مشخص</option></select></div>
        <div class="col-md-4"><label for="notice-target">شناسهٔ عضو (در ارسال تکی)</label><input id="notice-target" class="form-control" type="number" name="target_user_id" min="1" step="1" value="<?= sanitize(is_scalar($_POST['target_user_id'] ?? null) ? (string)$_POST['target_user_id'] : '') ?>" placeholder="شناسه از فهرست کاربران"></div>
        <div class="col-12"><label for="notice-link">پیوند داخلی اختیاری</label><input id="notice-link" class="form-control" type="text" name="link" maxlength="500" value="<?= sanitize(is_string($_POST['link'] ?? null) ? $_POST['link'] : '') ?>" placeholder="/news یا /account"><div class="form-text">فقط مسیر داخل همین وب‌سایت پذیرفته می‌شود؛ پیوند بیرونی مجاز نیست.</div></div>
      </div>
      <div class="mt-3"><button class="btn btn-primary" type="submit"><i class="bi bi-send ms-1"></i>ثبت و ارسال اعلان</button></div>
    </form>
  </div>
</section>
<?php endif; ?>

<section class="admin-card">
  <div class="admin-card-header">سوابق ارسال</div>
  <div class="table-responsive">
    <table class="table admin-table align-middle mb-0">
      <thead><tr><th>عنوان</th><th>مخاطب</th><th>دریافت‌کننده</th><th>خوانده‌شده</th><th>تاریخ</th></tr></thead>
      <tbody>
      <?php if (!$history): ?><tr><td colspan="5" class="text-center text-muted py-4">هنوز اعلانی ثبت نشده است.</td></tr><?php endif; ?>
      <?php foreach ($history as $notice): ?>
        <tr>
          <td><strong><?= sanitize((string)$notice['title']) ?></strong><div class="small text-muted"><?= sanitize(mb_strimwidth((string)$notice['body'], 0, 100, '…', 'UTF-8')) ?></div></td>
          <td><?= $notice['audience'] === 'all' ? 'همهٔ اعضای فعال' : 'عضو #' . (int)$notice['target_user_id'] ?></td>
          <td><?= number_format((int)$notice['recipient_count']) ?></td>
          <td><?= number_format((int)$notice['read_count']) ?> از <?= number_format((int)$notice['recipient_count']) ?></td>
          <td class="text-muted small"><?= sanitize(persianDate((string)$notice['created_at'])) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
