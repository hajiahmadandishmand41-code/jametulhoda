/**
 * tests/production-probe.mjs — bounded, unauthenticated live-deployment probe.
 *
 * Reads only public pages, security headers, admin redirects, static assets and
 * the serverless upload-folder boundary. It does not scan source/config paths
 * that resemble exploit probes, and it does not send multipart media bytes.
 *
 * Vercel Attack Challenge responses are an inconclusive platform restriction,
 * never an application pass. Exit code 78 means the remaining checks did not run.
 * Authenticated direct-to-Supabase upload verification is handled separately
 * by production-e2e.mjs and requires the repository's JHD_ADMIN_* secrets.
 */
import { request } from '@playwright/test';
import { passSecurityCheckpoint } from './checkpoint.mjs';

const base = (process.env.TEST_BASE_URL || 'https://jametulhoda.vercel.app').replace(/\/$/, '');
// Live-only contracts (edge TLS/HSTS, production installer lock) only apply to
// a deployed HTTPS production origin. Loopback/plain-HTTP targets are local
// harnesses, where the regular test battery defines the contract instead.
const targetIsLive = base.startsWith('https://')
  && !['127.0.0.1', 'localhost', '[::1]'].includes(new URL(base).hostname);
const storageState = process.env.PROBE_SKIP_BROWSER
  ? undefined
  : await passSecurityCheckpoint(base, { debug: true });
const api = await request.newContext({ baseURL: base, storageState: storageState || undefined });
const results = [];
const info = [];
const check = (label, ok, detail = '') => {
  results.push({ label, ok, detail });
  console.log(`${ok ? 'PASS' : 'FAIL'}  ${label}${detail ? '  ' + detail : ''}`);
};
const note = (label, value) => {
  info.push(`${label}=${value}`);
  console.log(`INFO  ${label} = ${value}`);
};

const THROTTLE_MS = Number(process.env.PROBE_THROTTLE_MS || 400);
const MAX_REQUESTS = Number(process.env.PROBE_MAX_REQUESTS || 26);
let requestBudget = MAX_REQUESTS;
let wafHits = 0;
let requestCount = 0;

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const isChallenge = (status, body) => (status === 403 || status === 429)
  && /vercel security checkpoint|vercel attack challenge|challenge-platform|__vercel_challenge|blocked by vercel/i.test(String(body || ''));

async function stopInconclusive(reason, detail = '') {
  const failed = results.filter((item) => !item.ok);
  const outcome = failed.length ? 'failed' : 'inconclusive';
  const report = {
    base,
    status: outcome,
    reason,
    detail,
    checked: results.length,
    passed: results.length - failed.length,
    failed: failed.length,
    requests: requestCount,
    wafHits,
    info,
  };
  console.log(`\n${outcome.toUpperCase()}: ${reason}${detail ? ' — ' + detail : ''}`);
  console.log(JSON.stringify(report));
  await api.dispose();
  // 78 is a deliberate "not verified" exit code. It must not be converted
  // into a green test result by this script; the workflow handles it explicitly.
  process.exit(failed.length ? 1 : 78);
}

async function probe(method, path, options = {}) {
  if (requestBudget <= 0) {
    await stopInconclusive('request-budget-exhausted', `limit=${MAX_REQUESTS}`);
  }
  requestBudget -= 1;
  requestCount += 1;
  await sleep(THROTTLE_MS);
  const response = await api.fetch(path, { method, ...options, failOnStatusCode: false });
  const body = await response.text();

  if (isChallenge(response.status(), body)) {
    wafHits += 1;
    const excerpt = body.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 240);
    console.log(`  WAF response: HTTP ${response.status()} ${excerpt}`);
    console.log('::warning title=Production probe inconclusive::Vercel security challenge stopped the unauthenticated probe. No remaining routes were tested.');
    await stopInconclusive('vercel-security-challenge', `HTTP ${response.status()}`);
  }
  return { status: response.status(), headers: response.headers(), body };
}

console.log(`\n=== Unauthenticated probe: ${base} (throttle ${THROTTLE_MS}ms, max ${MAX_REQUESTS} requests) ===`);

