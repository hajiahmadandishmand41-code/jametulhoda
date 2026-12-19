<?php
require_once __DIR__ . '/../config/database.php';

/** Request-local tracking; standalone media-library uploads deliberately do not opt in. */
function &contentUploadScope(): array {
    static $scope = ['active'=>false, 'completed'=>[]];
    return $scope;
}
/**
 * Upload-time journal connection. It stays separate (autocommit) so a later
 * content rollback cannot erase the cleanup intent recorded during upload.
 * The shutdown-time journal UPDATE below deliberately reuses getDB(): at
 * request end the app connection may still hold open cursors (e.g. an
 * INSERT ... RETURNING awaiting close) that keep the database locked, and a
 * second connection writing then would block on that lock. Uploads always
 * run before any content write, so the upload-time journal INSERT here is
 * never contended.
 */
function uploadJournalDB(): PDO {
    try {
        $main = getDB();
        if ($main->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' && $main->inTransaction()) {
            return $main;
        }
    } catch (Throwable) {}
    static $db;
    return $db ??= newDatabaseConnection();
}
function beginContentUploadScope(): void {
    $scope =& contentUploadScope();
    if ($scope['active']) return;
    $scope['active'] = true;
    register_shutdown_function(function(): void {
        $scope =& contentUploadScope();
        if (!$scope['completed']) return;
        try {
            // An unfinished transaction cannot be a successful save at request end.
            if (getDB()->inTransaction()) getDB()->rollBack();
            // Same-connection journal write (see uploadJournalDB note): a
            // second connection could block forever on locks held by still-
            // open request cursors. The rollback above already released any
            // transaction lock, so this UPDATE commits standalone.
            $ready = getDB()->prepare('UPDATE pending_uploads SET not_before=NOW() WHERE reference=?');
            foreach ($scope['completed'] as $url) $ready->execute([$url]);
            require_once __DIR__.'/content-delete.php';
            processStorageDeletions();
        } catch (Throwable $e) {
            error_log('New upload cleanup queued for retry with bin/storage-gc.php.');
        }
    });
}

/** Only generated keys/legacy upload references from our own origin can be deleted. */
function storageKey(string $value): string {
    $root = dirname(__DIR__) . '/';
    if (str_starts_with($value, $root)) $value = substr($value, strlen($root));
    if (str_starts_with($value, UPLOAD_DIR)) $value = 'uploads/' . substr($value, strlen(UPLOAD_DIR));
    $supabasePublicBase = supabaseStoragePublicBaseUrl();
    if ($supabasePublicBase !== '' && str_starts_with($value, $supabasePublicBase . '/')) {
        $value = substr($value, strlen($supabasePublicBase) + 1);
        $value = explode('?', $value, 2)[0];
        $value = explode('#', $value, 2)[0];
    } elseif (str_starts_with($value, UPLOAD_BASE_URL . '/')) {
        $value = substr($value, strlen(UPLOAD_BASE_URL) + 1);
    }
    elseif (str_starts_with($value, BASE_PATH . '/uploads/')) $value = substr($value, strlen(BASE_PATH . '/uploads/'));
    elseif (str_starts_with($value, '/uploads/')) $value = substr($value, 9);
    elseif (str_starts_with($value, 'uploads/')) $value = substr($value, 8);
    // Legacy folder names (audio/video) stay valid: files uploaded before the
    // rename to audios/videos must keep resolving.
    // Current content uses a deterministic entity directory, for example
    // `articles/article-42/…` or `lessons/collection-3/volume-1/lesson-9/…`.
    // Legacy single-directory uploads remain readable.  Do not weaken this
    // allowlist: it is the boundary that prevents a database value from being
    // turned into an arbitrary local/S3 key.
    $folders = ['staging','posts','reports','articles','research','lessons','books','book-covers','topics','site','media','images','documents','avatars','banners',

                'audio','video','audios','videos',
                UPLOAD_IMAGES,UPLOAD_AUDIO,UPLOAD_VIDEO,UPLOAD_DOCUMENTS];
    if (!in_array(explode('/', $value)[0], $folders, true)) return '';
    if (!preg_match('~^(?:[a-zA-Z0-9_-]+/)+[a-zA-Z0-9_-]+\.[a-z0-9]{1,16}$~Di', $value) || str_contains($value, '..')) return '';
    // Never allow PHP-capable extensions into public or legacy storage paths.
    $extension = strtolower((string)pathinfo($value, PATHINFO_EXTENSION));
    if (in_array($extension, ['php','phtml','phar','php3','php4','php5','php7','phps','cgi'], true)) return '';
    return $value;
}

/**
 * Return the one safe, deterministic media folder for a concrete content row.
 * IDs (rather than mutable titles/slugs or course membership) keep media URLs
 * stable after an editor changes a title or moves a lesson between volumes.
 */
function contentStorageFolder(string $entity, int $id, array $context = []): string {
    if ($id < 1) throw new InvalidArgumentException('A persisted content id is required for storage.');
    $root = match ($entity) {
        'report' => 'reports',
        'article' => 'articles',
        'research' => 'research',
        'book' => 'books',
        'topic' => 'topics',
        'banner' => 'banners',
        'avatar' => 'avatars',
        'lesson' => 'lessons',
        default => 'posts',
    };
    if ($entity === 'lesson_collection') {
        return 'lessons/collection-' . $id;
    }
    if ($entity === 'lesson') {
        $collId = (int)($context['collection_id'] ?? 0);
        if ($collId > 0) {
            return 'lessons/collection-' . $collId . '/lesson-' . $id;
        }
        return 'lessons/lesson-' . $id;
    }
    if ($entity === 'book') {
        $catId = (int)($context['category_id'] ?? $context['topic_id'] ?? 0);
        if ($catId > 0) {
            return 'books/category-' . $catId . '/book-' . $id;
        }
        return 'books/book-' . $id;
    }
    $prefix = match ($entity) {
        'report' => 'report-',
        'article' => 'article-',
        'research' => 'research-',
        'topic' => 'topic-',
        'banner' => 'banner-',
        'avatar' => 'user-',
        default => 'post-',
    };
    return $root . '/' . $prefix . $id;
}

/** Validate a folder assembled by the application before writing a file. */
function storageFolderIsAllowed(string $folder): bool {
    if (!preg_match('~^(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+$~D', $folder) || str_contains($folder, '..')) return false;
    $root = explode('/', $folder)[0] ?? '';
    return in_array($root, ['staging','posts','reports','articles','research','lessons','books','book-covers','topics','site','media','images','documents','avatars','banners','audio','video','audios','videos'], true);
}

function supabaseStoragePublicBaseUrl(): string {
    $url = rtrim(trim(env_value('SUPABASE_URL')), '/');
    $bucket = trim(env_value('SUPABASE_STORAGE_BUCKET', 'site-media'));
    if ($url === '' || $bucket === '' || !filter_var($url, FILTER_VALIDATE_URL)) return '';
    return $url . '/storage/v1/object/public/' . rawurlencode($bucket);
}

function supabaseStorageApiBase(): string {
    $url = rtrim(trim(env_value('SUPABASE_URL')), '/');
    if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) return '';
    return $url . '/storage/v1';
}

function supabaseStorageBucket(): string {
    return trim(env_value('SUPABASE_STORAGE_BUCKET', 'site-media'));
}

/**
 * Normalise the configured Supabase TUS endpoint.
 *
 * Supabase's documented resumable endpoint is /storage/v1/upload/resumable.
 * A signed upload token is sent separately in the x-signature header; it does
 * NOT change the endpoint path to /sign. Keeping /sign here lets POST create
 * a session and HEAD inspect it, but PATCH is not the documented signed-TUS
 * route and the browser transfer never completes.
 */
function supabaseTusUploadEndpoint(string $endpoint): string {
    $endpoint = rtrim(trim($endpoint), '/');
    if ($endpoint === '') return '';
    // Signed upload tokens are authorized on Supabase's dedicated TUS
    // route. The unsigned /upload/resumable route expects a user JWT and
    // rejects x-signature-only requests.
    if (str_ends_with($endpoint, '/sign')) return $endpoint;
    return $endpoint . '/sign';
}

/**
 * Is the value a compact JWS (header.payload.signature, base64url)?
 *
 * The signed upload token is a JWT. If the Storage API ever answers with
 * something else — an opaque token, an HTML error page, a truncated value — the
 * browser would send it as `x-signature` and Storage would answer with the
 * useless "Invalid Compact JWS". Validating the shape here turns that opaque
 * 403 into an actionable server-side error.
 */
