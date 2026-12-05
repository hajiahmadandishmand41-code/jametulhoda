<?php
/**
 * Signed TUS endpoint contract tests.
 *
 * Supabase registers signed resumable uploads under /storage/v1/upload/resumable/sign.
 * Signed upload tokens are passed in the x-signature header on that dedicated route.
 * These tests use in-memory environment
 * overrides and do not contact or mutate a Supabase project.
 *
 * Reference:
 * https://supabase.com/docs/guides/storage/uploads/resumable-uploads
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/storage.php';

if (APP_ENV === 'production') {
    throw new RuntimeException('This test must not run against production.');
}

$checks = 0;
function verifyTus(bool $ok, string $label): void {
    global $checks;
    if (!$ok) throw new RuntimeException('FAILED: ' . $label);
    $checks++;
    echo "PASS $label\n";
}

 
// The CI contract runs without a project-specific override. Confirm the Free
// default is decimal 50 MB and that the lower general-file application cap
// remains in force. An explicit env override is intentionally left untouched.
$globalLimitOverride = getenv('SUPABASE_GLOBAL_FILE_SIZE_LIMIT_BYTES');
if ($globalLimitOverride === false || trim($globalLimitOverride) === '') {
    verifyTus($supabaseGlobalUploadLimit === 50_000_000, 'default Supabase Free global upload limit is 50 MB');
    verifyTus(MAX_VIDEO_SIZE === 50_000_000, 'video and generic direct uploads respect the 50 MB global cap');
    verifyTus(MAX_FILE_SIZE === 20 * 1024 * 1024, 'regular non-video files retain the lower 20 MiB application cap');
}

$original = [];
foreach (['SUPABASE_URL', 'SUPABASE_TUS_ENDPOINT', 'SUPABASE_STORAGE_BUCKET'] as $key) {
    $original[$key] = getenv($key);
}
$restore = static function () use ($original): void {
    foreach ($original as $key => $value) {
        if ($value === false) putenv($key);
        else putenv("$key=$value");
    }
};

// 1. The default uses the documented direct Storage hostname and route.
$restore();
putenv('SUPABASE_URL=https://abcdefghijklmnop.supabase.co');
putenv('SUPABASE_TUS_ENDPOINT');
$endpoint = supabaseTusEndpoint();
verifyTus($endpoint === 'https://abcdefghijklmnop.storage.supabase.co/storage/v1/upload/resumable/sign',
    'default endpoint uses signed resumable route and direct Storage hostname');
verifyTus(str_ends_with($endpoint, '/resumable/sign'), 'default endpoint uses the signed TUS route');
verifyTus(!str_contains($endpoint, '/resumable/resumable'), 'default endpoint has no duplicated path');

// 2. Configured endpoints are normalized to the signed TUS route.
$restore();
putenv('SUPABASE_URL=https://abcdefghijklmnop.supabase.co');
putenv('SUPABASE_TUS_ENDPOINT=https://abcdefghijklmnop.storage.supabase.co/storage/v1/upload/resumable');
verifyTus(supabaseTusEndpoint() === 'https://abcdefghijklmnop.storage.supabase.co/storage/v1/upload/resumable/sign',
    'configured base endpoint is normalized to signed route');

$restore();
putenv('SUPABASE_TUS_ENDPOINT=https://abcdefghijklmnop.storage.supabase.co/storage/v1/upload/resumable/sign/');
verifyTus(supabaseTusEndpoint() === 'https://abcdefghijklmnop.storage.supabase.co/storage/v1/upload/resumable/sign',
    'configured signed route is preserved');

$restore();
putenv('SUPABASE_TUS_ENDPOINT=https://example.test/custom/tus');
verifyTus(supabaseTusEndpoint() === 'https://example.test/custom/tus/sign',
    'custom endpoint is normalized to signed route');

// 2b. A self-hosted / custom-origin Supabase must still yield a usable route
// instead of throwing and aborting /admin/storage/direct before signing.
$restore();
putenv('SUPABASE_URL=http://127.0.0.1:9999');
putenv('SUPABASE_TUS_ENDPOINT');
try {
    $local = supabaseTusEndpoint();
    verifyTus($local === 'http://127.0.0.1:9999/storage/v1/upload/resumable/sign',
        'a non-supabase.co origin falls back to <origin>/storage/v1/upload/resumable/sign');
} catch (Throwable $e) {
    verifyTus(false, 'a non-supabase.co origin must not throw: ' . $e->getMessage());
}
$restore();
putenv('SUPABASE_URL=https://storage.example.test');
putenv('SUPABASE_TUS_ENDPOINT');
try {
    verifyTus(supabaseTusEndpoint() === 'https://storage.example.test/storage/v1/upload/resumable/sign',
        'a custom storage domain resolves without SUPABASE_TUS_ENDPOINT');
} catch (Throwable $e) {
    verifyTus(false, 'a custom storage domain must not throw: ' . $e->getMessage());
}

// 3. Signed tokens must be compact JWS values before they reach the browser.
$jwt = 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dBjftJeZ4CVPmB92K27uhbUJU1p1r_wW1gFWFOEjXk';
verifyTus(supabaseTokenIsCompactJws($jwt), 'a compact JWS is accepted');
verifyTus(!supabaseTokenIsCompactJws(''), 'an empty token is rejected');
verifyTus(!supabaseTokenIsCompactJws('not-a-jwt'), 'an opaque token is rejected');
verifyTus(!supabaseTokenIsCompactJws('a.b'), 'a two-segment token is rejected');
verifyTus(!supabaseTokenIsCompactJws('a.b.c.d'), 'a four-segment token is rejected');
verifyTus(!supabaseTokenIsCompactJws('a..c'), 'an empty segment is rejected');
verifyTus(!supabaseTokenIsCompactJws('a.b.c!'), 'a non-base64url character is rejected');
verifyTus(!supabaseTokenIsCompactJws('<html>error</html>'), 'an HTML error page is rejected');

// 4. Endpoint helper normalisation is deterministic and idempotent.
verifyTus(supabaseTusUploadEndpoint('https://x.test/upload/resumable') === 'https://x.test/upload/resumable/sign',
    'base endpoint is normalized to signed route');
verifyTus(supabaseTusUploadEndpoint('https://x.test/upload/resumable/sign') === 'https://x.test/upload/resumable/sign',
    'signed /sign suffix is preserved');
verifyTus(supabaseTusUploadEndpoint('  https://x.test/upload/resumable/  ') === 'https://x.test/upload/resumable/sign',
    'whitespace and trailing slash are normalised');
verifyTus(supabaseTusUploadEndpoint('') === '', 'an empty endpoint stays empty');

// 5. Direct upload classifies common media and keeps all other formats as downloads.
$pdf = storageDirectUploadDescriptor('lecture.pdf');
verifyTus($pdf['kind'] === 'pdf' && $pdf['mime'] === 'application/pdf', 'PDF uses the PDF content type');
$video = storageDirectUploadDescriptor('lecture.mp4');
verifyTus($video['kind'] === 'video' && $video['mime'] === 'video/mp4', 'MP4 uses the video content type');
$archive = storageDirectUploadDescriptor('backup.7z');
verifyTus($archive['kind'] === 'file' && $archive['mime'] === 'application/octet-stream' && $archive['extension'] === '7z', 'unknown archive formats are preserved as safe downloads');
$attachmentExtensions = ['zip','rar','7z','xls','xlsx','ppt','pptx','csv','txt','svg','html','js','bin'];
foreach ($attachmentExtensions as $extension) {
    $key = 'staging/' . str_repeat('a', 48) . '.' . $extension;
    verifyTus(storageKey($key) === $key, 'Storage key accepts safe attachment extension .' . $extension);
}
$avif = storageDirectUploadDescriptor('poster.avif');
verifyTus($avif['kind'] === 'image' && $avif['mime'] === 'image/avif', 'AVIF is classified with image/avif MIME');
$spreadsheet = storageDirectUploadDescriptor('records.xlsx');
verifyTus($spreadsheet['kind'] === 'file' && $spreadsheet['mime'] === 'application/octet-stream' && $spreadsheet['extension'] === 'xlsx', 'Office formats beyond DOCX are accepted as downloads');
foreach (['php','phtml','phar','php3','php4','php5','php7','phps','cgi'] as $extension) {
    $key = 'posts/shell.' . $extension;
    verifyTus(storageKey($key) === '', 'server-executable storage suffix .' . $extension . ' is rejected');
}
$noExtension = storageDirectUploadDescriptor('attachment');
verifyTus($noExtension['kind'] === 'file' && $noExtension['extension'] === 'bin', 'files without a safe extension are stored as .bin');
$fixture = tempnam(sys_get_temp_dir(), 'jhd-upload-test-');
if ($fixture === false) throw new RuntimeException('Cannot create generic upload fixture.');
file_put_contents($fixture, 'generic-file-bytes');
$validated = validateUpload($fixture, 'file', 'records.xlsx');
verifyTus(is_array($validated) && $validated['mime'] === 'application/octet-stream' && $validated['extension'] === 'xlsx' && $validated['size'] === 18, 'generic file validation accepts unknown formats and sets a safe MIME');
@unlink($fixture);

$restore();
echo "\n$checks resumable-upload contract checks passed\n";
