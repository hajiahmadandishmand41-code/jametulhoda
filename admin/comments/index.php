<?php
/**
 * admin/comments/index.php — مدیریت نظرات کاربران
 *
 * مدیر می‌تواند:
 *   • همهٔ نظرات را با فیلتر وضعیت/نوع محتوا/جستجو ببیند،
 *   • نظر را تأیید یا رد کند (تأیید پیش از انتشار قابل تنظیم است)،
 *   • نظر نامناسب را حذف کند (پاسخ‌های همان نظر هم پاک می‌شوند)،
 *   • نظرات هر مطلب را جداگانه ببیند (پیوند «مشاهدهٔ مطلب» و فیلتر نوع/شناسه)،
 *   • تعداد لایک و نظر هر محتوا را در همان ردیف ببیند.
 *
 * امنیت: همهٔ عملیات فقط POST + توکن CSRF معتبر + قابلیت «messages» پنل.
 */
$adminTitle = 'نظرات کاربران';
require_once __DIR__ . '/../includes/header.php';

if (!jhd_can('messages')) {
    http_response_code(403);
    jhd_render_403();
}

$db = getDB();
$selfUrl = url('admin/comments');

/** بازگشت به همان فیلترها پس از عملیات (فقط پارامترهای مجاز). */
function jhd_comments_return_url(array $source): string
{
    $keep = [];
    foreach (['status', 'type', 'ref_id', 'q', 'page'] as $key) {
        $value = $source[$key] ?? null;
        if (is_string($value) && $value !== '') $keep[$key] = $value;
    }
    return url('admin/comments', $keep);
}

// ─── عملیات (POST + CSRF) ────────────────────────────────────────────────────
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $csrf = $_POST[CSRF_TOKEN_NAME] ?? '';
    if (!is_string($csrf) || !verifyCsrfToken($csrf)) {
        http_response_code(403);
        exit('درخواست نامعتبر است.');
    }
    $action = is_string($_POST['action'] ?? null) ? (string)$_POST['action'] : '';
    $commentId = isset($_POST['comment_id']) && is_scalar($_POST['comment_id']) ? (int)$_POST['comment_id'] : 0;
    $returnUrl = is_string($_POST['return'] ?? null) ? jhd_safe_redirect_target($_POST['return'], $selfUrl) : $selfUrl;

    try {
        if ($action === 'approve' && $commentId > 0) {
            $db->prepare("UPDATE content_comments SET status='approved', moderated_by=?, moderated_at=NOW(), updated_at=NOW() WHERE id=?")
               ->execute([(int)$admin['id'], $commentId]);
            $_SESSION['flash_msg'] = 'نظر تأیید و منتشر شد.';
            $_SESSION['flash_type'] = 'success';
        } elseif ($action === 'reject' && $commentId > 0) {
            $db->prepare("UPDATE content_comments SET status='rejected', moderated_by=?, moderated_at=NOW(), updated_at=NOW() WHERE id=?")
               ->execute([(int)$admin['id'], $commentId]);
            $_SESSION['flash_msg'] = 'نظر رد شد و از نمایش عمومی خارج گردید.';
            $_SESSION['flash_type'] = 'success';
        } elseif ($action === 'delete' && $commentId > 0) {
            $db->prepare('DELETE FROM content_comments WHERE id=?')->execute([$commentId]);
            $_SESSION['flash_msg'] = 'نظر و پاسخ‌های آن حذف شدند.';
            $_SESSION['flash_type'] = 'success';
        } elseif ($action === 'approve_all_pending') {
            $db->prepare("UPDATE content_comments SET status='approved', moderated_by=?, moderated_at=NOW(), updated_at=NOW() WHERE status='pending'")
               ->execute([(int)$admin['id']]);
            $_SESSION['flash_msg'] = 'همهٔ نظرات در انتظار تأیید، منتشر شدند.';
            $_SESSION['flash_type'] = 'success';
        } else {
            $_SESSION['flash_msg'] = 'درخواست معتبر نبود.';
            $_SESSION['flash_type'] = 'warning';
        }
    } catch (Throwable $e) {
        error_log('Admin comment action failed: ' . get_class($e));
        $_SESSION['flash_msg'] = 'عملیات انجام نشد. دوباره تلاش کنید.';
        $_SESSION['flash_type'] = 'danger';
    }
    redirect($returnUrl);
}

