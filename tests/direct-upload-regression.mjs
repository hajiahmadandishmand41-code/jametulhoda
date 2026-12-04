/**
 * Regression test for the direct-upload / image-optimizer submit race.
 * Real browser scripts run with mobile emulation and a fake TUS server.
 */
import { chromium } from '@playwright/test';
import fs from 'node:fs';

const directScript = fs.readFileSync(new URL('../assets/js/supabase-direct-upload.js', import.meta.url), 'utf8');
if (!directScript.includes("xhr.upload.addEventListener('progress'")) {
  throw new Error('XHR upload progress listener is required for signed PUT and TUS PATCH.');
}
const optimizeScript = fs.readFileSync(new URL('../assets/js/upload-optimize.js', import.meta.url), 'utf8');
const fixtureVideo = fs.readFileSync(new URL('./fixtures/video.mp4', import.meta.url));
const limit = 4.5 * 1024 * 1024;
const largeVideo = Buffer.concat([fixtureVideo, Buffer.alloc(Math.max(0, 13 * 1024 * 1024 - fixtureVideo.length), 0x41)]);
const smallVideo = Buffer.from(fixtureVideo);
const expectedFileCount = 2;
const appOrigin = 'http://jhd-upload.test';
const storageOrigin = 'https://test-project.storage.supabase.co';
// Signed REST uploads use the configured Supabase project API origin; TUS
// resumable uploads use the dedicated storage hostname.
const signedPutOrigin = 'https://test-project.supabase.co';
const endpoint = storageOrigin + '/storage/v1/upload/resumable/sign';
let grantSequence = 0;
let failureMode = '';
let signedPutAttempts = 0;
let abortedSignedPutAttempts = 0;
let signedPutNetworkOnceUsed = false;
let uploadSequence = 0;
let abortedPatchAttempts = 0;
let patchNetworkOnceUsed = false;
const grants = new Map();
const uploads = new Map();
const storedObjects = new Map();
const finalizedPaths = new Set();
const appPosts = [];
let formSnapshotAtSave = null;
const prematureSaves = [];
const signedPutRequestHeaders = [];
const signedPutURLs = [];

const check = (label, ok, detail = '') => {
  console.log((ok ? 'PASS ' : 'FAIL ') + label + (detail ? ' — ' + detail : ''));
  if (!ok) throw new Error(label + (detail ? ': ' + detail : ''));
};


const corsHeaders = {
  'access-control-allow-origin': appOrigin,
  'access-control-allow-methods': 'POST,PUT,PATCH,HEAD,OPTIONS',
  'access-control-allow-headers': 'Tus-Resumable,Upload-Length,Upload-Metadata,x-signature,Upload-Offset,Content-Type',
  'access-control-expose-headers': 'Location,Upload-Offset,Tus-Resumable',
  'cache-control': 'no-store',
};

check('fake Supabase CORS policy allows only the headers required by direct uploads',
  ['content-type','x-signature','tus-resumable','upload-length','upload-metadata','upload-offset'].every((required) => corsHeaders['access-control-allow-headers'].split(',').some((name) => name.trim().toLowerCase() === required))
    && !corsHeaders['access-control-allow-headers'].split(',').some((name) => name.trim().toLowerCase() === 'cache-control'));


