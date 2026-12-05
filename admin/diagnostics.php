<?php
/**
 * وضعیت حساب/دیتابیس/نشست — بدون نمایش رمز، هش یا اسرار.
 */
$adminTitle = 'تشخیص وضعیت سامانه';
require_once __DIR__ . '/includes/header.php';
requireRole(['superadmin', 'admin']);

$report = [
    'php' => PHP_VERSION,
    'app_env' => APP_ENV,
    'pretty_urls' => JHD_PRETTY_URLS ? 'on' : 'off (query mode)',
    'https' => sessionCookieSecure() ? 'yes' : 'no',
    'session_driver' => env_value('SESSION_DRIVER', 'database'),
    'session_name' => session_name(),
    'session_status' => session_status() === PHP_SESSION_ACTIVE ? 'active' : 'inactive',
    'admin_session' => isLoggedIn() ? 'yes' : 'no',
];

require_once __DIR__ . '/../includes/storage.php';
$storage = storageConfigurationStatus();

$dbOk = false;
$tables = [];
$account = null;
try {
    $db = getDB();
    $dbOk = true;
    $driver = databaseDriver();
    $report['db_driver'] = $driver;
    foreach ([
        'users','categories','topics','posts','post_images','post_topics',
        'lesson_collections','lesson_volumes','lessons','lesson_topics',
        'contact_messages','media_files','settings','books','book_topics',
        'site_banners','featured_banners','app_sessions','login_limits',
        'stored_files','storage_deletions','pending_uploads'
    ] as $table) {
        try {
            $count = (int)$db->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
            $tables[$table] = ['ok' => true, 'rows' => $count];
        } catch (Throwable $e) {
            $tables[$table] = ['ok' => false, 'rows' => 0];
        }
    }
    $admin = currentAdmin();
    $stmt = $db->prepare('SELECT id, username, email, full_name, role, is_active, auth_version, last_login, created_at, password FROM users WHERE id=?');
    $stmt->execute([(int)$admin['id']]);
    $row = $stmt->fetch();
    if ($row) {
        $info = password_get_info((string)$row['password']);
        $account = [
            'id' => (int)$row['id'],
            'username' => $row['username'],
            'email' => $row['email'],
            'full_name' => $row['full_name'],
            'role' => $row['role'],
            'is_active' => (int)$row['is_active'] === 1 ? 'active' : 'inactive',
            'auth_version' => (int)$row['auth_version'],
            'last_login' => $row['last_login'] ?: 'never',
            'created_at' => $row['created_at'],
            'password_algo' => $info['algoName'] ?: 'invalid',
            'password_is_hash' => !empty($info['algo']) ? 'yes' : 'no',
        ];
    }
} catch (Throwable $e) {
    $report['db_error'] = get_class($e);
}
?>
<h1 class="h4 mb-3">تشخیص وضعیت سامانه</h1>
<p class="text-muted">این صفحه رمز عبور، هش یا اطلاعات محرمانه را نمایش نمی‌دهد. برای بررسی اینکه چرا ورود مدیر شکست می‌خورد از همین گزارش استفاده کنید.</p>

<div class="admin-card mb-3">
    <div class="admin-card-header">محیط اجرا</div>
    <div class="admin-card-body">
        <ul class="mb-0">
            <?php foreach ($report as $k => $v): ?>
            <li><strong><?= sanitize((string)$k) ?>:</strong> <?= sanitize((string)$v) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
</div>