// ─── آمار کلی ────────────────────────────────────────────────────────────────
$stats = ['pending' => 0, 'approved' => 0, 'rejected' => 0, 'likes' => 0];
try {
    foreach ($db->query('SELECT status, COUNT(*) AS c FROM content_comments GROUP BY status')->fetchAll() as $row) {
        $key = (string)$row['status'];
        if (isset($stats[$key])) $stats[$key] = (int)$row['c'];
    }
    $stats['likes'] = (int)$db->query('SELECT COUNT(*) FROM content_likes')->fetchColumn();
} catch (Throwable $e) {
    error_log('Admin comment stats failed: ' . get_class($e));
}

// ─── فیلترها ────────────────────────────────────────────────────────────────
$status = is_string($_GET['status'] ?? null) ? (string)$_GET['status'] : 'pending';
if (!in_array($status, ['pending', 'approved', 'rejected', 'all'], true)) $status = 'pending';
$type = is_string($_GET['type'] ?? null) ? (string)$_GET['type'] : 'all';
if ($type !== 'all' && !jhd_interaction_type_valid($type)) $type = 'all';
$refId = isset($_GET['ref_id']) && is_scalar($_GET['ref_id']) ? max(0, (int)$_GET['ref_id']) : 0;
$q = is_string($_GET['q'] ?? null) ? mb_substr(trim((string)$_GET['q']), 0, 80, 'UTF-8') : '';
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 20;
$offset = ($page - 1) * $perPage;

$where = [];
$params = [];
if ($status !== 'all') {
    $where[] = 'c.status = ?';
    $params[] = $status;
}
if ($type !== 'all') {
    $where[] = 'c.ref_type = ?';
    $params[] = $type;
}
if ($refId > 0) {
    $where[] = 'c.ref_id = ?';
    $params[] = $refId;
}
if ($q !== '') {
    $where[] = '(c.body LIKE ? OR u.full_name LIKE ?)';
    $like = '%' . $q . '%';
    $params[] = $like;
    $params[] = $like;
}
$whereSql = $where ? implode(' AND ', $where) : '1=1';

$total = 0;
$rows = [];
try {
    $countStmt = $db->prepare("SELECT COUNT(*) FROM content_comments c JOIN users u ON u.id=c.user_id WHERE $whereSql");
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();

    $stmt = $db->prepare(
        "SELECT c.id, c.ref_type, c.ref_id, c.parent_id, c.body, c.status, c.created_at,
                u.full_name, u.avatar,
                (SELECT COUNT(*) FROM content_comments r WHERE r.parent_id = c.id) AS reply_count,
                (SELECT p.body FROM content_comments p WHERE p.id = c.parent_id) AS parent_body
         FROM content_comments c
         JOIN users u ON u.id = c.user_id
         WHERE $whereSql
         ORDER BY CASE WHEN c.status='pending' THEN 0 ELSE 1 END, c.created_at DESC, c.id DESC
         LIMIT " . (int)$perPage . ' OFFSET ' . (int)$offset
    );
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
} catch (Throwable $e) {
    error_log('Admin comment list failed: ' . get_class($e));
}

$refs = array_map(static fn(array $row): array => [(string)$row['ref_type'], (int)$row['ref_id']], $rows);
$titles = jhd_interaction_titles_batch($refs);
$counts = jhd_interaction_counts_batch($refs);
$totalPages = max(1, (int)ceil($total / $perPage));
$statusLabels = jhd_comment_status_labels();
$typeLabels = ['post' => 'مطلب', 'book' => 'کتاب', 'lesson' => 'درس', 'media' => 'رسانه'];
$selfQuery = jhd_comments_return_url($_GET);
?>
<div class="admin-page-heading d-flex flex-wrap justify-content-between align-items-start gap-2">
    <div>
        <h1 class="h4 mb-1"><i class="bi bi-chat-square-text ms-1 text-primary"></i>نظرات کاربران</h1>
        <p class="text-muted mb-0">نظرات ثبت‌شده روی مطالب، کتاب‌ها، درس‌ها و رسانه‌ها را ببینید، تأیید یا حذف کنید. تأیید پیش از انتشار از «تنظیمات سایت» قابل تغییر است.</p>
    </div>
    <?php if ($stats['pending'] > 0): ?>
    <form method="post" action="<?= sanitize($selfUrl) ?>" class="mb-0" data-confirm="همهٔ نظرات در انتظار تأیید منتشر شوند؟">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="approve_all_pending">
        <input type="hidden" name="return" value="<?= sanitize($selfQuery) ?>">
        <button type="submit" class="btn btn-sm btn-success"><i class="bi bi-check2-all ms-1"></i>تأیید همهٔ در انتظار (<?= jhd_count_label($stats['pending']) ?>)</button>
    </form>
    <?php endif; ?>
