<?php
/**
 * php-node dev-harness workaround (see tests/php-node-server.mjs).
 *
 * php-node 1.4.0 deadlocks some requests that carry a multipart body together
 * with a large response: the SAPI never releases the body stream. Reading
 * php://input once up-front marks the stream consumed and unblocks the reply.
 *
 * Only multipart is drained here: for urlencoded bodies php-node feeds $_POST
 * from the same stream, and an early read breaks the request entirely. For
 * multipart, PHP semantics give an empty php://input, yet the read itself is
 * enough to release the stream. On real PHP (Vercel) this file is inert:
 * php://input is buffered and re-readable, and this prepend only runs when
 * PHPRC points at this directory (the dev harness sets that).
 */
$contentType = (string)($_SERVER['CONTENT_TYPE'] ?? '');
if (stripos($contentType, 'multipart/form-data') === 0) {
    @file_get_contents('php://input');
}