<div class="admin-card mb-3">
    <div class="admin-card-header">فضای ذخیره‌سازی رسانه</div>
    <div class="admin-card-body">
        <p class="mb-2">
            درایور فعال: <strong><?= sanitize($storage['driver'] === 'vercel-unconfigured' ? 'vercel-unconfigured (فضای Blob متصل نیست)' : $storage['driver']) ?></strong>
            <?php if ($storage['ok']): ?>
                <span class="text-success">— آمادهٔ ذخیره‌سازی</span>
            <?php else: ?>
                <span class="text-danger">— آپلود فایل در این وضعیت انجام نمی‌شود</span>
            <?php endif; ?>
        </p>
        <?php if (!$storage['ok']): ?>
        <ul class="mb-2">
            <?php foreach ($storage['problems'] as $problem): ?>
            <li class="text-danger"><?= sanitize($problem) ?></li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
        <?php /* هشدارهای غیرمسدودکننده: آپلود کار می‌کند اما مسیر ضعیف‌تری فعال است. */ ?>
        <?php if (!empty($storage['warnings'])): ?>
        <ul class="mb-2">
            <?php foreach ($storage['warnings'] as $warning): ?>
            <li class="text-warning"><?= sanitize((string)$warning) ?></li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
        <div class="table-responsive">
            <table class="table admin-table mb-0">
                <tbody>
                <?php foreach ($storage['limits'] as $name => $value): ?>
                <tr><td><?= sanitize((string)$name) ?></td><td><?= sanitize((string)$value) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php $blob = (array)($storage['blob'] ?? []); if ($blob): ?>
        <ul class="mb-0 mt-2">
            <?php if (($blob['auth'] ?? 'none') !== 'none'): ?>
            <li><strong>نوع اعتبار Blob:</strong> <?= sanitize((string)$blob['auth']) ?>
                — <?= !empty($blob['usable']) ? '<span class="text-success">قابل استفاده</span>' : '<span class="text-danger">غیرقابل استفاده</span>' ?></li>
            <?php if (($blob['store_id'] ?? '') !== ''): ?>
            <li><strong>شناسهٔ فروشگاه (شناسه، نه secret):</strong> <?= sanitize((string)$blob['store_id']) ?></li>
            <?php endif; ?>
            <?php endif; ?>
            <?php if (($blob['suggested_base_url'] ?? '') !== ''): ?>
            <li><strong>مقدار لازم برای UPLOAD_BASE_URL:</strong>
                <code dir="ltr"><?= sanitize((string)$blob['suggested_base_url']) ?></code>
                <span class="text-muted">— این مقدار را در Environment Variables پروژهٔ Vercel ثبت کنید.</span></li>
            <?php endif; ?>
        </ul>
        <?php endif; ?>
        <p class="text-muted mb-0 mt-2">این گزارش هیچ مقدار محرمانه‌ای را نمایش نمی‌دهد؛ فقط نام متغیرهای پیکربندی‌نشده نوشته می‌شود.</p>
    </div>
</div>

<div class="admin-card mb-3">
    <div class="admin-card-header">حساب مدیر جاری</div>
    <div class="admin-card-body">
        <?php if ($account): ?>
        <ul class="mb-0">
            <?php foreach ($account as $k => $v): ?>
            <li><strong><?= sanitize((string)$k) ?>:</strong> <?= sanitize((string)$v) ?></li>
            <?php endforeach; ?>
        </ul>
        <?php else: ?>
        <p class="mb-0">حساب مدیر در نشست یافت نشد.</p>
        <?php endif; ?>
    </div>
</div>

<div class="admin-card mb-3">
    <div class="admin-card-header">جدول‌های اصلی</div>
    <div class="admin-card-body">
        <?php if (!$dbOk): ?>
        <p class="text-danger mb-0">اتصال به پایگاه داده برقرار نشد.</p>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table admin-table mb-0">
                <thead><tr><th>جدول</th><th>وضعیت</th><th>تعداد ردیف</th></tr></thead>
                <tbody>
                <?php foreach ($tables as $name => $meta): ?>
                <tr>
                    <td><?= sanitize($name) ?></td>
                    <td><?= $meta['ok'] ? 'موجود' : 'ناموجود' ?></td>
                    <td><?= $meta['ok'] ? number_format((int)$meta['rows']) : '—' ?></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
