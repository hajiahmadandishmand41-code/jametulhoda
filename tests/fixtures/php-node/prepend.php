<?php
/**
 * tests/fixtures/php-node/prepend.php — dev-harness bootstrap for the embedded
 * php-node SAPI (tests/php-node-server.mjs). Not used in production (Vercel).
 *
 * php-node 1.4.x workaround, harness-only: the embedded SAPI re-delivers the
 * request body to the PHP parser as several overlapping prefixes of the body
 * (cut points vary per request), so field values arrive spliced (e.g. "52" →
 * "5") and uploaded files can arrive with garbled bytes or be lost entirely.
 * Production PHP parses the body exactly once.
 *
 * The harness hands the pristine bytes through the X-JHD-Body-File header and
 * this bootstrap repairs the parsed request data from them:
 *
 * 1. urlencoded — parse_str() the clean bytes over $_POST.
 *
 * 2. multipart — the text fields are re-parsed from the clean bytes over
 *    $_POST; each file slot's tmp upload is rewritten with the clean file bytes
 *    and its name/size/type metadata repaired (the tmp_name itself stays a real
 *    SAPI upload record, so is_uploaded_file()/move_uploaded_file() keep
 *    working). php://input is then drained once AFTER PHP's own multipart
 *    parse finished, releasing the SAPI body stream — without it a request
 *    that also produces a large response deadlocks. The drain runs only for
 *    multipart.
 */

declare(strict_types=1);

$contentType = (string)($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '');
$bodyFile = (string)($_SERVER['HTTP_X_JHD_BODY_FILE'] ?? '');
$isUrlencoded = stripos($contentType, 'application/x-www-form-urlencoded') === 0;
$isMultipart = stripos($contentType, 'multipart/form-data') === 0;

if ($bodyFile !== '' && is_file($bodyFile) && ($isUrlencoded || $isMultipart)) {
    $raw = (string)file_get_contents($bodyFile);
    if ($isUrlencoded) {
        $_POST = [];
        parse_str($raw, $_POST);
    } else {
        preg_match('/boundary="?([^";\s]+)"?/', $contentType, $m);
        $boundary = trim((string)($m[1] ?? ''));
        $pairs = [];
        $cleanFiles = []; // field name attribute => ['name','type','data']
        if ($boundary !== '') {
            foreach (explode('--' . $boundary, $raw) as $part) {
                if ($part === '' || str_starts_with($part, '--')) continue;
                $sep = strpos($part, "\r\n\r\n");
                if ($sep === false) continue;
                $head = substr($part, 0, $sep);
                if (!preg_match('/\bname="([^"]*)"/', $head, $nm)) continue;
                $value = substr($part, $sep + 4);
                if (str_ends_with($value, "\r\n")) $value = substr($value, 0, -2);
                if (preg_match('/filename="([^"]*)"/', $head, $fn)) {
                    $partType = 'application/octet-stream';
                    if (preg_match('/\r\nContent-Type:\s*([^\r\n]+)/i', $head, $ct)) $partType = trim($ct[1]);
                    $cleanFiles[$nm[1]] = ['name' => $fn[1], 'type' => $partType, 'data' => $value];
                } else {
                    $pairs[] = $nm[1] . '=' . rawurlencode($value);
                }
            }
        }
        $clean = [];
        if ($pairs !== []) parse_str(implode('&', $pairs), $clean);
        $_POST = $clean;

        // Repair the SAPI upload slots in place: keep the registered tmp_name
        // (is_uploaded_file() must keep passing) but restore clean bytes + meta.
        foreach ($cleanFiles as $nameAttr => $cf) {
            $probe = [];
            parse_str($nameAttr . '=1', $probe);
            $field = (string)array_key_first($probe);
            $idxPath = [];
            $cursor = $probe[$field] ?? null;
            while (is_array($cursor)) {
                $k = array_key_first($cursor);
                if ($k === null) break;
                $idxPath[] = $k;
                $cursor = $cursor[$k];
            }
            if ($field === '' || !isset($_FILES[$field])) continue;
            $tmpRef = $_FILES[$field]['tmp_name'] ?? null;
            $ok = true;
            foreach ($idxPath as $k) {
                if (!is_array($tmpRef) || !array_key_exists($k, $tmpRef)) { $ok = false; break; }
                $tmpRef = $tmpRef[$k];
            }
            if (!$ok || !is_string($tmpRef) || !is_file($tmpRef)) continue;
            @file_put_contents($tmpRef, $cf['data']);
            foreach (['name', 'type', 'size', 'error', 'full_path'] as $prop) {
                if (!isset($_FILES[$field][$prop])) continue;
                $ref = &$_FILES[$field][$prop];
                foreach ($idxPath as $k) {
                    if (!is_array($ref) || !array_key_exists($k, $ref)) { unset($ref); continue 2; }
                    $ref = &$ref[$k];
                }
                if ($prop === 'name') $ref = $cf['name'];
                elseif ($prop === 'type') $ref = $cf['type'];
                elseif ($prop === 'size') $ref = strlen($cf['data']);
                elseif ($prop === 'error') $ref = UPLOAD_ERR_OK;
                elseif ($prop === 'full_path') $ref = $cf['name'];
                unset($ref);
            }
        }
    }
    $_REQUEST = array_merge($_REQUEST, $_POST);
}

if ($isMultipart) {
    @file_get_contents('php://input');
}