function supabaseTokenIsCompactJws(string $token): bool {
    $token = trim($token);
    if ($token === '') return false;
    $parts = explode('.', $token);
    if (count($parts) !== 3) return false;
    foreach ($parts as $part) {
        if ($part === '' || preg_match('/^[A-Za-z0-9_-]+$/', $part) !== 1) return false;
    }
    return true;
}

function supabaseTusEndpoint(): string {
    $configured = rtrim(trim(env_value('SUPABASE_TUS_ENDPOINT')), '/');
    if ($configured !== '') return supabaseTusUploadEndpoint($configured);
    $api = supabaseStorageApiBase();
    if ($api === '') return '';
    $host = (string)parse_url($api, PHP_URL_HOST);
    if (preg_match('/^([A-Za-z0-9-]+)\\.supabase\\.co$/i', $host, $m)) {
        return supabaseTusUploadEndpoint('https://' . $m[1] . '.storage.supabase.co/storage/v1/upload/resumable');
    }
    /*
     * A self-hosted Supabase (or a project served through its own domain, e.g.
     * a custom API domain or a local storage simulator) keeps the same REST
     * origin for the resumable route: <origin>/storage/v1/upload/resumable.
     * Returning that instead of throwing keeps the *whole* upload flow alive —
     * previously this exception escaped /admin/storage/direct and was reported
     * to the editor as the opaque «خطای غیرمنتظره در Storage مستقیم», even
     * though signing, the signed PUT and finalize were all reachable.
     */
    return supabaseTusUploadEndpoint($api . '/upload/resumable');
}

/** Authenticated server-to-Supabase Storage REST request; the service key never reaches the browser. */
function supabaseStorageRequest(string $method, string $path, array $headers = [], ?string $body = null): array {
    $base = supabaseStorageApiBase();
    $serviceKey = trim(env_value('SUPABASE_SERVICE_ROLE_KEY'));
    if ($base === '' || $serviceKey === '') return [0, '', 'Supabase Storage credentials are not configured.'];
    $url = $base . '/' . ltrim($path, '/');
    $ch = curl_init($url);
    $http = ['apikey: ' . $serviceKey, 'Authorization: Bearer ' . $serviceKey];
    foreach ($headers as $k => $v) $http[] = $k . ': ' . $v;
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $http,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $response = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    return [$status, $response === false ? '' : (string)$response, $error];
}

function supabaseStoragePath(string $key): string {
    $safe = storageKey($key);
    if ($safe === '') throw new InvalidArgumentException('Invalid Supabase storage key.');
    return rawurlencode(supabaseStorageBucket()) . '/' . implode('/', array_map('rawurlencode', explode('/', $safe)));
}

function supabaseCreateSignedUpload(string $key): array {
    $safe = storageKey($key);
    if ($safe === '' || !str_starts_with($safe, 'staging/')) return ['ok'=>false,'error'=>'Invalid staging key.'];
    [$status, $body, $error] = supabaseStorageRequest(
        'POST',
        'object/upload/sign/' . rawurlencode(supabaseStorageBucket()) . '/' . implode('/', array_map('rawurlencode', explode('/', $safe))),
        ['Content-Type'=>'application/json'],
        json_encode(['upsert'=>false], JSON_UNESCAPED_SLASHES)
    );
    if ($status < 200 || $status >= 300) {
        $hint = '';
        // A malformed service key is the usual cause: the Storage API parses
        // the bearer credential as a JWT and rejects it with "Invalid Compact
        // JWS" before it ever looks at the request.
        if (in_array($status, [400, 401, 403], true)) {
            $hint = ' Possibly SUPABASE_SERVICE_ROLE_KEY is malformed or does not match the project.';
        }
        return ['ok'=>false,'error'=>'Supabase signed upload failed (HTTP '.$status.').'.($error!==''?' '.$error:'').$hint];
    }
    $data = json_decode($body, true);
    $signed = is_array($data) ? (string)($data['signedURL'] ?? $data['signedUrl'] ?? $data['signed_url'] ?? $data['url'] ?? '') : '';
    $token = is_array($data) ? (string)($data['token'] ?? '') : '';
    if ($token === '' && $signed !== '') {
        // The raw Storage REST answer carries the token inside the signed URL's
        // query string; the SDK normalises it into a separate `token` field.
        $query = (string)parse_url($signed, PHP_URL_QUERY);
        parse_str($query, $params);
        $token = (string)($params['token'] ?? '');
        if ($token !== '') $token = rawurldecode($token);
    }
    if ($token === '') return ['ok'=>false,'error'=>'Supabase did not return a signed upload token.'];
    // Handing a non-JWT to the browser would only reproduce the opaque
    // "403 Invalid Compact JWS" on the Storage side. Refuse it here, where the
    // cause is still known.
    if (!supabaseTokenIsCompactJws($token)) {
        return ['ok'=>false,'error'=>'Supabase returned a signed upload token in an unexpected format; the Storage API response could not be used for a resumable upload.'];
    }
    $signed = supabaseSignedUploadUrl($signed);
    if ($signed === '') return ['ok'=>false,'error'=>'Unexpected signed upload origin.'];
    return ['ok'=>true,'token'=>$token,'signed_url'=>$signed];
}

/** Resolve only signed upload URLs from this configured Storage origin. */
function supabaseSignedUploadUrl(string $signed): string {
    if (str_starts_with($signed, '/object/')) $signed = supabaseStorageApiBase() . $signed;
    elseif (str_starts_with($signed, '/storage/v1/')) $signed = rtrim(trim(env_value('SUPABASE_URL')), '/') . $signed;
    $expected = supabaseStorageApiBase() . '/object/upload/sign/';
    return str_starts_with($signed, $expected) ? $signed : '';
}

/**
 * Translate a Storage HTTP failure into the action the operator must take.
 * Supabase reports quota exhaustion, a full bucket, an oversized object and a
 * paused project with different codes; without this the editor only sees
 * «آپلود انجام نشد» and nobody knows which limit was hit.
 */
function storageHttpFailureHint(int $status, string $body): string {
    $lower = strtolower($body);
    if ($status === 413 || str_contains($lower, 'maximum allowed size') || str_contains($lower, 'too large')) {
        return 'حجم فایل از سقف مجاز Storage بیشتر است؛ اندازه را کاهش دهید یا سقف پروژه را افزایش دهید.';
    }
    if (str_contains($lower, 'quota') || str_contains($lower, 'exceeded') || str_contains($lower, 'storage limit')) {
        return 'سهمیهٔ فضای Storage پر شده است؛ در داشبورد Supabase سهمیهٔ پروژه را بررسی کنید.';
    }
    if ($status === 401 || $status === 403) {
        return 'کلید دسترسی Storage پذیرفته نشد؛ SUPABASE_SERVICE_ROLE_KEY و سیاست‌های bucket را بررسی کنید.';
    }
    if ($status === 402) {
        return 'پروژهٔ Supabase در وضعیت محدود/نیازمند پرداخت است؛ وضعیت پروژه را بررسی کنید.';
    }
    if ($status === 404) {
        return 'bucket یا مسیر Storage پیدا نشد؛ نام SUPABASE_STORAGE_BUCKET را بررسی کنید.';
    }
    if ($status >= 500) {
        return 'Storage موقتاً در دسترس نیست؛ کمی بعد دوباره تلاش کنید. اگر ادامه داشت وضعیت پروژهٔ Supabase را بررسی کنید.';
    }
    return '';
}

