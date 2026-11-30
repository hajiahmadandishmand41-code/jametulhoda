<?php
/**
 * api/interactions/comments.php — نظرات محتوا (وب)
 *
 * GET  ?ref_type=post&ref_id=12&page=1&per_page=5
 *      → صفحه‌ای از نظرات تأییدشده (به‌همراه پاسخ‌ها) + شمارنده‌ها.
 * POST {ref_type, ref_id, body, parent_id?, csrf_token}                → ثبت نظر
 * POST {action:"delete", comment_id, csrf_token}                      → حذف نظر
 *
 * قواعد امنیتی در includes/interactions.php اعمال می‌شود: ورود، CSRF،
 * محدودیت نرخ، اعتبارسنجی متن، جلوگیری از تکرار و کنترل دسترسیِ حذف.
 * متن نظر به‌صورت HTML رندرشده برمی‌گردد (escape کامل سمت سرور) تا کلاینت
 * هیچ‌گاه مجبور به درج HTML خام از ورودی کاربر نباشد.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../includes/interactions.php';
startSecureSession();

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($method === 'OPTIONS') {
    header('Allow: GET, HEAD, POST, OPTIONS');
    http_response_code(204);
    exit;
}

if (!jhd_interactions_ready() || !jhd_comments_enabled()) {
    jhd_json_response(['ok' => false, 'error' => 'بخش نظرات در این سایت غیرفعال است.', 'code' => 'comments_disabled'], 403);
}

$settings = jhd_interaction_settings();
$viewer = currentUser();
if ((int)($viewer['id'] ?? 0) < 1) $viewer = null;
$isStaff = $viewer !== null && jhd_role_is_staff((string)($viewer['role'] ?? ''));

if ($method === 'GET' || $method === 'HEAD') {
    $refType = (string)($_GET['ref_type'] ?? '');
    $refId = isset($_GET['ref_id']) && is_scalar($_GET['ref_id']) ? (int)$_GET['ref_id'] : 0;
    $page = isset($_GET['page']) && is_scalar($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
    $perPage = isset($_GET['per_page']) && is_scalar($_GET['per_page']) ? (int)$_GET['per_page'] : $settings['per_page'];
    if (!jhd_interaction_type_valid($refType) || $refId < 1) {
        jhd_json_response(['ok' => false, 'error' => 'نوع و شناسهٔ محتوا لازم است.', 'code' => 'invalid_request'], 422);
    }
    if (!jhd_interaction_content_exists($refType, $refId)) {
        jhd_json_response(['ok' => false, 'error' => 'محتوای درخواستی پیدا نشد.', 'code' => 'not_found'], 404);
    }
    $result = jhd_comment_page($refType, $refId, $viewer, $page, $perPage > 0 ? $perPage : $settings['per_page']);
    jhd_json_response(['ok' => true, 'data' => [
        'ref_type'   => $refType,
        'ref_id'     => $refId,
        'page'       => $result['page'],
        'per_page'   => $result['per_page'],
        'total'      => $result['total'],
        'has_more'   => $result['has_more'],
        'items_html' => jhd_comment_list_html($result),
        'like_count' => jhd_like_count($refType, $refId),
        'liked'      => jhd_viewer_liked($refType, $refId, $viewer),
    ]]);
}

if ($method !== 'POST') {
    header('Allow: GET, HEAD, POST, OPTIONS');
    jhd_json_response(['ok' => false, 'error' => 'روش درخواست مجاز نیست.', 'code' => 'method_not_allowed'], 405);
}

if ($viewer === null) {
    jhd_json_response(['ok' => false, 'error' => 'برای ثبت یا حذف نظر باید وارد حساب کاربری شوید.', 'code' => 'auth_required'], 401);
}
jhd_require_api_csrf();

$payload = jhd_request_payload();
$action = is_string($payload['action'] ?? null) ? strtolower((string)$payload['action']) : 'create';
$refType = is_string($payload['ref_type'] ?? null) ? (string)$payload['ref_type'] : '';
$refId = isset($payload['ref_id']) && is_scalar($payload['ref_id']) ? (int)$payload['ref_id'] : 0;

if (!jhd_interaction_type_valid($refType) || $refId < 1) {
    jhd_json_response(['ok' => false, 'error' => 'نوع و شناسهٔ محتوا لازم است.', 'code' => 'invalid_request'], 422);
}
if (!jhd_interaction_content_exists($refType, $refId)) {
    jhd_json_response(['ok' => false, 'error' => 'محتوای درخواستی پیدا نشد.', 'code' => 'not_found'], 404);
}

if ($action === 'delete') {
    $commentId = isset($payload['comment_id']) && is_scalar($payload['comment_id']) ? (int)$payload['comment_id'] : 0;
    $result = jhd_delete_comment($commentId, $viewer);
    if (empty($result['ok'])) {
        jhd_json_response([
            'ok'    => false,
            'error' => (string)($result['error'] ?? 'حذف نظر انجام نشد.'),
            'code'  => (string)($result['code'] ?? 'delete_failed'),
        ], (int)($result['http'] ?? 400));
    }
    jhd_json_response(['ok' => true, 'data' => [
        'deleted'       => $commentId,
        'comment_count' => jhd_comment_count($refType, $refId),
    ]]);
}

// ── ثبت نظر ─────────────────────────────────────────────────────────────────
// تلهٔ ربات: فیلد پنهان باید خالی بماند. پاسخ عمومی است تا ربات چیزی یاد نگیرد.
$honeypot = $payload['website'] ?? '';
if (is_string($honeypot) && trim($honeypot) !== '') {
    jhd_json_response(['ok' => false, 'error' => 'درخواست پذیرفته نشد.', 'code' => 'invalid_request'], 422);
}

$result = jhd_create_comment($refType, $refId, $payload['body'] ?? null, $payload['parent_id'] ?? null, $viewer);
if (empty($result['ok'])) {
    jhd_json_response([
        'ok'    => false,
        'error' => (string)($result['error'] ?? 'ثبت نظر انجام نشد.'),
        'code'  => (string)($result['code'] ?? 'comment_failed'),
    ], (int)($result['http'] ?? 400));
}

$comment = (array)$result['comment'];
$status = (string)($result['status'] ?? 'pending');
jhd_json_response(['ok' => true, 'data' => [
    'comment'         => $comment,
    'status'          => $status,
    'parent_id'       => $comment['parent_id'],
    'html'            => jhd_comment_html($comment, $settings['replies'], $isStaff),
    'comment_count'   => jhd_comment_count($refType, $refId),
    'like_count'      => jhd_like_count($refType, $refId),
    'requires_review' => $status === 'pending',
    'message'         => $status === 'pending'
        ? 'نظر شما ثبت شد و پس از تأیید مدیر منتشر می‌شود.'
        : 'نظر شما منتشر شد.',
]], 201);
