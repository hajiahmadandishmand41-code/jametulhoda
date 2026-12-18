/**
 * tests/php-node-server.mjs — dev/test HTTP server for the PHP app, using the
 * in-process PHP runtime from @platformatic/php-node (already a dependency of
 * this project). It is the Node equivalent of:
 *
 *     php -S 0.0.0.0:8080 router.php
 *
 * Every request is dispatched to router.php (the front controller), exactly as
 * `.htaccess` / `vercel.json` do in production, while REQUEST_URI keeps the
 * original path. This makes the whole test-suite runnable on machines that
 * have Node.js but no standalone PHP CLI.
 *
 * Usage:
 *   PHP_DOCROOT=/path/to/jametulhoda PORT=8080 node tests/php-node-server.mjs
 *
 * Environment variables are inherited by PHP (env_value() uses getenv()), so
 * the database/upload settings documented in README.md still apply:
 *   APP_ENV=development DB_DRIVER=sqlite SQLITE_PATH=/tmp/jhd.sqlite \
 *   SESSION_DRIVER=files UPLOAD_STORAGE=local node tests/php-node-server.mjs
 *
 * This file is a test harness only; production never uses it.
 */
import http from 'node:http';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { Php, Request, Rewriter } from '@platformatic/php-node';

// php-node 1.4.x workarounds (dev harness only; production runs vercel-php):
//
// 1. Requests that carry a multipart body together with a large response can
//    deadlock, because the embedded SAPI never releases the request body
//    stream. Reading php://input once after PHP's own multipart parse releases
//    it — tests/fixtures/php-node/prepend.php does exactly that, and only for
//    multipart bodies (empirically exactly one copy per field/file).
//
// 2. The embedded SAPI can re-deliver the request body to the PHP parser as
//    several overlapping prefixes of the body (cut points vary): field values
//    arrive spliced ("52" → "5") and long multipart bodies lose parts. Every
//    POST body is therefore also written verbatim to a per-request temp file
//    and its path passed in X-JHD-Body-File; the prepend rebuilds $_POST from
//    those pristine bytes (parse_str for urlencoded, text-field re-parse for
//    multipart — $_FILES keeps the SAPI's real upload records). Production PHP
//    never re-delivers the body.
//
// Point PHPRC at a generated php.ini so both apply before every script.
const prependPath = path.resolve(path.dirname(fileURLToPath(import.meta.url)), 'fixtures/php-node/prepend.php');
const iniDir = path.join(os.tmpdir(), 'jhd-php-ini');
fs.mkdirSync(iniDir, { recursive: true });
fs.writeFileSync(path.join(iniDir, 'php.ini'), [
  `auto_prepend_file=${prependPath}`,
  'max_file_uploads=5',
  // Cap the runaway re-delivery at 150K: far above every test payload, far
  // below the 8M default, so a stuck body loop ends quickly instead of hanging.
  'post_max_size=150K',
  '',
].join('\n'));
process.env.PHPRC = iniDir;

// Per-request pristine-body files for the X-JHD-Body-File workaround (see below).
const bodyFileDir = path.join(os.tmpdir(), 'jhd-php-node-bodies');
fs.mkdirSync(bodyFileDir, { recursive: true });
let bodyFileSeq = 0;

const docroot = process.env.PHP_DOCROOT || process.cwd();
const port = Number(process.env.PORT || 8080);
const host = process.env.HOST || '0.0.0.0';

/** All requests go to the front controller; router.php reads REQUEST_URI itself. */
const rewriter = new Rewriter([{ rewriters: [{ type: 'path', args: ['^(.*)$', '/router.php'] }] }]);
const php = new Php({ docroot, rewriter, throwRequestErrors: false });

const server = http.createServer(async (req, res) => {
  const startedAt = Date.now();
  const chunks = [];
  for await (const chunk of req) chunks.push(chunk);
  const body = Buffer.concat(chunks);

  const headers = {};
  for (const [name, value] of Object.entries(req.headers)) {
    if (value === undefined || value === null) continue;
    // php-node 1.4.x deadlocks multipart uploads when the request advertises a
    // Content-Length: its SAPI body stream is only drained after the PHP
    // multipart parser stops reading, and the unbrowsed remainder wedges the
    // request forever. Omitting the header switches PHP to "unknown length"
    // mode, where the parser reads the body to EOF and the request completes.
    // Real deployments run on Vercel's PHP runtime and are not affected.
    if (name.toLowerCase() === 'content-length' && String(req.headers['content-type'] ?? '').toLowerCase().startsWith('multipart/form-data')) continue;
    headers[name] = Array.isArray(value) ? value.map(String) : [String(value)];
  }

  // Workaround 2: hand the pristine request body to the prepend bootstrap via a
  // per-request temp file, immune to the re-delivery seam.
  let bodyFile = null;
  const reqContentType = String(req.headers['content-type'] ?? '').toLowerCase();
  const wantsBodyFile = reqContentType.startsWith('application/x-www-form-urlencoded')
    || reqContentType.startsWith('multipart/form-data');
  if (body.length > 0 && wantsBodyFile) {
    bodyFile = path.join(bodyFileDir, `${process.pid}-${Date.now().toString(36)}-${(bodyFileSeq++).toString(36)}.bin`);
    fs.writeFileSync(bodyFile, body);
    headers['x-jhd-body-file'] = [bodyFile];
  }

  const socket = {
    localAddress: req.socket?.localAddress ?? '127.0.0.1',
    localPort: Number(req.socket?.localPort ?? port),
    localFamily: 'IPv4',
    remoteAddress: req.socket?.remoteAddress ?? '127.0.0.1',
    remotePort: Number(req.socket?.remotePort ?? 0),
    remoteFamily: 'IPv4',
  };

  const url = 'http://' + (headers.host?.[0] ?? `127.0.0.1:${port}`) + req.url;

  let response;
  try {
    response = await php.handleRequest(new Request({ method: req.method, url, headers, body, socket }));
  } catch (error) {
    if (bodyFile) { try { fs.unlinkSync(bodyFile); } catch { /* already gone */ } }
    res.writeHead(500, { 'content-type': 'text/plain; charset=utf-8' });
    res.end('PHP runtime error: ' + (error?.message ?? String(error)));
    return;
  }

  const out = {};
  if (response.headers) {
    for (const [name, value] of response.headers.entries()) {
      out[name.toLowerCase()] = response.headers.getAll ? response.headers.getAll(name) : [value];
    }
  }
  if (process.env.JHD_DEBUG_HEADERS) console.error('[out]', JSON.stringify(out));
  const payload = Buffer.from(response.body ?? new Uint8Array());
  res.writeHead(Number(response.status ?? 200), out);
  res.end(payload);
  if (bodyFile) { try { fs.unlinkSync(bodyFile); } catch { /* already gone */ } }
  console.log(`${req.method} ${req.url} -> ${response.status ?? 200} (${Date.now() - startedAt}ms)`);

  if (response.log && Buffer.byteLength(response.log)) {
    console.error('[php log] ' + String(Buffer.from(response.log)).trim());
  }
  if (response.exception) console.error('[php exception]', response.exception);
});

server.listen(port, host, () => {
  console.log(`PHP ${process.env.PHP_DOCROOT ? '' : ''}dev server on http://${host}:${port} (docroot ${docroot})`);
});