function supabaseStorageUploadObject(string $key, string $filePath, string $mime): bool {
    $safe = storageKey($key);
    if ($safe === '' || !is_file($filePath)) return false;
    // Never hold the session row lock while a file body is sent to Storage.
    storageSessionRelease();
    $payload = @file_get_contents($filePath);
    if ($payload === false) return false;
    $path = 'object/' . rawurlencode(supabaseStorageBucket()) . '/' . implode('/', array_map('rawurlencode', explode('/', $safe)));
    $status = 0;
    $error = '';
    $body = '';
    // A server-side upload of a small/medium file is one request; a transient
    // 5xx, a timeout or a dropped connection must not destroy the editor's work.
    // Retry only transport and 5xx failures: 4xx answers (auth, size, MIME) are
    // permanent and would fail again the same way.
    foreach ([0, 300000, 900000] as $delay) {
        if ($delay > 0) usleep($delay);
        [$status, $body, $error] = supabaseStorageRequest(
            'POST',
            $path,
            ['Content-Type'=>$mime, 'x-upsert'=>'false', 'Cache-Control'=>'public, max-age=31536000, immutable'],
            $payload
        );
        if ($status >= 200 && $status < 300) break;
        if ($status > 0 && $status < 500) break;
    }
    if ($status < 200 || $status >= 300) {
        $reason = 'HTTP ' . $status . ($error !== '' ? ' ' . $error : '');
        $advice = storageHttpFailureHint($status, (string)$body);
        if ($advice !== '') $reason .= ' — ' . $advice;
        $detail = trim(mb_substr((string)$body, 0, 300));
        if ($detail !== '') $reason .= ' — ' . $detail;
        error_log('Supabase Storage upload failed for ' . $safe . ': ' . $reason);
        // Surface the real cause on /admin/diagnostics and in the editor message.
        $log =& storageFailureLog();
        $log[] = 'آپلود فایل به Storage انجام نشد (' . $reason . ')';
        return false;
    }
    // Storage metadata can lag a successful PUT; reuse the bounded retry the
    // direct-upload finalize endpoint already uses instead of a single read.
    $info = supabaseStorageObjectInfoWithRetry($safe);
    return !empty($info['ok']) && (int)$info['size'] === filesize($filePath);
}

function supabaseStorageDeleteObject(string $key): bool {
    $safe = storageKey($key);
    if ($safe === '') return false;
    [$status] = supabaseStorageRequest(
        'DELETE',
        'object/' . rawurlencode(supabaseStorageBucket()) . '/' . implode('/', array_map('rawurlencode', explode('/', $safe)))
    );
    return $status === 200 || $status === 204;
}

function supabaseStorageObjectInfo(string $key): array {
    $safe = storageKey($key);
    if ($safe === '') return ['ok'=>false,'status'=>400,'error'=>'Invalid key.'];
    [$status, $body, $error] = supabaseStorageRequest(
        'GET',
        'object/info/' . rawurlencode(supabaseStorageBucket()) . '/' . implode('/', array_map('rawurlencode', explode('/', $safe)))
    );
    if ($status !== 200) return ['ok'=>false,'status'=>$status,'error'=>'Supabase object lookup failed (HTTP '.$status.').'.($error!==''?' '.$error:'')];
    $data = json_decode($body, true);
    if (!is_array($data)) return ['ok'=>false,'status'=>200,'error'=>'Invalid Supabase object metadata.'];
    $info = supabaseNormalizeObjectInfo($data);
    $info['status'] = 200;
    return $info;
}

/**
 * Retry only transient object-visibility and transport failures after a signed
 * upload. Storage metadata and CDN propagation frequently need a few seconds,
 * so the budget is generous enough that a slow answer is not reported to the
 * editor as "your file was not stored".
 */
function supabaseStorageObjectInfoWithRetry(string $key, ?callable $sleep = null, ?callable $lookup = null): array {
    $lookup ??= static fn(string $objectKey): array => supabaseStorageObjectInfo($objectKey);
    $delays = [0, 250000, 600000, 1000000, 1500000, 2000000, 2500000];
    $last = ['ok'=>false,'status'=>0,'error'=>'Supabase object lookup did not complete.'];
    foreach ($delays as $delay) {
        if ($delay > 0) {
            if ($sleep !== null) $sleep($delay);
            else usleep($delay);
        }
        $last = $lookup($key);
        if (!empty($last['ok'])) return $last;
        $status = (int)($last['status'] ?? 0);
        if (!in_array($status, [0, 404, 500, 502, 503, 504], true)) return $last;
    }
    return $last;
}

/** REST uses snake_case; the JS SDK's info() camelizes it for its callers. */
function supabaseNormalizeObjectInfo(array $data): array {
    $size = (int)($data['size'] ?? $data['metadata']['size'] ?? 0);
    $mime = (string)($data['content_type'] ?? $data['contentType'] ?? $data['mimetype'] ?? $data['metadata']['mimetype'] ?? '');
    if ($size < 1 || $mime === '') return ['ok'=>false,'error'=>'Incomplete Supabase object metadata.'];
    return ['ok'=>true,'size'=>$size,'mime'=>$mime];
}

function supabaseStorageMoveObject(string $sourceKey, string $destinationKey): bool {
    $source = storageKey($sourceKey); $destination = storageKey($destinationKey);
    if ($source === '' || $destination === '') return false;
    // A retried request after a lost response sees the destination already in
    // place; a previous run may also have moved it. Either way the bytes are
    // exactly where the caller wants them.
    $destinationExists = static function () use ($destination): bool {
        $info = supabaseStorageObjectInfo($destination);
        return !empty($info['ok']);
    };
    foreach ([0, 400000, 1200000] as $delay) {
        if ($delay > 0) usleep($delay);
        [$status, $body] = supabaseStorageRequest(
            'POST',
            'object/move',
            ['Content-Type'=>'application/json'],
            json_encode([
                'bucketId'=>supabaseStorageBucket(),
                'sourceKey'=>$source,
                'destinationKey'=>$destination,
            ], JSON_UNESCAPED_SLASHES)
        );
        if ($status >= 200 && $status < 300 && $body !== '') return true;
        if ($status >= 200 && $status < 300 && $destinationExists()) return true;
        // 404/409 on a retry means "source gone / destination present": the move
        // already happened, so never report a successful transfer as a failure.
        if (in_array($status, [404, 409], true) && $destinationExists()) return true;
        if ($status > 0 && $status < 500 && $status !== 409) return false;
    }
    return $destinationExists();
}