</div>

<?php if (!empty($_SESSION['flash_msg'])): ?>
<div class="alert alert-<?= sanitize($_SESSION['flash_type'] ?? 'info') ?> alert-dismissible" role="status">
    <?= sanitize($_SESSION['flash_msg']) ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="بستن"></button>
</div>
<?php unset($_SESSION['flash_msg'], $_SESSION['flash_type']); endif; ?>

<?php if (!jhd_interactions_ready()): ?>
<div class="alert alert-warning" role="alert">
    <i class="bi bi-exclamation-triangle ms-1"></i>
    جدول‌های تعامل هنوز ساخته نشده‌اند. یک بار <code>php bin/migrate.php</code> را اجرا کنید.
</div>
<?php endif; ?>

<div class="row g-3 mb-4 admin-comment-stats">
    <div class="col-6 col-lg-3"><div class="admin-card h-100"><div class="admin-card-body d-flex align-items-center gap-2">
        <span class="admin-stat-icon admin-stat-icon--gold"><i class="bi bi-hourglass-split"></i></span>
        <div><span class="admin-stat-label">در انتظار تأیید</span><strong class="admin-stat-value"><?= jhd_count_label($stats['pending']) ?></strong></div>
    </div></div></div>
    <div class="col-6 col-lg-3"><div class="admin-card h-100"><div class="admin-card-body d-flex align-items-center gap-2">
        <span class="admin-stat-icon"><i class="bi bi-check2-circle"></i></span>
        <div><span class="admin-stat-label">منتشرشده</span><strong class="admin-stat-value"><?= jhd_count_label($stats['approved']) ?></strong></div>
    </div></div></div>
    <div class="col-6 col-lg-3"><div class="admin-card h-100"><div class="admin-card-body d-flex align-items-center gap-2">
        <span class="admin-stat-icon admin-stat-icon--muted"><i class="bi bi-slash-circle"></i></span>
        <div><span class="admin-stat-label">ردشده</span><strong class="admin-stat-value"><?= jhd_count_label($stats['rejected']) ?></strong></div>
    </div></div></div>
    <div class="col-6 col-lg-3"><div class="admin-card h-100"><div class="admin-card-body d-flex align-items-center gap-2">
        <span class="admin-stat-icon"><i class="bi bi-hand-thumbs-up"></i></span>
        <div><span class="admin-stat-label">کل پسندیدن‌ها</span><strong class="admin-stat-value"><?= jhd_count_label($stats['likes']) ?></strong></div>
    </div></div></div>
</div>

<div class="d-flex flex-wrap gap-2 mb-3 align-items-center">
    <?php foreach (['pending' => 'در انتظار', 'approved' => 'منتشرشده', 'rejected' => 'ردشده', 'all' => 'همه'] as $key => $label): ?>
    <a class="btn btn-sm <?= $status === $key ? 'btn-primary' : 'btn-outline-secondary' ?>"
       href="<?= sanitize(url('admin/comments', array_filter(['status' => $key, 'type' => $type !== 'all' ? $type : '', 'ref_id' => $refId ?: '', 'q' => $q], static fn($v) => $v !== ''))) ?>">
        <?= $label ?>
        <?php if ($key === 'pending' && $stats['pending'] > 0): ?><span class="badge bg-danger ms-1"><?= jhd_count_label($stats['pending']) ?></span><?php endif; ?>
    </a>
    <?php endforeach; ?>
</div>

