<?php
/**
 * Privacy-minimal public browser visit collector.
 * Stores a random browser ID as a SHA-256 hash, never the raw token, IP or user-agent.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
header('Vary: Cookie');

$respond = static function (int $status, array $payload): never {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
    header('Allow: POST');
    $respond(405, ['ok' => false]);
}
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 2048) {
    $respond(413, ['ok' => false]);
}
$origin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
if ($origin !== '') {
    $originHost = strtolower((string)parse_url($origin, PHP_URL_HOST));
    $requestHost = strtolower((string)parse_url('http://' . (string)($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST));
    if ($originHost === '' || $requestHost === '' || !hash_equals($requestHost, $originHost)) {
        $respond(403, ['ok' => false]);
    }
}
if (strtolower((string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '')) === 'cross-site') {
    $respond(403, ['ok' => false]);
}

$path = $_POST['path'] ?? '';
if (!is_string($path) || $path === '' || $path[0] !== '/'
    || str_starts_with($path, '//') || str_contains($path, chr(92))
    || preg_match('~[\x00-\x1F\x7F?#]~u', $path) === 1) {
    $respond(400, ['ok' => false]);
}
$path = mb_substr($path, 0, 255, 'UTF-8');

$cookieName = 'jhd_vid';
$visitorToken = $_COOKIE[$cookieName] ?? '';
if (!is_string($visitorToken) || preg_match('/^[a-f0-9]{64}$/D', $visitorToken) !== 1) {
    try {
        $visitorToken = bin2hex(random_bytes(32));
    } catch (Throwable) {
        $respond(500, ['ok' => false]);
    }
    $cookiePath = defined('BASE_PATH') && BASE_PATH !== '' ? BASE_PATH . '/' : '/';
    setcookie($cookieName, $visitorToken, [
        'expires' => time() + 365 * 24 * 3600,
        'path' => $cookiePath,
        'secure' => sessionCookieSecure(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

try {
    $user = jhd_session_user();
    $userId = is_array($user) && (int)($user['id'] ?? 0) > 0 ? (int)$user['id'] : null;
    $visitorHash = hash('sha256', $visitorToken);
    $db = getDB();

    $sql = match (databaseDriver()) {
        'mysql' => "INSERT INTO site_visitors (visitor_hash,user_id,first_seen,last_seen,visit_count,last_path)
            VALUES (?, ?, NOW(), NOW(), 1, ?)
            ON DUPLICATE KEY UPDATE
              user_id=COALESCE(VALUES(user_id),user_id),
              last_seen=NOW(),
              visit_count=site_visitors.visit_count+1,
              last_path=VALUES(last_path)",
        'sqlite' => "INSERT INTO site_visitors (visitor_hash,user_id,first_seen,last_seen,visit_count,last_path)
            VALUES (?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, 1, ?)
            ON CONFLICT(visitor_hash) DO UPDATE SET
              user_id=COALESCE(excluded.user_id,site_visitors.user_id),
              last_seen=CURRENT_TIMESTAMP,
              visit_count=site_visitors.visit_count+1,
              last_path=excluded.last_path",
        default => "INSERT INTO public.site_visitors (visitor_hash,user_id,first_seen,last_seen,visit_count,last_path)
            VALUES (?, ?, NOW(), NOW(), 1, ?)
            ON CONFLICT(visitor_hash) DO UPDATE SET
              user_id=COALESCE(EXCLUDED.user_id,site_visitors.user_id),
              last_seen=NOW(),
              visit_count=site_visitors.visit_count+1,
              last_path=EXCLUDED.last_path",
    };
    $db->prepare($sql)->execute([$visitorHash, $userId, $path]);
    $respond(200, ['ok' => true]);
} catch (Throwable $e) {
    error_log('Visitor tracking failed: ' . get_class($e));
    $respond(503, ['ok' => false]);
}