// 1. Homepage and security headers — all checks share this single response.
const home = await probe('GET', '/');
check('homepage responds 200', home.status === 200, String(home.status));
check('homepage renders the site identity', /\u062c\u0627\u0645\u0639[\u0629\u0647]/.test(home.body));
check('no PHP error text leaks on the homepage',
  !/(Warning|Fatal error|Parse error|Deprecated|TypeError):/.test(home.body));
note('server', home.headers.server || '(none)');
note('x-vercel-id present', home.headers['x-vercel-id'] ? 'yes' : 'no');
for (const header of ['x-content-type-options', 'referrer-policy', 'permissions-policy', 'content-security-policy', 'strict-transport-security']) {
  if (header === 'strict-transport-security' && !targetIsLive) {
    note('security header strict-transport-security', 'skipped (HSTS is enforced at the production TLS edge; a plain-HTTP target cannot verify it)');
    continue;
  }
  check(`security header ${header}`, Boolean(home.headers[header]), home.headers[header] || '(missing)');
}

// 2. A few representative admin routes must remain closed without a session.
for (const path of ['/admin/', '/admin/media/', '/admin/settings.php']) {
  const response = await probe('GET', path, { maxRedirects: 0 });
  const location = response.headers.location || '';
  check(`admin route closed without session ${path}`,
    [302, 303].includes(response.status) && location.toLowerCase().includes('login'),
    `${response.status} ${location}`);
}

// Source/config file paths are intentionally NOT requested from the public host:
// these resemble exploit-scanner traffic and trigger the Vercel challenge layer.
// Their 404/deny behavior is covered by the isolated HTTP regression and route tests.
note('source/config path checks', 'covered by isolated HTTP regression; no public exploit-path scan issued');

// 3. Representative public routes (bounded to avoid challenge/rate-limit loops).
for (const path of ['/news', '/articles', '/books', '/lessons', '/media', '/topics', '/search?q=test', '/sitemap.xml', '/login', '/register']) {
  const response = await probe('GET', path);
  check(`public route ${path}`, response.status === 200, String(response.status));
}
const missing = await probe('GET', '/definitely-not-a-page');
check('unknown page is a real 404', missing.status === 404 && /404|\u06f4\u06f0\u06f4/.test(missing.body), String(missing.status));

// 4. Essential static assets.
for (const [path, type] of [
  ['/assets/css/design-system.css', 'text/css'],
  ['/assets/img/logo.png', 'image/png'],
  ['/assets/js/main.js', 'javascript'],
]) {
  const response = await probe('GET', path);
  const contentType = response.headers['content-type'] || '';
  check(`asset ${path}`, response.status === 200 && contentType.includes(type), `${response.status} ${contentType}`);
}

