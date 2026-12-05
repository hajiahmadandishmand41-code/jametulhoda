<?php
/**
 * /admin/storage/direct — issue a short-lived Supabase Storage upload grant.
 *
 * Only authenticated administrators with a valid CSRF token may request a grant.
 * The service-role key never leaves PHP. The browser receives only a signed
 * upload token scoped to one generated staging object.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/storage.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

$fail = static function(string $message, int $status = 400): never {
    http_response_code($status);
    echo json_encode(['ok'=>false,'error'=>$message], JSON_UNESCAPED_UNICODE);
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    $fail('فقط درخواست POST پذیرفته می‌شود.', 405);
}
if (!isLoggedIn()) $fail('ابتدا وارد پنل مدیریت شوید.', 403);
// The grant endpoint is called once per file (often several in parallel). A
// token that rotated in another tab, or a session that expired while the editor
// was choosing files, must be recoverable without losing the upload.
$csrfOk = verifyCsrfToken($_POST[CSRF_TOKEN_NAME] ?? '');
if (!$csrfOk && isLoggedIn()) {
    // Same-origin JSON/XHR call by a signed-in editor: re-issue a fresh token
    // with the response and let the browser retry this file once.
    $_SESSION[CSRF_TOKEN_NAME] = bin2hex(random_bytes(32));
    http_response_code(419);
    echo json_encode([
        'ok' => false,
        'error' => 'نشست به‌روزرسانی شد؛ فایل به‌صورت خودکار دوباره ارسال می‌شود.',
        'retry' => true,
        'csrf_token' => $_SESSION[CSRF_TOKEN_NAME],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
if (!$csrfOk) $fail('برای آپلود ابتدا وارد پنل مدیریت شوید.', 403);

if (storageDriver() !== 'supabase') $fail('آپلود مستقیم نیازمند فعال‌بودن درایور Supabase است؛ فایل ارسال نشد.',409);

$action = strtolower(trim((string)($_POST['action'] ?? 'sign')));
if (!in_array($action, ['sign','finalize'], true)) $fail('عملیات نامعتبر است.');

try {
    if ($action === 'sign') {
        $name = trim((string)($_POST['name'] ?? ''));
        $size = (int)($_POST['size'] ?? 0);
        if ($name === '' || $size < 1 || mb_strlen($name) > 255) $fail('نام یا اندازهٔ فایل معتبر نیست.');

        // File type and MIME are derived on the server from the extension.
        // Unknown formats are stored as inert application/octet-stream downloads.
        $descriptor = storageDirectUploadDescriptor($name);
        $kind = (string)$descriptor['kind'];
        $mime = (string)$descriptor['mime'];
        $max = in_array($kind, ['video','file'], true) ? MAX_VIDEO_SIZE : MAX_FILE_SIZE;
        if ($size > $max) {
            $limitLabel = number_format($max / (1024 * 1024), 1, '.', '');
            $fail('حجم فایل از سقف مجاز این نوع فایل بیشتر است. حداکثر حجم فعلی ' . $limitLabel . ' MiB است.', 413);
        }
        $ext = (string)$descriptor['extension'];
        foreach ($_SESSION['direct_uploads'] ?? [] as $oldKey => $claim) {
            if (($claim['expires'] ?? 0) < time()) unset($_SESSION['direct_uploads'][$oldKey]);
        }
        if(count($_SESSION['direct_uploads'] ?? []) >= 200) $fail('تعداد فایل‌های موقت این نشست زیاد است؛ ابتدا عملیات قبلی را تکمیل کنید.',429);
        $key = 'staging/' . bin2hex(random_bytes(24)) . '.' . $ext;
        $signed = supabaseCreateSignedUpload($key);
        if (empty($signed['ok'])) $fail((string)($signed['error'] ?? 'ایجاد مجوز آپلود مستقیم انجام نشد.'), 502);

        // Keep an explicit one-day cleanup lease. Once the final form adopts the
        // object, the lease is removed; abandoned/interrupted objects are cleaned
        // by the storage GC worker.
        $public = storageUrl($key);
        getDB()->prepare("INSERT INTO pending_uploads (reference, not_before) VALUES (?, NOW()+INTERVAL '24 hours') ON CONFLICT DO NOTHING")
            ->execute([$public]);

        $_SESSION['direct_uploads'][$key] = ['name'=>$name, 'size'=>$size, 'kind'=>$kind, 'mime'=>$mime, 'expires'=>time()+7200, 'verified'=>false];
        // The bytes travel browser → Storage, so this request is done; publish
        // the claim now instead of holding the session row lock until PHP exits.
        storageSessionRelease();
        echo json_encode([
            'request_id' => basename($key),
            'mime' => $mime,
            'ok' => true,
            'path' => $key,
            'token' => (string)$signed['token'],
            // A TUS route that cannot be resolved must not reject the whole
            // file: the signed PUT below is a complete upload path on its own.
            'tus_endpoint' => (static function (): string {
                try {
                    return supabaseTusEndpoint();
                } catch (Throwable) {
                    return '';
                }
            })(),
            // Direct signed PUT fallback: when the resumable route is not
            // reachable the browser can still hand the file to Storage in one
            // request, straight from the browser to Storage — never through
            // the Vercel function, so the request-body limit cannot bite.
            'signed_url' => (string)($signed['signed_url'] ?? ''),
            'bucket' => supabaseStorageBucket(),
            'public_url' => $public,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    $key = storageKey((string)($_POST['path'] ?? ''));
    $size = (int)($_POST['size'] ?? 0);
    if ($key === '' || !str_starts_with($key, 'staging/') || $size < 1) $fail('فایل مستقیم معتبر نیست.');

    $claim = $_SESSION['direct_uploads'][$key] ?? null;
    if (!is_array($claim) || ($claim['expires'] ?? 0) < time() || (int)$claim['size'] !== $size) {
        $fail('مجوز این فایل متعلق به نشست جاری نیست یا منقضی شده است.', 403);
    }
    // Storage metadata can briefly lag a completed TUS commit. Retry only
    // not-found/transport/5xx responses; permanent auth/type errors fail fast.
    $info = supabaseStorageObjectInfoWithRetry($key);
    if (empty($info['ok'])) {
        $lookupStatus = (int)($info['status'] ?? 0);
        $message = $lookupStatus === 404
            ? 'انتقال فایل انجام شده، اما Storage هنوز آن را قابل مشاهده نکرده است. دوباره تلاش کنید؛ فایل انتخاب‌شده حفظ می‌شود.'
            : (string)($info['error'] ?? 'بررسی فایل در Storage انجام نشد.');
        $httpStatus = $lookupStatus === 404 ? 404 : ($lookupStatus === 0 ? 503 : 502);
        $fail($message, $httpStatus);
    }

    $remoteSize = (int)($info['size'] ?? 0);
    if ((string)($info['mime'] ?? '') !== (string)$claim['mime']) $fail('نوع فایل ذخیره‌شده با مجوز آپلود برابر نیست.',422);
    if ($remoteSize !== $size) $fail('حجم فایل ذخیره‌شده با فایل اصلی برابر نیست.', 422);

    if (!storageUrlIsPublic(storageUrl($key))) $fail('فایل ذخیره شده، اما دسترسی عمومی آن تأیید نشد؛ نیاز به بررسی مجدد دارد.', 422);
    $_SESSION['direct_uploads'][$key]['verified'] = true;
    echo json_encode(['state'=>'uploaded','ok'=>true,'path'=>$key,'size'=>$remoteSize], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    error_log('direct storage endpoint failed: ' . get_class($e));
    $fail('خطای غیرمنتظره در Storage مستقیم.', 500);
}
?>