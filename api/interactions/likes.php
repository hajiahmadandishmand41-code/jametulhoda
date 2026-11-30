<?php
/**
 * api/interactions/likes.php — لایک/برداشتن لایک از دید وب
 *
 * GET  ?ref_type=post&ref_id=12   → شمارنده + وضعیت لایک کاربر جاری (اختیاری)
 * POST {ref_type, ref_id, action:like|unlike}  → تغییر idempotent + شمارندهٔ تازه
 *
 * قواعد:
 *   • نوشتن فقط با کاربر واردشده و توکن CSRF (هدر X-CSRF-Token یا بدنه).
 *   • شمارنده همیشه از COUNT(*) دیتابیس می‌آید؛ هیچ عددی از کلاینت پذیرفته نمی‌شود.
 *   • قید یکتایی content_likes از لایک تکراری جلوگیری می‌کند.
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

if (!jhd_interactions_ready() || !jhd_likes_enabled()) {
    jhd_json_response(['ok' => false, 'error' => 'بخش پسندیدن در این سایت غیرفعال است.', 'code' => 'likes_disabled'], 403);
}

$viewer = currentUser();
if ((int)($viewer['id'] ?? 0) < 1) $viewer = null;

if ($method === 'GET' || $method === 'HEAD') {
    $refType = (string)($_GET['ref_type'] ?? '');
    $refId = isset($_GET['ref_id']) && is_scalar($_GET['ref_id']) ? (int)$_GET['ref_id'] : 0;
    if (!jhd_interaction_type_valid($refType) || $refId < 1) {
        jhd_json_response(['ok' => false, 'error' => 'نوع و شناسهٔ محتوا لازم است.', 'code' => 'invalid_request'], 422);
    }
    if (!jhd_interaction_content_exists($refType, $refId)) {
        jhd_json_response(['ok' => false, 'error' => 'محتوای درخواستی پیدا نشد.', 'code' => 'not_found'], 404);
    }
    jhd_json_response(['ok' => true, 'data' => [
        'ref_type'      => $refType,
        'ref_id'        => $refId,
        'like_count'    => jhd_like_count($refType, $refId),
        'liked'         => jhd_viewer_liked($refType, $refId, $viewer),
        'comment_count' => jhd_comment_count($refType, $refId),
    ]]);
}

if ($method !== 'POST') {
    header('Allow: GET, HEAD, POST, OPTIONS');
    jhd_json_response(['ok' => false, 'error' => 'روش درخواست مجاز نیست.', 'code' => 'method_not_allowed'], 405);
}

if ($viewer === null) {
    jhd_json_response(['ok' => false, 'error' => 'برای پسندیدن باید وارد حساب کاربری شوید.', 'code' => 'auth_required'], 401);
}
jhd_require_api_csrf();

$payload = jhd_request_payload();
$refType = is_string($payload['ref_type'] ?? null) ? (string)$payload['ref_type'] : '';
$refId = isset($payload['ref_id']) && is_scalar($payload['ref_id']) ? (int)$payload['ref_id'] : 0;
$action = is_string($payload['action'] ?? null) ? strtolower((string)$payload['action']) : 'toggle';

if (!jhd_interaction_type_valid($refType) || $refId < 1) {
    jhd_json_response(['ok' => false, 'error' => 'نوع و شناسهٔ محتوا لازم است.', 'code' => 'invalid_request'], 422);
}
if (!jhd_interaction_content_exists($refType, $refId)) {
    jhd_json_response(['ok' => false, 'error' => 'محتوای درخواستی پیدا نشد.', 'code' => 'not_found'], 404);
}

$userId = (int)$viewer['id'];
if (jhd_interaction_rate_limited('like-user', (string)$userId, 240)) {
    jhd_json_response(['ok' => false, 'error' => 'تعداد عملیات بیش از حد مجاز است. کمی بعد دوباره تلاش کنید.', 'code' => 'rate_limited'], 429);
}

$currentlyLiked = jhd_viewer_liked($refType, $refId, $viewer);
$target = match ($action) {
    'like'   => true,
    'unlike' => false,
    default  => !$currentlyLiked,
};

if (!jhd_set_like($refType, $refId, $userId, $target)) {
    jhd_json_response(['ok' => false, 'error' => 'ثبت لایک در این لحظه ممکن نیست. بعداً دوباره تلاش کنید.', 'code' => 'unavailable'], 503);
}

jhd_json_response(['ok' => true, 'data' => [
    'ref_type'      => $refType,
    'ref_id'        => $refId,
    'liked'         => $target,
    'like_count'    => jhd_like_count($refType, $refId),
    'comment_count' => jhd_comment_count($refType, $refId),
]]);