const browser = await chromium.launch({ headless: true, executablePath: process.env.BROWSER_EXECUTABLE || undefined, args: ['--no-sandbox'] });
try {
  const context = await browser.newContext({
    isMobile: true,
    hasTouch: true,
    viewport: { width: 390, height: 844 },
  });
  const page = await context.newPage();
  await page.addInitScript(() => {
    window.__jhdTestSubmitEvents = [];
    document.addEventListener('submit', (event) => {
      const form = event.target;
      const row = {
        at: Date.now(),
        action: form && form.action,
        directBusy: form && form.dataset.jhdDirectBusy || '',
        directReady: form && form.dataset.jhdDirectReady || '',
        optimizerBusy: form && form.dataset.uploadOptimizing || '',
        optimizerDone: form && form.dataset.uploadOptimized || '',
        fileBytes: form ? Array.from(form.querySelectorAll('input[type="file"]')).flatMap((input) => Array.from(input.files || []).map((file) => file.size)) : [],
        submitter: event.submitter ? (event.submitter.name || event.submitter.textContent || event.submitter.tagName) : ''
      };
      window.__jhdTestSubmitEvents.push(row);
      queueMicrotask(() => { row.defaultPreventedAfterDispatch = event.defaultPrevented; });
    }, true);
  });

  const browserDiagnostics = [];
  page.on('pageerror', (error) => browserDiagnostics.push('pageerror: ' + error.message));
  page.on('requestfailed', (request) => browserDiagnostics.push('requestfailed: ' + request.method() + ' ' + request.url() + ' ' + (request.failure()?.errorText || '')));
  page.on('response', (response) => {
    if (response.status() >= 400) browserDiagnostics.push('HTTP ' + response.status() + ' ' + response.request().method() + ' ' + response.url());
  });


  await page.route(signedPutOrigin + '/**', async (route) => {
    const req = route.request();
    const url = new URL(req.url());
    const headers = req.headers();
    if (req.method() === 'OPTIONS') return route.fulfill({ status: 204, headers: corsHeaders, body: '' });
    if (req.method() !== 'PUT' || !url.pathname.startsWith('/storage/v1/object/upload/sign/site-media/')) {
      return route.fulfill({ status: 404, headers: corsHeaders, body: 'not found' });
    }
    signedPutAttempts++;
    signedPutURLs.push(req.url());
    signedPutRequestHeaders.push(headers);
    const path = url.pathname.slice('/storage/v1/object/upload/sign/site-media/'.length);
    const grant = grants.get(path);
    const bytes = req.postDataBuffer() || Buffer.alloc(0);
    const contentType = String(headers['content-type'] || '').toLowerCase();
    if (!grant || url.searchParams.get('token') !== grant.token
        || bytes.length !== grant.size || contentType !== String(grant.mime).toLowerCase()) {
      return route.fulfill({ status: 403, headers: corsHeaders, body: 'invalid signed PUT grant or raw binary body' });
    }
    if (failureMode === 'signed-put-network-before-store-once' && !signedPutNetworkOnceUsed) {
      signedPutNetworkOnceUsed = true;
      abortedSignedPutAttempts++;
      return route.abort('failed');
    }
    storedObjects.set(path, { size: bytes.length, data: bytes, kind: grant.kind, mode: 'signed-put', chunks: [] });
    if (failureMode === 'signed-put-network-after-store-once' && !signedPutNetworkOnceUsed) {
      signedPutNetworkOnceUsed = true;
      abortedSignedPutAttempts++;
      return route.abort('failed');
    }
    return route.fulfill({ status: 200, headers: { ...corsHeaders, 'content-type': 'application/json' }, body: JSON.stringify({ Key: path }) });
  });

  await page.route(storageOrigin + '/**', async (route) => {
    const req = route.request();
    const url = new URL(req.url());
    const headers = req.headers();

    if (req.method() === 'OPTIONS') {
      return route.fulfill({ status: 204, headers: corsHeaders, body: '' });
    }

    if (url.pathname === '/storage/v1/upload/resumable/sign' && req.method() === 'POST') {
      if(failureMode==='storage') return route.fulfill({status:403,headers:corsHeaders,body:'quota or policy rejected upload'});
      const metadata = {};
      for (const item of (headers['upload-metadata'] || '').split(',')) {
        const parts = item.split(' ');
        if (parts.length >= 2) {
          try { metadata[parts[0]] = Buffer.from(parts.slice(1).join(' '), 'base64').toString('utf8'); } catch {}
        }
      }
      const grant = grants.get(metadata.objectName);
      if (!grant || headers['x-signature'] !== grant.token || Number(headers['upload-length']) !== grant.size) {
        return route.fulfill({ status: 403, headers: corsHeaders, body: 'invalid signed grant' });
      }
      const uploadId = String(++uploadSequence);
      uploads.set(uploadId, { path: metadata.objectName, size: grant.size, offset: 0, bytes: 0, patches: [] });
      const resumableKey = Buffer.from(metadata.bucketName + '/' + metadata.objectName).toString('base64url');
      return route.fulfill({
        status: 201,
        headers: { ...corsHeaders, 'tus-resumable': '1.0.0', location: endpoint + '/' + resumableKey + '/' + uploadId },
        body: '',
      });
    }

    const uploadMatch = url.pathname.match(/\/storage\/v1\/upload\/resumable\/sign\/[^/]+\/(\d+)$/);
    if (uploadMatch && req.method() === 'PATCH') {
      if (failureMode === 'patch-network') {
        abortedPatchAttempts++;
        return route.abort('failed');
      }
      const upload = uploads.get(uploadMatch[1]);
      const offset = Number(headers['upload-offset']);
      const chunk = req.postDataBuffer() || Buffer.alloc(0);
      if (!upload || offset !== upload.offset || chunk.length < 1 || upload.offset + chunk.length > upload.size) {
        return route.fulfill({ status: 409, headers: corsHeaders, body: 'invalid offset' });
      }
      // Simulate the dangerous mobile case: Storage commits the chunk, but the
      // response is lost before the browser receives the new Upload-Offset.
      upload.offset += chunk.length;
      upload.bytes += chunk.length;
      upload.patches.push(chunk.length);
      if (failureMode === 'patch-network-once' && !patchNetworkOnceUsed) {
        patchNetworkOnceUsed = true;
        abortedPatchAttempts++;
        return route.abort('failed');
      }
      return route.fulfill({
        status: 204,
        headers: { ...corsHeaders, 'tus-resumable': '1.0.0', 'upload-offset': String(upload.offset) },
        body: '',
      });
    }

    if (uploadMatch && req.method() === 'HEAD') {
      const upload = uploads.get(uploadMatch[1]);
      return route.fulfill({
        status: upload ? 200 : 404,
        headers: { ...corsHeaders, 'tus-resumable': '1.0.0', 'upload-offset': String(upload ? upload.offset : 0), 'upload-length': String(upload ? upload.size : 0) },
        body: '',
      });
    }

    return route.fulfill({ status: 404, headers: corsHeaders, body: 'not found' });
  });

  await page.route(appOrigin + '/**', async (route) => {
    const req = route.request();
    const url = new URL(req.url());

    if (url.pathname === '/assets/js/supabase-direct-upload.js') {
      return route.fulfill({ status: 200, contentType: 'application/javascript; charset=utf-8', body: directScript });
    }
    if (url.pathname === '/assets/js/upload-optimize.js') {
      return route.fulfill({ status: 200, contentType: 'application/javascript; charset=utf-8', body: optimizeScript });
    }
    if (url.pathname === '/admin/test' && req.method() === 'GET') {
      const html = '<!doctype html><html lang="fa" dir="rtl"><head>' +
        '<meta name="viewport" content="width=device-width,initial-scale=1">' +
        '<script src="/assets/js/supabase-direct-upload.js"></script>' +
        '<script defer src="/assets/js/upload-optimize.js"></script></head><body>' +
        '<form action="/admin/save" method="post" enctype="multipart/form-data">' +
        '<input type="hidden" name="csrf_token" value="test-csrf-token-with-more-than-twenty-characters">' +
        '<label>ویدیوها <input type="file" name="video_files[]" accept="video/*" multiple></label>' +
        '<label>پیوست‌ها <input type="file" name="attachment_files[]" accept="*/*" multiple></label>' +
        '<button type="submit">ذخیره</button></form></body></html>';
      return route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: html });
    }
    if (url.pathname === '/admin/storage/direct' && req.method() === 'POST') {
      const form = new URLSearchParams(req.postData() || '');
      if (form.get('csrf_token') !== 'test-csrf-token-with-more-than-twenty-characters') {
        return route.fulfill({ status: 403, contentType: 'application/json', body: JSON.stringify({ ok: false, error: 'invalid CSRF' }) });
      }
      if (form.get('action') === 'sign') {
        const path = 'staging/direct-' + (++grantSequence) + '.' + (form.get('name') || '').split('.').pop();
        const grant = {
          path: path,
          size: Number(form.get('size')),
          token: 'signed-token-' + grantSequence,
          bucket: 'site-media',
          kind: form.get('kind'),
          name: form.get('name'),
          mime: form.get('kind') === 'file' ? 'application/octet-stream' : (form.get('mime') || 'application/octet-stream'),
        };
        grants.set(path, grant);
        return route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify({ ok: true, ...grant, signed_url:signedPutOrigin+'/storage/v1/object/upload/sign/site-media/'+grant.path+'?token='+encodeURIComponent(grant.token), tus_endpoint: endpoint, public_url: 'https://test-project.supabase.co/storage/v1/object/public/site-media/' + path }),
        });
      }
      if (form.get('action') === 'finalize') {
        if(failureMode==='finalize') return route.fulfill({status:422,contentType:'application/json',body:JSON.stringify({ok:false,error:'remote file not confirmed'})});
        const path = form.get('path');
        const grant = grants.get(path);
        const upload = Array.from(uploads.values()).find((item) => item.path === path);
        const signedObject = storedObjects.get(path);
        const size = Number(form.get('size'));
        if (!grant || size !== grant.size
            || (signedObject && signedObject.size !== grant.size)) {
          return route.fulfill({ status: 422, contentType: 'application/json', body: JSON.stringify({ ok: false, error: 'file metadata does not match its grant' }) });
        }
        if (!signedObject && !upload) {
          return route.fulfill({ status: 404, contentType: 'application/json', body: JSON.stringify({ ok: false, error: 'remote object not found' }) });
        }
        if (!signedObject && upload.offset !== grant.size) {
          return route.fulfill({ status: 422, contentType: 'application/json', body: JSON.stringify({ ok: false, error: 'file not completely stored' }) });
        }
        if (!signedObject) {
          storedObjects.set(path, { size: size, kind: grant.kind, mode: 'tus', chunks: upload.patches.slice() });
        }
        finalizedPaths.add(path);
        return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ ok: true, path: path, size: size }) });
      }
      return route.fulfill({ status: 400, contentType: 'application/json', body: JSON.stringify({ ok: false, error: 'unknown action' }) });
    }
    if (url.pathname === '/admin/save' && req.method() === 'POST') {
      // Do not evaluate the page from inside a navigation request route.
      // The browser is waiting for this route to reply; awaiting page.evaluate()
      // here can deadlock the navigation and exhaust the entire Actions job.
      const body = req.postDataBuffer() || Buffer.alloc(0);
      const bodyText = body.toString('latin1');
      formSnapshotAtSave = {
        method: req.method(),
        path: url.pathname,
        contentType: req.headers()['content-type'] || '',
        bytes: body.length,
        fieldNames: Array.from(bodyText.matchAll(/name="([^"]+)"/g), (match) => match[1]),
      };
      appPosts.push({
        path: url.pathname,
        bytes: body.length,
        containsLargeName: bodyText.includes('filename="large-video.mp4"'),
        containsSmallName: bodyText.includes('filename="small-video.mp4"'),
        containsOnlySmallName: bodyText.includes('filename="only-small.mp4"'),
        containsOnlySmallBytes: body.includes(smallVideo),
        containsGenericName: bodyText.includes('filename="backup.7z"'),
        directVideoPathCount: (bodyText.match(/name="jhd_direct\[video_files\]\[\]"/g) || []).length,
        directAttachmentPathCount: (bodyText.match(/name="jhd_direct\[attachment_files\]\[\]"/g) || []).length,
        directPathCount: (bodyText.match(/name="jhd_direct\[[^\]]+\]\[\]"/g) || []).length,
        fieldNames: Array.from(bodyText.matchAll(/name="([^"]+)"/g), (match) => match[1]),
      });
      const submittedPaths = Array.from(bodyText.matchAll(/name="jhd_direct\[[^\]]+\]\[\]"\r?\n\r?\n([^\r\n]+)/g), (match) => match[1].trim());
      const allSubmittedPathsFinalized = submittedPaths.length > 0
        && submittedPaths.length === appPosts[appPosts.length - 1].directPathCount
        && submittedPaths.every((path) => finalizedPaths.has(path));
      // Small single-file forms intentionally retain the established server-
      // side PHP multipart path. Large aggregate payloads must use direct paths.
      const nativeSmallUpload = submittedPaths.length === 0
        && body.length < limit
        && bodyText.includes('filename="only-small.mp4"')
        && body.includes(smallVideo);
      if (!allSubmittedPathsFinalized && !nativeSmallUpload) prematureSaves.push({
        bytes: body.length,
        submittedPaths: submittedPaths,
        finalizedCount: finalizedPaths.size,
      });
      if (body.length > limit) {
        return route.fulfill({ status: 413, contentType: 'text/html; charset=utf-8', body: '<h1>413 Payload Too Large</h1>' });
      }
      if (!allSubmittedPathsFinalized && !nativeSmallUpload) {
        return route.fulfill({ status: 409, contentType: 'text/html; charset=utf-8', body: '<h1>submitted before upload finished</h1>' });
      }
      return route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: '<h1 id="saved">saved</h1>' });
    }

    return route.fulfill({ status: 404, contentType: 'text/plain', body: 'not found' });
  });

  const pendingLargePosts = [];
  page.on('request', (request) => {
    if (request.method() !== 'POST') return;
    try {
      if (new URL(request.url()).origin !== appOrigin) return;
    } catch { return; }
    const body = request.postDataBuffer();
    if (body && body.length > limit) pendingLargePosts.push({ url: request.url(), bytes: body.length });
  });

  await page.goto(appOrigin + '/admin/test');
  const wasMultipleInput = (await page.locator('input[name="video_files[]"]').getAttribute('multiple')) !== null;
  await page.locator('input[name="video_files[]"]').setInputFiles([
    { name: 'large-video.mp4', mimeType: 'video/mp4', buffer: largeVideo },
    { name: 'small-video.mp4', mimeType: 'video/mp4', buffer: smallVideo },
  ]);
  check('mobile browser test uses a video larger than Vercel body cap', largeVideo.length > limit, String(largeVideo.length) + ' bytes');
  await page.locator('button[type="submit"]').click();
  try {
    await page.locator('#saved').waitFor({ timeout: 30000 });
  } catch (error) {
    const status = await page.locator('[data-jhd-direct-status-global]').innerText().catch(() => '(no upload status panel)');
    throw new Error('Direct upload browser regression did not complete. Status: ' + status.slice(0, 2000) + '; network: ' + browserDiagnostics.slice(-30).join(' | ') + '; submits: ' + JSON.stringify(await page.evaluate(() => window.__jhdTestSubmitEvents || [])) + '; formAtSave: ' + JSON.stringify(formSnapshotAtSave) + '; appPosts: ' + JSON.stringify(appPosts) + '; prematureSaves: ' + JSON.stringify(prematureSaves) + '; finalized: ' + JSON.stringify(Array.from(finalizedPaths)) + '; uploads: ' + JSON.stringify(Array.from(uploads.entries())) + '; original: ' + error.message);
  }

  check('all selected files were uploaded directly and finalized', storedObjects.size === expectedFileCount, storedObjects.size + '/' + expectedFileCount);
  check('13 MiB video was stored in fake Supabase object store', storedObjects.get('staging/direct-1.mp4')?.size === largeVideo.length, String(largeVideo.length) + ' bytes');
  check('the small second selection also avoided Vercel multipart', storedObjects.get('staging/direct-2.mp4')?.size === smallVideo.length, String(smallVideo.length) + ' bytes');
  check('no application request crossed the 4.5 MiB cap', pendingLargePosts.length === 0, String(pendingLargePosts.length) + ' oversized app POST(s)');
  check('final form payload stayed below 4.5 MiB', appPosts.length === 1 && appPosts[0].bytes < limit, String(appPosts[0] ? appPosts[0].bytes : 0) + ' bytes');
  check('final form contains both staging paths but neither original file', appPosts.length === 1 && appPosts[0].directPathCount === expectedFileCount && !appPosts[0].containsLargeName && !appPosts[0].containsSmallName, JSON.stringify(appPosts[0] || {}));
  check('save was not submitted while TUS upload was incomplete', prematureSaves.length === 0, String(prematureSaves.length) + ' early submit(s)');
  check('TUS actually transferred the full file lengths by chunks', Array.from(uploads.values()).every((item) => item.offset === item.size && item.bytes === item.size && item.patches.length > 0), JSON.stringify(Array.from(uploads.values()).map((u) => ({ path: u.path, size: u.size, chunks: u.patches }))));
  check('signed PUT uses the configured Supabase project API host and REST path', signedPutURLs.length === 1
    && new URL(signedPutURLs[0]).origin === signedPutOrigin
    && new URL(signedPutURLs[0]).pathname.startsWith('/storage/v1/object/upload/sign/site-media/'),
    JSON.stringify(signedPutURLs));
  check('test covers multi-file input on a mobile viewport', wasMultipleInput && page.viewportSize()?.width === 390, 'multiple + 390px viewport');
  console.log('\nDirect upload regression: ' + storedObjects.size + '/' + expectedFileCount + ' files stored; final request ' + (appPosts[0] ? appPosts[0].bytes : 0) + ' bytes.');

  // A lone file below 3.5 MiB stays on the established server-side
  // multipart upload route. Multi-file aggregates above the threshold remain direct.
  const grantsBeforeSmallOnly = grantSequence;
  const putsBeforeSmallOnly = signedPutAttempts;
  await page.goto(appOrigin + '/admin/test');
  await page.locator('input[name="video_files[]"]').setInputFiles({
    name: 'only-small.mp4', mimeType: 'video/mp4', buffer: smallVideo,
  });
  await page.locator('button[type="submit"]').click();
  await page.locator('#saved').waitFor({ timeout: 30000 });
  check('a lone small file stays on the established PHP multipart upload path',
    signedPutAttempts === putsBeforeSmallOnly
      && grantSequence === grantsBeforeSmallOnly
      && appPosts.length === 2
      && appPosts[1].directPathCount === 0
      && appPosts[1].containsOnlySmallName
      && appPosts[1].containsOnlySmallBytes
      && appPosts[1].bytes < limit,
    JSON.stringify(appPosts[1] || {}));
  check('small-only native upload does not create a browser direct-upload grant',
    grantSequence === grantsBeforeSmallOnly && storedObjects.size === expectedFileCount);

  // If TUS cannot send its first chunk and Storage confirms offset zero,
  // the browser safely falls back to the signed PUT URL.
  failureMode = 'patch-network';
  const fallbackPath = 'staging/direct-' + (grantSequence + 1) + '.mp4';
  const putsBeforeFallback = signedPutAttempts;
  const abortsBeforeFallback = abortedPatchAttempts;
  await page.goto(appOrigin + '/admin/test');
  await page.locator('input[name="video_files[]"]').setInputFiles({
    name: 'large-video.mp4', mimeType: 'video/mp4', buffer: largeVideo,
  });
  await page.locator('button[type="submit"]').click();
  await page.locator('#saved').waitFor({ timeout: 180000 });
  check('TUS network failure at byte zero falls back to signed direct PUT',
    abortedPatchAttempts > abortsBeforeFallback
      && signedPutAttempts === putsBeforeFallback + 1
      && storedObjects.get(fallbackPath)?.mode === 'signed-put'
      && storedObjects.get(fallbackPath)?.size === largeVideo.length);
  failureMode = 'patch-network-once';
  const retryPath = 'staging/direct-' + (grantSequence + 1) + '.mp4';
  const abortsBeforeRetry = abortedPatchAttempts;
  const putsBeforeRetry = signedPutAttempts;
  await page.goto(appOrigin + '/admin/test');
  await page.locator('input[name="video_files[]"]').setInputFiles({
    name: 'large-video.mp4', mimeType: 'video/mp4', buffer: largeVideo,
  });
  await page.locator('button[type="submit"]').click();
  await page.locator('#saved').waitFor({ timeout: 180000 });
  check('transient TUS PATCH network failure resumes from server offset without restarting',
    abortedPatchAttempts === abortsBeforeRetry + 1
      && signedPutAttempts === putsBeforeRetry
      && storedObjects.get(retryPath)?.mode === 'tus'
      && storedObjects.get(retryPath)?.size === largeVideo.length);
  check('TUS recovery does not write the committed first chunk twice',
    JSON.stringify(storedObjects.get(retryPath)?.chunks || [])
      === JSON.stringify([6 * 1024 * 1024, 6 * 1024 * 1024, 1 * 1024 * 1024]),
    JSON.stringify(storedObjects.get(retryPath)?.chunks || []));
  failureMode = '';

  // Unknown formats such as ZIP/7Z/XLSX must also upload directly and be
  // represented by a verified Storage path, never sent as multipart bytes.
  const genericBytes = Buffer.concat([Buffer.from('7z\xBC\xAF\x27\x1C\x00\x04\x00', 'binary'), Buffer.alloc(4 * 1024 * 1024, 0x41)]);
  const genericPath = 'staging/direct-' + (grantSequence + 1) + '.7z';
  await page.goto(appOrigin + '/admin/test');
  await page.locator('input[name="attachment_files[]"]').setInputFiles({
    name: 'backup.7z', mimeType: 'application/x-7z-compressed', buffer: genericBytes,
  });
  await page.locator('button[type="submit"]').click();
  await page.locator('#saved').waitFor({ timeout: 180000 });
  check('an unknown .7z file receives the generic file grant',
    grants.get(genericPath)?.kind === 'file' && grants.get(genericPath)?.mime === 'application/octet-stream');
  check('an unknown .7z file is stored directly as an inert download',
    storedObjects.get(genericPath)?.mode === 'signed-put'
      && storedObjects.get(genericPath)?.kind === 'file'
      && storedObjects.get(genericPath)?.size === genericBytes.length
      && Buffer.compare(storedObjects.get(genericPath)?.data || Buffer.alloc(0), genericBytes) === 0);
  check('generic attachment submit contains only its verified path',
    appPosts.length === 5 && appPosts[4].directAttachmentPathCount === 1
      && appPosts[4].directVideoPathCount === 0 && !appPosts[4].containsGenericName);
  const signedPutHeaders = signedPutRequestHeaders[signedPutRequestHeaders.length - 1] || {};
  check('signed PUT sends exact raw file bytes with server-declared MIME and avoids unnecessary CORS headers',
    String(signedPutHeaders['content-type'] || '').toLowerCase() === 'application/octet-stream'
      && !('cache-control' in signedPutHeaders)
      && !String(signedPutHeaders['content-type'] || '').toLowerCase().startsWith('multipart/form-data;'),
    JSON.stringify(signedPutHeaders));

  // A mobile browser can lose the PUT response after Storage has already saved
  // the object. The client must verify before retrying, not create a duplicate.
  const recoveredPhotoBytes = Buffer.concat([Buffer.from('signed photo bytes after lost response'), Buffer.alloc(4 * 1024 * 1024, 0x42)]);
  const recoveredPhotoPath = 'staging/direct-' + (grantSequence + 1) + '.jpg';
  const putsBeforeLostResponse = signedPutAttempts;
  const abortsBeforeLostResponse = abortedSignedPutAttempts;
  failureMode = 'signed-put-network-after-store-once';
  signedPutNetworkOnceUsed = false;
  await page.goto(appOrigin + '/admin/test');
  await page.locator('input[name="attachment_files[]"]').setInputFiles({
    name: 'recovered-photo.jpg', mimeType: 'image/jpeg', buffer: recoveredPhotoBytes,
  });
  await page.locator('button[type="submit"]').click();
  await page.locator('#saved').waitFor({ timeout: 180000 });
  check('signed PUT response loss after Storage commit is recovered by server verification',
    abortedSignedPutAttempts === abortsBeforeLostResponse + 1
      && signedPutAttempts === putsBeforeLostResponse + 1
      && storedObjects.get(recoveredPhotoPath)?.size === recoveredPhotoBytes.length
      && finalizedPaths.has(recoveredPhotoPath)
      && appPosts.length === 6);

  // If the first PUT demonstrably did not create an object, one retry with the
  // same signed URL is safe. No new grant/path is minted for this recovery.
  const retriedPhotoBytes = Buffer.concat([Buffer.from('signed photo bytes retry after confirmed 404'), Buffer.alloc(4 * 1024 * 1024, 0x43)]);
  const retriedPhotoPath = 'staging/direct-' + (grantSequence + 1) + '.jpg';
  const putsBeforeSafeRetry = signedPutAttempts;
  const abortsBeforeSafeRetry = abortedSignedPutAttempts;
  failureMode = 'signed-put-network-before-store-once';
  signedPutNetworkOnceUsed = false;
  await page.goto(appOrigin + '/admin/test');
  await page.locator('input[name="attachment_files[]"]').setInputFiles({
    name: 'retried-photo.jpg', mimeType: 'image/jpeg', buffer: retriedPhotoBytes,
  });
  await page.locator('button[type="submit"]').click();
  await page.locator('#saved').waitFor({ timeout: 180000 });
  check('signed PUT retries once only after Storage confirms the object is absent',
    abortedSignedPutAttempts === abortsBeforeSafeRetry + 1
      && signedPutAttempts === putsBeforeSafeRetry + 2
      && storedObjects.get(retriedPhotoPath)?.size === retriedPhotoBytes.length
      && finalizedPaths.has(retriedPhotoPath)
      && appPosts.length === 7);
  failureMode = '';

  const putsBeforeRejectedCases = signedPutAttempts;
  for(const mode of ['storage','finalize']) {
    failureMode=mode;
    const postsBefore=appPosts.length;
    await page.goto(appOrigin+'/admin/test');
    await page.locator('input[name="video_files[]"]').setInputFiles([{name:'retry-video.mp4',mimeType:'video/mp4',buffer:largeVideo}]);
    await page.locator('button[type="submit"]').click();
    await page.locator('[data-jhd-direct-status-global].alert-danger').waitFor();
    check(mode+' failure never submits content',appPosts.length===postsBefore);
    check(mode+' failure retains selected file and permits retry',await page.locator('input[name="video_files[]"]').evaluate(el=>el.files.length===1) && await page.locator('button[type="submit"]').isEnabled());
    check(mode+' failure never pretends file verification succeeded',await page.locator('input[name^="jhd_direct"]').count()===0);
  }
  check('policy/quota rejection never triggers signed PUT fallback', signedPutAttempts === putsBeforeRejectedCases);
  await context.close();
} finally {
  await browser.close();
}