<form method="get" action="<?= sanitize($selfUrl) ?>" class="admin-card admin-comments-filter mb-3">
    <div class="admin-card-body d-flex flex-wrap gap-2 align-items-end">
        <div class="flex-grow-1" style="min-width:180px">
            <label class="form-label" for="comment-search">جستجو</label>
            <input id="comment-search" type="search" name="q" class="form-control form-control-sm" maxlength="80" value="<?= sanitize($q) ?>" placeholder="متن نظر یا نام نویسنده…">
        </div>
        <div>
            <label class="form-label" for="comment-type">نوع محتوا</label>
            <select id="comment-type" name="type" class="form-select form-select-sm">
                <option value="all"<?= $type === 'all' ? ' selected' : '' ?>>همه</option>
                <?php foreach ($typeLabels as $tk => $tl): ?>
                <option value="<?= sanitize($tk) ?>"<?= $type === $tk ? ' selected' : '' ?>><?= sanitize($tl) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="form-label" for="comment-ref">شناسهٔ محتوا</label>
            <input id="comment-ref" type="number" min="0" name="ref_id" class="form-control form-control-sm" value="<?= $refId ?: '' ?>" placeholder="مثلاً ۱۲">
        </div>
        <input type="hidden" name="status" value="<?= sanitize($status) ?>">
        <button class="btn btn-sm btn-primary" type="submit"><i class="bi bi-funnel ms-1"></i>فیلتر</button>
        <a class="btn btn-sm btn-outline-secondary" href="<?= sanitize($selfUrl) ?>">پاک‌کردن</a>
    </div>
</form>

<div class="admin-card">
    <div class="admin-card-header d-flex justify-content-between align-items-center gap-2 flex-wrap">
        <span><?= jhd_count_label($total) ?> نظر در این نمایش</span>
        <span class="text-muted small">صفحهٔ <?= jhd_count_label($page) ?> از <?= jhd_count_label($totalPages) ?></span>
    </div>
    <div class="admin-card-body">
<?php if (!$rows): ?>
    <div class="jhd-empty-state">
        <i class="bi bi-chat-square" aria-hidden="true"></i>
        <h5>نظری با این فیلتر پیدا نشد</h5>
        <p class="text-muted">وقتی کاربران نظر ثبت کنند، همین‌جا نمایش داده می‌شود.</p>
    </div>