function adoptDirectUpload(string $stagingReference, string $kind, string $folder, string $originalName = ''): string {
    $staging = storageKey($stagingReference);
    if ($staging === '' || !str_starts_with($staging, 'staging/') || !in_array($kind, ['image','audio','video','pdf','word','file'], true)) return '';
    if (!storageFolderIsAllowed($folder)) return '';
    $claim = $_SESSION['direct_uploads'][$staging] ?? null;
    if (!is_array($claim)) return storeDiagnostic('ادعای آپلود مستقیم برای فایل «' . $staging . '» در این نشست پیدا نشد؛ فایل را دوباره بارگذاری کنید.');
    if (($claim['expires'] ?? 0) < time()) return storeDiagnostic('مهلت آپلود مستقیم این فایل به پایان رسیده؛ فایل را دوباره بارگذاری کنید.');
    if (empty($claim['verified'])) return storeDiagnostic('انتقال فایل به Storage هنوز تأیید نشده بود؛ فایل را دوباره بارگذاری کنید.');
    if (($claim['kind'] ?? '') !== $kind) return storeDiagnostic('نوع فایل تأییدشده با فیلد پیوست سازگار نیست.');
    // Retrying an adoption within the same session reuses the verified object.
    if (!empty($claim['adopted'])) {
        $existing = (string)$claim['adopted'];
        $info = supabaseStorageObjectInfo($existing);
        if (empty($info['ok'])) return storeDiagnostic('فایل تأییدشدهٔ قبلی در Storage خوانده نشد.');
        if ((int)$info['size'] !== (int)$claim['size']) return storeDiagnostic('حجم فایل تأییدشده با فایل اصلی برابر نیست.');
        $existingUrl = storageUrl($existing);
        $displayName = $originalName !== '' ? $originalName : (string)($claim['name'] ?? basename($existing));
        return $kind === 'file' ? storageDownloadUrl($existing, $displayName) : $existingUrl;
    }
    // A pure ownership/refusal path must never explode: when the journal cannot
    // be read, refuse with a reason instead of leaking a database exception out
    // of a content save (and instead of pretending the claim is valid).
    try {
        $pending = getDB()->prepare('SELECT 1 FROM pending_uploads WHERE reference=? LIMIT 1');
        $pending->execute([storageUrl($staging)]);
        $pendingExists = (bool)$pending->fetchColumn(); $pending->closeCursor();
    } catch (Throwable $e) {
        return storeDiagnostic('خواندن صف آپلود (pending_uploads) انجام نشد: ' . $e->getMessage());
    }
    if (!$pendingExists) return storeDiagnostic('مسیر فایل در صف آپلود (pending_uploads) ثبت نشده است.');

    // The remaining work is several Storage round-trips (info, move, verify,
    // public HEAD). Publish the session snapshot first so the same browser's
    // parallel uploads and page requests are not queued behind this row lock.
    storageSessionRelease();
    $info = supabaseStorageObjectInfo($staging);
    if (empty($info['ok'])) return storeDiagnostic('فایل آپلودشده در Storage پیدا نشد؛ انتقال ناتمام مانده است.');
    if ((int)$info['size'] !== (int)$claim['size']) return storeDiagnostic('حجم فایل در Storage با حجم اصلی برابر نیست؛ انتقال ناتمام مانده است.');

    $descriptor = storageDirectUploadDescriptor($staging);
    if (($descriptor['kind'] ?? '') !== $kind) return storeDiagnostic('پسوند فایل با نوع اعلام‌شده سازگار نیست.');
    $ext = (string)$descriptor['extension'];
    $mime = (string)($info['mime'] ?? '');
    if ($kind === 'file') {
        // Unknown formats must remain inert downloads, never browser-rendered HTML/SVG.
        if ($mime !== 'application/octet-stream') return storeDiagnostic('نوع فایل ناشناخته به‌صورت فایل امن پذیرفته نمی‌شود (mime: ' . $mime . ').');
    } else {
        $mimeAllowed = [
            'image'=>['image/jpeg','image/png','image/gif','image/webp','image/avif'],
            'audio'=>['audio/mpeg','audio/ogg','audio/wav','audio/x-wav','audio/mp4','audio/x-m4a'],
            'video'=>['video/mp4','video/webm','video/ogg','video/quicktime','video/x-matroska'],
            'pdf'=>['application/pdf'],
            'word'=>['application/msword','application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        ];
        if ($mime === '' || !in_array($mime, $mimeAllowed[$kind], true)) {
            return storeDiagnostic('نوع MIME فایل (' . ($mime === '' ? 'نامشخص' : $mime) . ') برای این نوع پیوست مجاز نیست.');
        }
    }

    $finalKey = $folder . '/' . bin2hex(random_bytes(20)) . '.' . $ext;
    $url = storageUrl($finalKey);
    $displayName = $originalName !== '' ? $originalName : (string)($claim['name'] ?? basename($staging));
    $storedUrl = $kind === 'file' ? storageDownloadUrl($finalKey, $displayName) : $url;
    // Durable write-ahead lease survives a content transaction rollback/crash.
    // Never move bytes first and discover afterwards that journalling failed.
    try {
        uploadJournalDB()->prepare("INSERT INTO pending_uploads (reference,not_before) VALUES (?,NOW()+INTERVAL '24 hours') ON CONFLICT DO NOTHING")->execute([$url]);
    } catch (Throwable $e) { return storeDiagnostic('ثبت مسیر نهایی در پایگاه داده انجام نشد: ' . $e->getMessage()); }
    if (!supabaseStorageMoveObject($staging, $finalKey)) return storeDiagnostic('انتقال فایل به پوشهٔ نهایی در Storage انجام نشد.');
    $destination = supabaseStorageObjectInfo($finalKey);
    if (empty($destination['ok'])) return storeDiagnostic('فایل پس از انتقال به پوشهٔ نهایی در Storage دیده نشد.');
    if ((int)$destination['size'] !== (int)$claim['size']) return storeDiagnostic('حجم فایل پس از انتقال با حجم اصلی برابر نیست.');
    if (!storageUrlIsPublic($url)) return storeDiagnostic('نشانی عمومی فایل ساخته نشد (UPLOAD_BASE_URL را بررسی کنید).');
    try {
        getDB()->prepare('INSERT INTO stored_files (file_key,url,mime,size) VALUES (?,?,?,?)')->execute([$finalKey,$storedUrl,$mime,(int)$info['size']]);
        getDB()->prepare('DELETE FROM pending_uploads WHERE reference=?')->execute([storageUrl($staging)]);
        $scope =& contentUploadScope();
        if ($scope['active']) $scope['completed'][] = $url;
        if (!$scope['active']) getDB()->prepare('DELETE FROM pending_uploads WHERE reference=?')->execute([$url]);
        $_SESSION['direct_uploads'][$staging]['adopted'] = $finalKey;
        return $storedUrl;
    } catch (Throwable $e) {
        // The final object is now unreferenced; queue it for the ordinary storage GC.
        try { getDB()->prepare('INSERT INTO storage_deletions (reference) VALUES (?) ON CONFLICT DO NOTHING')->execute([$url]); } catch (Throwable) {}
        return storeDiagnostic('ثبت متادیتای فایل در پایگاه داده انجام نشد: ' . $e->getMessage());
    }
}

function jhdDirectUploadPaths(string $field): array {
    $all = $_POST['jhd_direct'] ?? [];
    $values = is_array($all) ? ($all[$field] ?? []) : [];
    if (!is_array($values)) $values = [$values];
    $out = [];
    foreach ($values as $value) {
        if (!is_string($value)) continue;
        $key = storageKey($value);
        if ($key !== '' && str_starts_with($key, 'staging/')) $out[] = $key;
    }
    return array_values(array_unique($out));
}

function jhdDirectUploadPath(string $field): string {
    return jhdDirectUploadPaths($field)[0] ?? '';
}

function jhdAdoptDirectField(string $field, string $kind, string $entity, int $id, array $context = []): string {
    $path = jhdDirectUploadPath($field);
    if ($path === '') return '';
    return adoptDirectUpload($path, $kind, contentStorageFolder($entity, $id, $context), $field);
}

function storageUrl(string $key): string {
    $safe = storageKey($key);
    if (!$safe || $key !== $safe) throw new InvalidArgumentException('Invalid storage key');
    if (storageDriver() === 'supabase') {
        return supabaseStoragePublicBaseUrl() . '/' . implode('/', array_map('rawurlencode', explode('/', $safe)));
    }
    return UPLOAD_BASE_URL . '/' . implode('/', array_map('rawurlencode', explode('/', $safe)));
}

/** Force generic binary attachments to download instead of render inline. */
function storageDownloadUrl(string $key, string $filename = ''): string {
    $url = storageUrl($key);
    if (storageDriver() !== 'supabase') return $url;
    // Never allow a client-supplied name to introduce a path or header controls.
    $filename = str_replace(["\\", "/", "\0"], ['_', '_', ''], $filename);
    $filename = basename(trim($filename));
    $filename = preg_replace('/[\x00-\x1F\x7F"]/', '', $filename) ?? '';
    if ($filename === '') $filename = basename($key);
    return $url . '?download=' . rawurlencode($filename);
}
/**
 * The persistent storage backend that is actually usable in this deployment.
 *
 * `local` is only durable on a classic host (InfinityFree, a VPS with Apache).
 * On Vercel the filesystem is read-only apart from an ephemeral `/tmp`, so a
 * local write would vanish with the function instance; when a usable Vercel
 * Blob store is connected the blob backend is selected automatically,
 * otherwise the caller gets an explicit "no persistent storage" failure
 * instead of a file that silently disappears.
 */
function storageDriver(): string {
    $configured = strtolower(trim(env_value('UPLOAD_STORAGE', 'local')));
    if (in_array($configured, ['supabase','s3','vercel-blob','blob'], true)) {
        return $configured === 'blob' ? 'vercel-blob' : $configured;
    }
    if (env_value('VERCEL') !== '') {
        if (strtolower(trim(env_value('APP_ENV'))) === 'production' || trim(env_value('SUPABASE_URL')) !== '') {
            if (trim(env_value('SUPABASE_URL')) !== '' && trim(env_value('SUPABASE_SERVICE_ROLE_KEY')) !== '') return 'supabase';
        }
        // Never report local storage on Vercel: the filesystem is ephemeral and
        // a local-looking status hides a missing platform credential.
        return blobIsUsable() ? 'vercel-blob' : 'vercel-unconfigured';
    }
    return 'local';
}

/**
 * Credentials Vercel injects when a Blob store is connected to the project.
 *
 * Two shapes exist and both must keep working:
 *   • `BLOB_READ_WRITE_TOKEN` — the long-lived static token. Its own value
 *     carries the store id (`vercel_blob_rw_<storeId>_<secret>`).
 *   • `VERCEL_OIDC_TOKEN` + `BLOB_STORE_ID` — the short-lived OIDC token that
 *     current Vercel projects get by default. Sending the store id header is
 *     mandatory with this shape, so a token alone is not enough.
 *
 * Never log or render the returned token; only the store id (an identifier)
 * and the credential kind may be displayed to an administrator.
 */
function blobCredentials(): array {
    // `BLOB_STORE_ID` may be written as `store_<id>` or as the bare id; the API
    // header always expects the bare form (the SDK normalises the same way).
    $storeId = preg_replace('~^store_~', '', trim(env_value('BLOB_STORE_ID')));
    $token   = trim(env_value('BLOB_READ_WRITE_TOKEN'));
    if ($token !== '') {
        if ($storeId === '' && preg_match('~^vercel_blob_rw_([A-Za-z0-9_-]+)_~', $token, $match) === 1) {
            $storeId = $match[1];
        }
        return ['token' => $token, 'store_id' => (string)$storeId, 'kind' => 'read-write'];
    }
    $oidc = trim(env_value('VERCEL_OIDC_TOKEN'));
    if ($oidc !== '') return ['token' => $oidc, 'store_id' => (string)$storeId, 'kind' => 'oidc'];
    return ['token' => '', 'store_id' => (string)$storeId, 'kind' => 'none'];
}

/** Is the connected Blob store callable with the credentials present here? */
function blobIsUsable(): bool {
    $credentials = blobCredentials();
    if ($credentials['token'] === '') return false;
    // An OIDC request without the store id header is rejected by the API.
    return $credentials['kind'] === 'read-write' || $credentials['store_id'] !== '';
}

/** Blob store REST endpoint (documented, stable; overridable for testing). */
function blobEndpoint(): string {
    return rtrim(env_value('BLOB_API_BASE', 'https://blob.vercel-storage.com'), '/');
}

/**
 * Must stored media be served over https?
 *
 * Yes in production and on Vercel — a media URL that downgrades to http is
 * blocked by the browser and breaks every card image. A development or test
 * environment may legitimately talk to a local simulator over plain http, so
 * the rule is derived from the environment and never hard-coded.
 */
function storageRequiresHttps(): bool {
    return APP_ENV === 'production' || env_value('VERCEL') !== '';
}

/** Accept a store URL: https always, http only where the environment allows it. */
function storageUrlSchemeAllowed(string $url): bool {
    if ($url === '') return false;
    if (str_starts_with($url, 'https://')) return true;
    return !storageRequiresHttps() && str_starts_with($url, 'http://');
}

/** Blob API version. Matches the current @vercel/blob SDK default. */
function blobApiVersion(): string {
    $version = trim(env_value('BLOB_API_VERSION'));
    return $version !== '' ? $version : '12';
}

/**
 * One signed Blob API call. Returns [httpStatus, body]. Failures never throw:
 * the caller decides what a non-2xx answer means for this upload.
 */
function blobRequest(string $method, string $url, array $headers, ?string $body = null): array {
    $credentials = blobCredentials();
    $token = $credentials['token'];
    if ($token === '') return [0, ''];
    $handle = curl_init($url);
    $lines = [
        'authorization: Bearer ' . $token,
        'x-api-version: ' . blobApiVersion(),
    ];
    // Required with OIDC tokens; harmless (and correct) with a read-write token.
    if ($credentials['store_id'] !== '') $lines[] = 'x-vercel-blob-store-id: ' . $credentials['store_id'];
    foreach ($headers as $name => $value) $lines[] = $name . ': ' . $value;
    curl_setopt_array($handle, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $lines,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 120,
    ]);
    if ($body !== null) {
        curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
    }
    $response = curl_exec($handle);
    $status = (int)curl_getinfo($handle, CURLINFO_HTTP_CODE);
    $error = curl_error($handle);
    curl_close($handle);
    if ($response === false) return [0, $error];
    return [$status, (string)$response];
}

/**
 * Upload one object to the Blob store and return its public URL.
 * `x-add-random-suffix: 0` keeps the URL equal to `UPLOAD_BASE_URL . '/' . key`,
 * which is what storageUrl()/storageKey() assume for the whole application.
 */
function blobPutObject(string $key, string $path, string $mime, string $kind): string {
    $payload = @file_get_contents($path);
    if ($payload === false) return '';
    [$status, $body] = blobRequest('PUT', blobEndpoint() . '/' . implode('/', array_map('rawurlencode', explode('/', $key))), [
        // `x-vercel-blob-access` is the current header; `access` is the legacy
        // spelling still accepted by the API. Both carry the same value.
        'x-vercel-blob-access' => 'public',
        'access' => 'public',
        'content-type' => $mime,
        'x-content-type' => $mime,
        'x-add-random-suffix' => '0',
        'x-cache-control-max-age' => '31536000',
    ], $payload);
    if ($status !== 200 && $status !== 201) {
        error_log('Blob upload failed with HTTP ' . $status);
        return '';
    }
    $decoded = json_decode($body, true);
    $url = is_array($decoded) ? (string)($decoded['url'] ?? '') : '';
    if ($url === '' && $body !== '' && preg_match('~^https?://~', $body) === 1) $url = $body;
    if (!storageUrlSchemeAllowed($url)) return '';
    if (in_array($kind, ['pdf', 'word', 'file'], true)) {
        // Documents are offered as downloads; the token URL adds ?download=1.
        return $url;
    }
    return $url;
}

/**
 * Delete objects from the Blob store.
 *
 * The REST contract is `POST /delete` with a JSON body `{ "urls": [...] }` —
 * not a DELETE against a path. A wrong contract here silently leaves orphaned
 * objects behind whenever an editor replaces or removes media.
 */
function blobDeleteObject(string $url): bool {
    if (!storageUrlSchemeAllowed($url)) return false;
    [$status] = blobRequest('POST', blobEndpoint() . '/delete', [
        'content-type' => 'application/json',
        'x-content-type' => 'application/json',
    ], json_encode(['urls' => [$url]], JSON_UNESCAPED_SLASHES));
    return $status === 200 || $status === 204;
}

/**
 * Public origin of the connected Blob store, as reported by the store itself.
 *
 * Returns '' when it cannot be determined (no credentials, or a brand-new
 * empty store with nothing to list yet). Used only to tell the administrator
 * the exact value `UPLOAD_BASE_URL` must have — never as a stored setting.
 */
function blobPublicOrigin(): string {
    if (!blobIsUsable()) return '';
    [$status, $body] = blobRequest('GET', blobEndpoint() . '/?limit=1', []);
    if ($status !== 200) return '';
    $decoded = json_decode($body, true);
    $first = is_array($decoded) ? (string)($decoded['blobs'][0]['url'] ?? '') : '';
    if (!storageUrlSchemeAllowed($first)) return '';
    return (string)preg_replace('~^https?://([^/]+).*$~', '$1', $first);
}

/** Is the object publicly reachable? A store that cannot be read back is not usable. */
function storageUrlIsPublic(string $url): bool {
    // A HEAD on the public object is only a "can the browser read this" probe.
    // A slow CDN answer must not turn a successful upload into a failed save:
    // keep the probe short and, when Storage itself timed out (0 = the request
    // never got an answer), don't block the caller on a second timeout.
    $handle = curl_init($url);
    curl_setopt_array($handle, [
        CURLOPT_NOBODY => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    curl_exec($handle);
    $status = (int)curl_getinfo($handle, CURLINFO_HTTP_CODE);
    curl_close($handle);
    return $status === 200;
}

/**
 * Machine- and human-readable state of the persistent storage configuration.
 *
 * Never contains a secret value — only the *names* of variables that are
 * missing, so it is safe to render on /admin/diagnostics.
 *
 * @return array{driver:string,ok:bool,problems:list<string>,limits:array<string,string>}
 */
function storageConfigurationStatus(): array {
    $driver = storageDriver();
    $problems = [];

    if ($driver === 'supabase') {
        foreach (['SUPABASE_URL','SUPABASE_SERVICE_ROLE_KEY','SUPABASE_STORAGE_BUCKET'] as $variable) {
            if (env_value($variable) === '') $problems[] = "$variable تنظیم نشده است.";
        }
        if ($problems === [] && !str_starts_with(trim(env_value('SUPABASE_URL')), 'https://')) {
            $problems[] = 'SUPABASE_URL باید با https:// شروع شود.';
        }
    } elseif ($driver === 's3') {
        foreach (['S3_ENDPOINT', 'S3_REGION', 'S3_BUCKET', 'S3_ACCESS_KEY_ID', 'S3_SECRET_ACCESS_KEY'] as $variable) {
            if (env_value($variable) === '') $problems[] = "$variable تنظیم نشده است.";
        }
        if (env_value('S3_ENDPOINT') !== '' && !str_starts_with(env_value('S3_ENDPOINT'), 'https://')) {
            $problems[] = 'S3_ENDPOINT باید با https:// شروع شود.';
        }
    } elseif ($driver === 'vercel-blob') {
        $credentials = blobCredentials();
        if ($credentials['kind'] === 'none') {
            $problems[] = 'هیچ اعتبارنامه‌ای برای Blob یافت نشد (BLOB_READ_WRITE_TOKEN یا VERCEL_OIDC_TOKEN). در داشبورد Vercel یک Blob Store به پروژه متصل کنید تا خودکار تزریق شوند.';
        } elseif ($credentials['kind'] === 'oidc' && $credentials['store_id'] === '') {
            $problems[] = 'BLOB_STORE_ID تنظیم نشده است؛ استفاده از VERCEL_OIDC_TOKEN بدون شناسهٔ فروشگاه پذیرفته نمی‌شود.';
        }
    } elseif ($driver === 'vercel-unconfigured') {
        $problems[] = 'هیچ اعتبارنامهٔ قابل استفاده‌ای برای Blob در Runtime فعلی پیدا نشد. Vercel Blob باید BLOB_READ_WRITE_TOKEN را تزریق کند؛ در الگوی OIDC نیز VERCEL_OIDC_TOKEN به‌همراه BLOB_STORE_ID لازم است. اتصال Storage را برای همین پروژه و Production بررسی کنید.';
    } elseif (env_value('VERCEL') !== '') {
        $credentials = blobCredentials();
        if ($credentials['kind'] === 'oidc' && $credentials['store_id'] === '') {
            // Nearly configured: the store is connected (an OIDC token exists)
            // but the store id is missing, so the API would reject every call.
            $problems[] = 'اتصال Blob ناقص است: VERCEL_OIDC_TOKEN وجود دارد ولی BLOB_STORE_ID تنظیم نشده است. در بخش Storage پروژهٔ Vercel، فروشگاه را دوباره به پروژه متصل کنید (یا UPLOAD_STORAGE=vercel-blob را همراه BLOB_STORE_ID تنظیم کنید).';
        } else {
            $problems[] = 'روی Vercel فایل‌سیستم فقط‌خواندنی و /tmp موقتی است؛ UPLOAD_STORAGE=s3 یا یک Vercel Blob Store لازم است.';
        }
    }

    // HTTPS is mandatory in production (and on Vercel). A development or test
    // environment may legitimately point at a local simulator over http.
    if ($driver !== 'local' && storageRequiresHttps() && !str_starts_with(UPLOAD_BASE_URL, 'https://')) {
        $problems[] = 'UPLOAD_BASE_URL باید نشانی https عمومی فضای ذخیره‌سازی باشد (مقدار فعلی: ' . UPLOAD_BASE_URL . ').';
    }

    $onVercel = env_value('VERCEL') !== '';
    $bodyCap = $onVercel ? '4.5MB (سقف غیرقابل تغییر پلتفرم Vercel)' : ini_get('post_max_size');
    $credentials = blobCredentials();
    /*
     * Non-blocking notes. They never disable uploads, but they explain a
     * degraded path an editor would otherwise experience as a random failure.
     * `ok` stays true so a working signed PUT is not reported as broken.
     */
    $warnings = [];
    if ($driver === 'supabase') {
        $configuredTus = trim(env_value('SUPABASE_TUS_ENDPOINT'));
        $tusHost = (string)parse_url(supabaseStorageApiBase(), PHP_URL_HOST);
        if ($configuredTus === '' && preg_match('/^[A-Za-z0-9-]+\\.supabase\\.co$/i', $tusHost) !== 1) {
            $warnings[] = 'مسیر resumable (TUS) از روی SUPABASE_URL قابل استنتاج نیست؛ SUPABASE_TUS_ENDPOINT را تنظیم کنید تا آپلودهای بزرگ پس از قطع اتصال ادامه پیدا کنند (آپلود امضاشدهٔ یک‌مرحله‌ای فعلاً کار می‌کند).';
        }
    }

    return [
        'driver' => $driver,
        'ok' => $problems === [],
        'problems' => $problems,
        'warnings' => $warnings,
        'limits' => [
            'public_base_url' => $driver === 'supabase' ? supabaseStoragePublicBaseUrl() : UPLOAD_BASE_URL,
            'upload_max_filesize' => (string)ini_get('upload_max_filesize'),
            'post_max_size' => (string)ini_get('post_max_size'),
            'max_file_uploads' => (string)ini_get('max_file_uploads'),
            'request_body_cap' => $bodyCap,
            'app_image_limit' => (string)MAX_FILE_SIZE,
            'app_video_limit' => (string)MAX_VIDEO_SIZE,
            'temp_dir_writable' => is_writable(sys_get_temp_dir()) ? 'yes' : 'no',
            // Without GD the stored image is the original validated upload
            // (no re-encode, no downscale); uploads keep working either way.
            'image_reencoding' => storageHasImageLibrary()
                ? 'فعال (WebP/PNG بازکدگذاری و کوچک‌سازی)'
                : 'غیرفعال — افزونهٔ GD روی این میزبان در دسترس نیست؛ تصویر پس از بررسی نوع واقعی همان‌گونه ذخیره می‌شود.',
        ],
        // Identifiers only: never a token, and never rendered anywhere public.
        'blob' => [
            'auth' => $credentials['kind'],
            'store_id' => $credentials['store_id'],
            'usable' => blobIsUsable(),
            'suggested_base_url' => $driver === 'vercel-blob' && !str_starts_with(UPLOAD_BASE_URL, 'https://')
                ? blobPublicOrigin()
                : '',
        ],
    ];
}

/** Is the image re-encoding pipeline available? (Vercel's PHP runtime ships without GD.) */
function storageHasImageLibrary(): bool {
    return function_exists('imagecreatefromstring') && (function_exists('imagewebp') || function_exists('imagepng'));
}

/** Editor-facing explanation of why an upload could not be stored ('' = storage is fine). */
function storageFailureHint(): string {
    $status = storageConfigurationStatus();
    $log =& storageFailureLog();
    $reasons = [];
    // The specific refusal is the most actionable line, so it is listed first
    // and can never be truncated in favour of a generic configuration problem.
    if ($log) $reasons[] = (string)end($log);
    if (!$status['ok']) $reasons = array_merge($reasons, array_slice($status['problems'], 0, $log ? 1 : 2));
    $reasons = array_slice(array_values(array_filter(array_unique($reasons))), 0, 2);
    if (!$reasons) return '';
    return ' دلیل ذخیره‌نشدن فایل: ' . implode(' | ', $reasons);
}

/**
 * Stop holding the session row lock while a request talks to Storage.
 *
 * Every authenticated request loads the session (PHP locks the app_sessions row
 * for the whole request). An upload request then spends seconds on Storage
 * calls, the metadata retry backoff and the public HEAD probe — during which
 * every other request of the same browser (the next parallel file, a page
 * reload, another tab) is blocked behind that lock and eventually times out.
 * That is exactly the "sometimes it works, sometimes it errors" behaviour, and
 * it is why several files were far slower than one.
 *
 * Everything the upload path needs is already in $_SESSION and the request
 * holds no uncommitted application transaction at this point, so the snapshot
 * is safe to publish: release the lock now, keep reading the same $_SESSION
 * array. PHP re-opens the row on the next write.
 */
function storageSessionRelease(): void {
    if (session_status() !== PHP_SESSION_ACTIVE) return;
    try {
        if (function_exists('getDB') && tryGetDB()?->inTransaction()) return;
        session_write_close();
    } catch (Throwable $e) {
        error_log('Session release before storage call failed: ' . get_class($e));
    }
}

/**
 * Record why a stored file was refused *and* return the empty string, so every
 * `return ''` inside the adopt/validate pipeline stays a single, self-explaining
 * statement. Without this the editor only saw «قابل ثبت نبود» and neither the
 * admin page nor the diagnostics screen could name the failing step.
 */
function storeDiagnostic(string $reason): string {
    if ($reason !== '') {
        $log =& storageFailureLog();
        if (!in_array($reason, $log, true)) $log[] = $reason;
    }
    return '';
}

/** Request-scoped record of storage failures, so editors see the real cause. */
function &storageFailureLog(): array {
    static $log = [];
    return $log;
}
function storageClient(): \Aws\S3\S3Client {
    static $client;
    if (!is_file(__DIR__ . '/../vendor/autoload.php')) throw new RuntimeException('Run composer install.');
    require_once __DIR__ . '/../vendor/autoload.php';
    if (!str_starts_with(env_value('S3_ENDPOINT'), 'https://') || !str_starts_with(UPLOAD_BASE_URL, 'https://')) throw new RuntimeException('S3 and public storage require HTTPS.');
    return $client ??= new \Aws\S3\S3Client([
        'version'=>'latest', 'region'=>env_value('S3_REGION', 'auto'),
        'endpoint'=>env_value('S3_ENDPOINT'),
        'use_path_style_endpoint'=>env_value('S3_PATH_STYLE', 'true') === 'true',
        'credentials'=>['key'=>env_value('S3_ACCESS_KEY_ID'), 'secret'=>env_value('S3_SECRET_ACCESS_KEY')],
        'http'=>['connect_timeout'=>10, 'timeout'=>60],
    ]);
}
/**
 * Classify known media extensions, while treating every other extension as a
 * safe downloadable attachment. The browser's MIME value is never trusted.
 */
function storageDirectUploadDescriptor(string $name): array {
    $extension = strtolower((string)pathinfo(trim($name), PATHINFO_EXTENSION));
    if ($extension === '' || strlen($extension) > 16 || !preg_match('/^[a-z0-9]+$/D', $extension)) $extension = 'bin';
    $known = [
        'jpg'=>['kind'=>'image','mime'=>'image/jpeg'], 'jpeg'=>['kind'=>'image','mime'=>'image/jpeg'],
        'png'=>['kind'=>'image','mime'=>'image/png'], 'gif'=>['kind'=>'image','mime'=>'image/gif'],
        'webp'=>['kind'=>'image','mime'=>'image/webp'],
        'avif'=>['kind'=>'image','mime'=>'image/avif'],
        'mp3'=>['kind'=>'audio','mime'=>'audio/mpeg'], 'ogg'=>['kind'=>'audio','mime'=>'audio/ogg'],
        'wav'=>['kind'=>'audio','mime'=>'audio/wav'], 'm4a'=>['kind'=>'audio','mime'=>'audio/mp4'],
        'mp4'=>['kind'=>'video','mime'=>'video/mp4'], 'webm'=>['kind'=>'video','mime'=>'video/webm'],
        'mov'=>['kind'=>'video','mime'=>'video/quicktime'], 'mkv'=>['kind'=>'video','mime'=>'video/x-matroska'],
        'pdf'=>['kind'=>'pdf','mime'=>'application/pdf'],
        'doc'=>['kind'=>'word','mime'=>'application/msword'],
        'docx'=>['kind'=>'word','mime'=>'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
    ];
    if (isset($known[$extension])) return $known[$extension] + ['extension'=>$extension];
    return ['kind'=>'file','mime'=>'application/octet-stream','extension'=>$extension];
}

function validateUpload(string $path, string $kind, string $originalName = ''): ?array {
    if ($kind === 'file') {
        $descriptor = storageDirectUploadDescriptor($originalName);
        $size = is_file($path) ? filesize($path) : false;
        // Unknown formats are preserved byte-for-byte and served as downloads.
        // The same explicit 150 MiB ceiling used for video applies to generic files.
        if ($descriptor['kind'] !== 'file' || !$size || $size > MAX_VIDEO_SIZE) return null;
        return ['mime'=>'application/octet-stream','extension'=>$descriptor['extension'],'size'=>$size];
    }
    $maps = [
        'image'=>['image/jpeg'=>'jpg','image/png'=>'png','image/gif'=>'gif','image/webp'=>'webp','image/avif'=>'avif'],
        'audio'=>['audio/mpeg'=>'mp3','audio/ogg'=>'ogg','audio/wav'=>'wav','audio/x-wav'=>'wav','audio/mp4'=>'m4a','audio/x-m4a'=>'m4a'],
        'video'=>['video/mp4'=>'mp4','video/webm'=>'webm','video/ogg'=>'ogg','video/quicktime'=>'mov','video/x-matroska'=>'mkv'],
        'pdf'=>['application/pdf'=>'pdf'],
        'word'=>['application/msword'=>'doc','application/vnd.openxmlformats-officedocument.wordprocessingml.document'=>'docx'],
    ];
    if (!isset($maps[$kind]) || !is_file($path)) return null;
    $size = filesize($path);
    if (!$size || $size > ($kind === 'video' ? MAX_VIDEO_SIZE : MAX_FILE_SIZE)) return null;
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
    // ZIP containers must be genuine DOCX, not arbitrary archives or macro-enabled files.
    if ($kind === 'word' && in_array($mime, ['application/zip','application/vnd.openxmlformats-officedocument.wordprocessingml.document'], true)) {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) return null;
        $valid = $zip->locateName('[Content_Types].xml') !== false && $zip->locateName('word/document.xml') !== false;
        for ($i=0; $i<$zip->numFiles; $i++) {
            if (preg_match('~(?:vbaProject|\.exe$|\.php$|\.js$|\.bin$)~i', $zip->getNameIndex($i))) $valid = false;
        }
        $zip->close();
        if (!$valid) return null;
        $mime = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    }
    if (!isset($maps[$kind][$mime])) return null;
    if ($kind === 'image') {
        $info = @getimagesize($path);
        if (!$info || $info[0]*$info[1] > 20000000) return null;
    }
    if ($kind === 'pdf') {
        $f=fopen($path, 'rb'); $magic=fread($f,5); fclose($f);
        if ($magic !== '%PDF-') return null;
    }
    return ['mime'=>$mime,'extension'=>$maps[$kind][$mime],'size'=>$size];
}
function storeValidatedFile(string $path, string $kind, string $folder, string $originalName = ''): string {
    // Folders are generated from entity IDs by contentStorageFolder().  Nested
    // folders are accepted only after strict segment/root validation; client
    // file names never participate in this path.
    if (!storageFolderIsAllowed($folder)) return '';
    $driver = storageDriver();
    if (in_array($driver, ['local', 'vercel-unconfigured'], true) && env_value('VERCEL') !== '') {
        // Never pretend an ephemeral /tmp write is a stored file: it disappears
        // with the function instance and would leave a dead URL in the database.
        $log =& storageFailureLog();
        $log[] = 'روی Vercel فضای ذخیره‌سازی پایدار پیکربندی نشده است. اتصال Vercel Blob یا S3 را تنظیم کنید.';
        return '';
    }
    $info = validateUpload($path, $kind, $originalName);
    if (!$info) return '';
    $temporary = null;
    try {
        // Decode/re-encode images: remove metadata and trailing executable/polyglot data.
        // The Vercel PHP runtime has no GD, so this is best-effort: when the
        // image library is missing the original bytes are stored instead of
        // rejecting the upload. validateUpload() has already proven the real
        // MIME type (finfo) and that the bytes really decode as an image.
            if ($kind === 'image' && storageHasImageLibrary()) {
            $raw = @file_get_contents($path);
            $image = $raw === false ? false : @imagecreatefromstring($raw);
            if (!$image) return '';
            // GD's WebP encoder rejects palette images ("Palette image not
            // supported by webp"); normalize to truecolor first so palette
            // PNG/GIF uploads never fail on WebP-capable GD builds.
            if (function_exists('imagepalettetotruecolor')) {
                @imagepalettetotruecolor($image);
            }
            // Cap the stored resolution. A phone photo is often 4000px wide, but
            // the widest slot in the design system is ~1600px, so anything above
            // IMAGE_MAX_EDGE is pure bandwidth: it slows every card grid, every
            // listing page and mobile browsing as the archive grows.
            $maxEdge = (int)(env_value('IMAGE_MAX_EDGE') ?: 2000);
            $srcW = imagesx($image);
            $srcH = imagesy($image);
            if ($maxEdge >= 320 && ($srcW > $maxEdge || $srcH > $maxEdge)) {
                $newW = $srcW >= $srcH ? $maxEdge : (int)max(1, round($srcW * $maxEdge / $srcH));
                $newH = $srcW >= $srcH ? (int)max(1, round($srcH * $maxEdge / $srcW)) : $maxEdge;
                $scaled = @imagescale($image, $newW, $newH, IMG_BICUBIC);
                if ($scaled) { unset($image); $image = $scaled; }
            }
            $temporary = tempnam(sys_get_temp_dir(), 'jhd-');
            $webp = function_exists('imagewebp');
            // Keep PNG transparency intact when WebP is unavailable.
            if (!$webp) { imagealphablending($image, false); imagesavealpha($image, true); }
            $encoded = $webp ? @imagewebp($image, $temporary, 85) : false;
            if (!$webp || !$encoded || !filesize($temporary)) {
                // WebP may be missing or may reject an input on some GD builds;
                // a valid PNG always keeps the upload working instead of
                // failing it.
                imagealphablending($image, false); imagesavealpha($image, true);
                $encoded = imagepng($image, $temporary, 8);
                $webp = false;
            }
            // PHP 8.5 deprecates imagedestroy(); dropping the reference lets
            // the GdImage object release its native resources automatically.
            unset($image);
            if (!$encoded || !filesize($temporary)) return '';
            $path = $temporary; $info = ['mime'=>$webp ? 'image/webp' : 'image/png','extension'=>$webp ? 'webp' : 'png','size'=>filesize($path)];
        }
        $key = $folder . '/' . bin2hex(random_bytes(20)) . '.' . $info['extension'];
        $url = storageUrl($key);
        $scope =& contentUploadScope();
        if ($scope['active']) {
            // Write ahead of physical storage. A crash/timeout retains a durable job.
            // Give in-flight requests a full day before a background worker may act.
            uploadJournalDB()->prepare("INSERT INTO pending_uploads (reference,not_before) VALUES (?,NOW()+INTERVAL '24 hours') ON CONFLICT DO NOTHING")->execute([$url]);
        }
        if ($driver === 's3') {
            storageClient()->putObject([
                'Bucket'=>env_value('S3_BUCKET'),'Key'=>$key,'SourceFile'=>$path,
                'ContentType'=>$info['mime'], 'CacheControl'=>'public,max-age=31536000,immutable',
                'ContentDisposition'=>in_array($kind, ['pdf','word','file'], true) ? 'attachment' : 'inline',
            ]);
            storageClient()->headObject(['Bucket'=>env_value('S3_BUCKET'),'Key'=>$key]);
            if (!storageUrlIsPublic($url)) {
                storageClient()->deleteObject(['Bucket'=>env_value('S3_BUCKET'),'Key'=>$key]);
                throw new RuntimeException('Public storage URL is not accessible.');
            }
        } elseif ($driver === 'vercel-blob') {
            $stored = blobPutObject($key, $path, $info['mime'], $kind);
            if ($stored === '') {
                $credentials = blobCredentials();
                $suffix = $credentials['kind'] === 'oidc'
                    ? 'اعتبارنامهٔ OIDC پذیرفته نشد (اتصال Store به پروژه و متغیر BLOB_STORE_ID را بررسی کنید).'
                    : 'BLOB_READ_WRITE_TOKEN پذیرفته نشد (در تنظیمات پروژهٔ Vercel بررسی شود).';
                throw new RuntimeException('Vercel Blob فایل را نپذیرفت. ' . $suffix);
            }
            if (rtrim($stored, '/') !== rtrim($url, '/')) {
                // The public URL must stay derivable from the key, otherwise the
                // deletion/registry paths (storageKey) cannot resolve the object.
                blobDeleteObject($stored);
                $origin = (string)preg_replace('~^https?://([^/]+).*$~', '$1', $stored);
                throw new RuntimeException(
                    'UPLOAD_BASE_URL باید دقیقاً برابر مبدأ Blob Store باشد. مقدار لازم: ' . $origin
                    . ' (مقدار فعلی: ' . UPLOAD_BASE_URL . ')'
                );
            }
            if (!storageUrlIsPublic($url)) {
                blobDeleteObject($url);
                throw new RuntimeException('نشانی عمومی فایل ذخیره‌شده در دسترس نیست.');
            }
        } elseif ($driver === 'supabase') {
            if (!supabaseStorageUploadObject($key, $path, $info['mime'])) {
                throw new RuntimeException('Supabase Storage فایل را نپذیرفت.');
            }
            if (!storageUrlIsPublic($url)) {
                supabaseStorageDeleteObject($key);
                throw new RuntimeException('نشانی عمومی فایل Supabase در دسترس نیست.');
            }
        } elseif ($driver === 'local') {
            // Local disk is durable on classic/shared hosts (e.g. InfinityFree);
            // Vercel's ephemeral filesystem never reaches this branch.
            $dir = UPLOAD_DIR . $folder;
            if (!is_dir($dir) && !mkdir($dir,0755,true)) return '';
            if (!copy($path, UPLOAD_DIR . $key)) return '';
            chmod(UPLOAD_DIR . $key,0644);
        } else throw new RuntimeException('Persistent S3 storage required in production.');
        try {
            getDB()->prepare('INSERT INTO stored_files (file_key,url,mime,size) VALUES (?,?,?,?)')->execute([$key,$url,$info['mime'],$info['size']]);
        } catch (Throwable $e) {
            if ($driver === 's3') storageClient()->deleteObject(['Bucket'=>env_value('S3_BUCKET'),'Key'=>$key]);
            elseif ($driver === 'vercel-blob') blobDeleteObject($url);
            elseif ($driver === 'supabase') supabaseStorageDeleteObject($key);
            else @unlink(UPLOAD_DIR . $key);
            throw $e;
        }
        if ($scope['active']) $scope['completed'][] = $url;
        return $url;
    } catch (Throwable $e) {
        error_log('Upload failed: ' . get_class($e) . ' — ' . $e->getMessage());
        $log =& storageFailureLog();
        $log[] = $e->getMessage();
        return '';
    } finally { if ($temporary && is_file($temporary)) unlink($temporary); }
}
function uploadFile(array $file, string $kind, string $folder): string {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) return '';
    return storeValidatedFile($file['tmp_name'], $kind, $folder, (string)($file['name'] ?? ''));
}
function deleteStoredFile(string $reference): bool {
    $key = storageKey($reference);
    if (!$key) return false;
    $driver = storageDriver();
    if ($driver === 's3') {
        storageClient()->deleteObject(['Bucket'=>env_value('S3_BUCKET'),'Key'=>$key]);
    } elseif ($driver === 'vercel-blob') {
        $blobUrl = storageUrlSchemeAllowed($reference) ? $reference : storageUrl($key);
        if (!blobDeleteObject($blobUrl)) return false;
    } elseif ($driver === 'supabase') {
        if (!supabaseStorageDeleteObject($key)) return false;
    } elseif ($driver === 'local') {
        $path = realpath(UPLOAD_DIR . $key);
        $base = realpath(UPLOAD_DIR);
        if ($path && (!$base || !str_starts_with($path, $base . '/') || !is_file($path))) return false;
        if ($path && !unlink($path)) return false;
    } else return false;
    getDB()->prepare('DELETE FROM stored_files WHERE file_key=?')->execute([$key]);
    return true;
}

/** Registry deletion must not invalidate files still used by content or the site logo. */
function storedFileIsReferenced(string $reference): bool {
    $key=storageKey($reference);
    if(!$key) return true;
    $values=array_values(array_unique([$reference,$key,'uploads/'.$key,BASE_PATH.'/uploads/'.$key,storageUrl($key)]));
    $ph=implode(',',array_fill(0,count($values),'?'));
    $checks=[];$params=[];
    foreach([
        'posts'=>['featured_image','featured_video'],
        'lessons'=>['featured_image','audio_file','video_file','pdf_file'],
        'books'=>['cover_image','pdf_file','word_file'],
        'topics'=>['cover_image'], 'lesson_collections'=>['cover_image'],
        'featured_banners'=>['image'],
        'post_images'=>['image_path'], 'media_files'=>['file_path'], 'settings'=>['value'],
    ] as $table=>$columns) {
        $where=[];
        foreach($columns as $column){$where[]="$column IN ($ph)";$params=array_merge($params,$values);}
        $checks[]='EXISTS (SELECT 1 FROM '.$table.' WHERE '.implode(' OR ',$where).')';
    }
    $stmt=getDB()->prepare('SELECT '.implode(' OR ',$checks));$stmt->execute($params);
    return (bool)$stmt->fetchColumn();
}
/** An unsuccessful edit leaves the old reference intact, so the worker cancels its deletion. */
function scheduleFileDeletion(string $reference): bool {
    if(!storageKey($reference)) return false;
    getDB()->prepare('INSERT INTO storage_deletions (reference) VALUES (?) ON CONFLICT DO NOTHING')->execute([$reference]);
    static $registered=false;
    if(!$registered){
        $registered=true;
        register_shutdown_function(function():void{
            try {
                if(!getDB()->inTransaction()) {
                    require_once __DIR__.'/content-delete.php';
                    processStorageDeletions();
                }
            } catch(Throwable $e){error_log('Storage cleanup queued for retry.');}
        });
    }
    return true;
}