// 5. Read-only CORS preflight checks against the real Supabase Storage host.
// These OPTIONS requests create no files and verify the exact headers used by
// signed PUT and signed TUS uploads from this deployment's browser origin.
const storageOrigin = (process.env.SUPABASE_STORAGE_ORIGIN || '').replace(/\/$/, '');
if (storageOrigin) {
  const siteOrigin = process.env.PROBE_SITE_ORIGIN || new URL(base).origin;
  const preflight = async (label, path, method, requestedHeaders, requestOrigin = storageOrigin) => {
    const response = await probe('OPTIONS', requestOrigin + path, {
      headers: {
        Origin: siteOrigin,
        'Access-Control-Request-Method': method,
        'Access-Control-Request-Headers': requestedHeaders,
      },
    });
    const allowOrigin = response.headers['access-control-allow-origin'] || '';
    const allowMethods = (response.headers['access-control-allow-methods'] || '').toLowerCase().split(',').map((x) => x.trim());
    const allowHeaders = (response.headers['access-control-allow-headers'] || '').toLowerCase().split(',').map((x) => x.trim());
    const requiredHeaders = requestedHeaders.toLowerCase().split(',').map((x) => x.trim());
    const originOk = allowOrigin === '*' || allowOrigin === siteOrigin;
    const methodOk = allowMethods.includes('*') || allowMethods.includes(method.toLowerCase());
    const headersOk = allowHeaders.includes('*') || requiredHeaders.every((header) => allowHeaders.includes(header));
    const allowed = [200, 204].includes(response.status) && originOk && methodOk && headersOk;
    return {
      allowed,
      detail: `HTTP ${response.status}; origin=${allowOrigin || '(missing)'}; methods=${allowMethods.join(',') || '(missing)'}; headers=${allowHeaders.join(',') || '(missing)'}`,
      response,
    };
  };

  const uploadPath = '/storage/v1/object/upload/sign/site-media/staging/cors-preflight-check.jpg';
  const putCors = await preflight('signed PUT', uploadPath, 'PUT', 'content-type');
  check('Supabase CORS permits the direct signed PUT headers', putCors.allowed, putCors.detail);

  // PHP returns a signed URL on the project API origin (*.supabase.co). The
  // separate *.storage.supabase.co hostname is used for resumable TUS.
  const storageHost = new URL(storageOrigin).hostname;
  const projectApiHost = storageHost.replace(/\.storage\.supabase\.co$/i, '.supabase.co');
  const projectApiOrigin = 'https://' + projectApiHost;
  const signedPutApiCors = await preflight(
    'signed PUT on project API origin',
    '/storage/v1/object/upload/sign/site-media/staging/cors-preflight-check.jpg',
    'PUT',
    'content-type',
    projectApiOrigin,
  );
  check('Supabase CORS permits signed PUT on the exact signed-URL origin',
    signedPutApiCors.allowed, signedPutApiCors.detail);

  // The previous Production asset sent this extra header. Keep this result
  // informational: the fixed client no longer requires Cache-Control.
  const legacyCors = await preflight('legacy signed PUT', uploadPath, 'PUT', 'content-type,cache-control');
  note('legacy Cache-Control preflight', legacyCors.allowed ? 'allowed' : 'not allowed — removed from client');

  const tusPath = '/storage/v1/upload/resumable/sign';
  const tusCreateCors = await preflight('signed TUS create', tusPath, 'POST',
    'tus-resumable,upload-length,upload-metadata,x-signature');
  check('Supabase CORS permits signed TUS creation headers', tusCreateCors.allowed, tusCreateCors.detail);

  const tusPatchCors = await preflight('signed TUS PATCH', tusPath, 'PATCH',
    'tus-resumable,upload-offset,content-type,x-signature');
  check('Supabase CORS permits signed TUS PATCH headers', tusPatchCors.allowed, tusPatchCors.detail);

  const tusHeadCors = await preflight('signed TUS HEAD', tusPath, 'HEAD',
    'tus-resumable,x-signature');
  check('Supabase CORS permits signed TUS HEAD headers', tusHeadCors.allowed, tusHeadCors.detail);
} else {
  note('Supabase Storage CORS', 'not tested; SUPABASE_STORAGE_ORIGIN is not configured');
}

// 6. Serverless uploads must not silently fall back to ephemeral /uploads.
const noUpload = await probe('GET', '/uploads/images/does-not-exist.png');
check('unknown /uploads path is 404', noUpload.status === 404, String(noUpload.status));

// 6. Installer must remain locked.
const install = await probe('GET', '/php/install');
note('installer page status', String(install.status));
if (targetIsLive) {
  check('installer page is locked or unavailable', install.status === 404
    || (install.status === 200 && /\u0642\u0641\u0644\s*\u0634\u062f\u0647/.test(install.body)),
  String(install.status));
} else {
  note('installer page is locked or unavailable', 'skipped (local dev harness: installer safety is exercised by the regular battery)');
}

const failed = results.filter((item) => !item.ok);
console.log(`\n=== ${results.length - failed.length}/${results.length} probe checks passed ===`);
if (failed.length) console.log('FAILED:\n - ' + failed.map((item) => `${item.label} (${item.detail})`).join('\n - '));
const report = {
  base,
  status: failed.length ? 'failed' : 'passed',
  passed: results.length - failed.length,
  total: results.length,
  requests: requestCount,
  wafHits,
  info,
};
console.log(JSON.stringify(report));
await api.dispose();
process.exit(failed.length ? 1 : 0);