<?php else: ?>
    <div class="admin-comment-list">
    <?php foreach ($rows as $row):
        $id = (int)$row['id'];
        $refKey = $row['ref_type'] . ':' . (int)$row['ref_id'];
        $refTitle = $titles[$refKey] ?? ('#' . (int)$row['ref_id']);
        $refCounts = $counts[$refKey] ?? ['likes' => 0, 'comments' => 0];
        $rowStatus = (string)$row['status'];
        $badgeClass = $rowStatus === 'approved' ? 'bg-success' : ($rowStatus === 'pending' ? 'bg-warning text-dark' : 'bg-secondary');
    ?>
    <article class="admin-comment">
        <div class="admin-comment__head">
            <div class="admin-comment__author">
                <span class="admin-comment__avatar" aria-hidden="true"><?= sanitize(mb_substr((string)($row['full_name'] ?: 'کاربر'), 0, 1, 'UTF-8')) ?></span>
                <div>
                    <strong><?= sanitize((string)($row['full_name'] ?: 'کاربر جامعه‌الهدی')) ?></strong>
                    <span class="badge <?= $badgeClass ?> ms-1"><?= sanitize($statusLabels[$rowStatus] ?? $rowStatus) ?></span>
                    <?php if (!empty($row['parent_id'])): ?><span class="badge bg-light text-dark border ms-1">پاسخ به نظر #<?= (int)$row['parent_id'] ?></span><?php endif; ?>
                    <?php if ((int)$row['reply_count'] > 0): ?><span class="badge bg-light text-dark border ms-1"><?= jhd_count_label((int)$row['reply_count']) ?> پاسخ</span><?php endif; ?>
                    <div class="admin-comment__meta">
                        <span><i class="bi bi-calendar3"></i> <?= persianDate((string)$row['created_at']) ?></span>
                        <span><i class="bi bi-clock"></i> <?= sanitize(jhd_fa_digits(timeAgo((string)$row['created_at']))) ?></span>
                        <span><i class="bi bi-tag"></i> <?= sanitize($typeLabels[(string)$row['ref_type']] ?? (string)$row['ref_type']) ?></span>
                    </div>
                </div>
            </div>
            <div class="admin-comment__ref">
                <a href="<?= sanitize(jhd_interaction_content_url((string)$row['ref_type'], (int)$row['ref_id']) . '#comment-' . $id) ?>" target="_blank" rel="noopener noreferrer">
                    <i class="bi bi-box-arrow-up-left ms-1"></i><?= sanitize(mb_strimwidth($refTitle, 0, 60, '…')) ?>
                </a>
                <span class="admin-comment__counts">
                    <span title="لایک‌های این محتوا"><i class="bi bi-hand-thumbs-up"></i> <?= jhd_count_label((int)$refCounts['likes']) ?></span>
                    <span title="نظرات تأییدشدهٔ این محتوا"><i class="bi bi-chat"></i> <?= jhd_count_label((int)$refCounts['comments']) ?></span>
                </span>
            </div>
        </div>
        <div class="admin-comment__body"><?= nl2br(sanitize((string)$row['body']), false) ?></div>
        <?php if (!empty($row['parent_body'])): ?>
        <div class="admin-comment__parent"><i class="bi bi-reply-fill ms-1"></i><?= sanitize(mb_strimwidth((string)$row['parent_body'], 0, 160, '…')) ?></div>
        <?php endif; ?>
        <div class="admin-comment__actions">
            <?php if ($rowStatus !== 'approved'): ?>
            <form method="post" action="<?= sanitize($selfUrl) ?>" class="mb-0">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="approve">
                <input type="hidden" name="comment_id" value="<?= $id ?>">
                <input type="hidden" name="return" value="<?= sanitize($selfQuery) ?>">
                <button type="submit" class="btn btn-sm btn-success"><i class="bi bi-check2 ms-1"></i>تأیید و انتشار</button>
            </form>
            <?php endif; ?>
            <?php if ($rowStatus !== 'rejected'): ?>
            <form method="post" action="<?= sanitize($selfUrl) ?>" class="mb-0">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="reject">
                <input type="hidden" name="comment_id" value="<?= $id ?>">
                <input type="hidden" name="return" value="<?= sanitize($selfQuery) ?>">
                <button type="submit" class="btn btn-sm btn-outline-secondary"><i class="bi bi-slash-circle ms-1"></i>رد کردن</button>
            </form>
            <?php endif; ?>
            <form method="post" action="<?= sanitize($selfUrl) ?>" class="mb-0" data-confirm="این نظر و همهٔ پاسخ‌هایش برای همیشه حذف شوند؟">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="comment_id" value="<?= $id ?>">
                <input type="hidden" name="return" value="<?= sanitize($selfQuery) ?>">
                <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash ms-1"></i>حذف</button>
            </form>
        </div>
    </article>
    <?php endforeach; ?>
    </div>

    <?php if ($totalPages > 1): ?>
    <?php
    $pageUrl = static function (int $target) use ($status, $type, $refId, $q): string {
        return url('admin/comments', array_filter([
            'status' => $status,
            'type' => $type !== 'all' ? $type : '',
            'ref_id' => $refId ?: '',
            'q' => $q,
            'page' => $target,
        ], static fn($v) => $v !== ''));
    };
    ?>
    <nav class="mt-3" aria-label="صفحه‌بندی نظرات">
        <ul class="pagination pagination-sm justify-content-center flex-wrap mb-0">
            <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>"><a class="page-link" href="<?= sanitize($pageUrl(max(1, $page - 1))) ?>">قبلی</a></li>
            <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
            <li class="page-item <?= $p === $page ? 'active' : '' ?>"><a class="page-link" href="<?= sanitize($pageUrl($p)) ?>"><?= jhd_count_label($p) ?></a></li>
            <?php endfor; ?>
            <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>"><a class="page-link" href="<?= sanitize($pageUrl(min($totalPages, $page + 1))) ?>">بعدی</a></li>
        </ul>
    </nav>
    <?php endif; ?>
<?php endif; ?>
    </div>
</div>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
