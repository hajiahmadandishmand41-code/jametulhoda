/* Supabase direct/resumable upload bridge for the PHP admin forms. */
(function () {
  'use strict';

  // Keep ordinary files on the established PHP -> Supabase upload path.
  // Only aggregate form payloads above this Vercel-safe threshold are moved
  // to browser-to-Storage upload, avoiding the 4.5 MiB serverless body limit.
  var DIRECT_THRESHOLD = 3.5 * 1024 * 1024;
  var CHUNK_SIZE = 6 * 1024 * 1024;
  var verifiedFiles = new WeakMap();
  // The signed staging grant per File object, so a confirmed transfer can be
  // recovered even when the verification request itself failed.
  var pendingGrants = new WeakMap();
  var csrfSelector = 'input[type="hidden"][name="csrf_token"], input[type="hidden"][name="_token"]';

  function csrfValue(formData) {
    if (formData) {
      var found = '';
      formData.forEach(function (value, key) {
        if (!found && typeof value === 'string' && /token|csrf/i.test(key) && value.length >= 20) found = value;
      });
      if (found) return found;
    }
    var input = document.querySelector(csrfSelector);
    if (input && input.value) return input.value;
    return csrfCache || '';
  }

  function kindForInput(input, file) {
    var ext = (file && file.name ? file.name.split('.').pop() : '').toLowerCase();
    if (['jpg','jpeg','png','gif','webp','avif'].indexOf(ext) >= 0) return 'image';
    if (['mp3','ogg','wav','m4a'].indexOf(ext) >= 0) return 'audio';
    if (['mp4','webm','mov','mkv'].indexOf(ext) >= 0) return 'video';
    if (ext === 'pdf') return 'pdf';
    if (['doc','docx'].indexOf(ext) >= 0) return 'word';
    // Any other extension (ZIP, CSV, XLSX, PPTX, TXT, etc.) is a file download.
    return 'file';
  }

  function activeFiles(form) {
    var entries = [];
    var total = 0;
    form.querySelectorAll('input[type="file"]').forEach(function (input) {
      if (input.disabled || !input.name) return;
      Array.prototype.forEach.call(input.files || [], function (file) {
        if (!file || !file.name || file.size < 1) return;
        entries.push({ input: input, file: file });
        total += file.size;
      });
    });
    return { entries: entries, total: total };
  }

  function absolutePath(path) {
    return String(path || '').replace(/^\/+/, '');
  }

  /*
   * Persist a refreshed CSRF token everywhere it is read from, so a rotation in
   * another tab (or a session refreshed during an upload) does not make the
   * next file fail. Without this a parallel batch could die half way.
   */
  function rememberCsrf(token) {
    if (!token || typeof token !== 'string') return;
    document.querySelectorAll(csrfSelector).forEach(function (input) { input.value = token; });
    csrfCache = token;
  }
  var csrfCache = '';

  /** True when the server answered "your token rotated, retry with this one". */
  function rotatedCsrf(response, data) {
    return !!data && data.retry === true && typeof data.csrf_token === 'string' && data.csrf_token !== '';
  }

  /*
   * Parallel uploads still upload their bytes in parallel, but they ask the
   * server for a grant one at a time. A grant request reads and writes the
   * session row, so a burst of them from one browser queues on that row anyway
   * — serialising here makes the wait predictable instead of letting requests
   * pile up, time out and look like random failures.
   */
  var grantQueue = Promise.resolve();
  function serialisedGrant(task) {
    var run = grantQueue.then(task, task);
    grantQueue = run.catch(function () {});
    return run;
  }

  async function sign(file, kind, csrf) {
    var body = new URLSearchParams();
    body.set('action', 'sign');
    var token = csrf || csrfValue();
    if (token) body.set('csrf_token', token);
    body.set('name', file.name);
    body.set('size', String(file.size));
    body.set('mime', file.type || 'application/octet-stream');
    body.set('kind', kind);
    var send = function (payload) {
      return fetch('/admin/storage/direct', {
        method: 'POST',
        credentials: 'same-origin',
        headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
        body: payload
      }).then(function (response) {
        return response.json().catch(function(){ return {}; }).then(function (data) {
          return {response: response, data: data};
        });
      });
    };
    var attempt = await serialisedGrant(function () { return send(body.toString()); });
    if (rotatedCsrf(attempt.response, attempt.data)) {
      // The session issued a new token: adopt it and retry this file silently.
      rememberCsrf(attempt.data.csrf_token);
      body.set('csrf_token', attempt.data.csrf_token);
      attempt = await serialisedGrant(function () { return send(body.toString()); });
    }
    var r = attempt.response, data = attempt.data;
    if (!r.ok || !data.ok) throw new Error(data.error || 'دریافت مجوز آپلود مستقیم ناموفق بود.');
    if (!data.token || !data.path || !data.bucket) {
      throw new Error('مجوز Storage ناقص است؛ فایل ارسال نشد.');
    }
    if (!data.tus_endpoint && !data.signed_url) {
      throw new Error('مجوز Storage ناقص است؛ فایل ارسال نشد.');
    }
    return data;
  }

  function b64(s) {
    return btoa(unescape(encodeURIComponent(s)));
  }

  /**
   * One-shot signed upload: the browser hands the whole file to Storage in a
   * single PUT against the signed URL the server issued.
   *
   * This is the documented fallback for the resumable route. It is also the
   * only path that is safe on Vercel for a large file, because the bytes go
   * straight from the browser to Storage and never touch the function's
   * request body.
   */
  function xhrUploadRequest(url, options, file, onProgress, baseOffset) {
    return new Promise(function(resolve,reject) {
      var xhr=new XMLHttpRequest();
      xhr.open(options.method||'GET',url,true);
      Object.keys(options.headers||{}).forEach(function(name){xhr.setRequestHeader(name,options.headers[name]);});
      if(xhr.upload&&typeof onProgress==='function')xhr.upload.addEventListener('progress',function(event){
        if(!event.lengthComputable||event.total<1)return;
        var bodySize=options.body&&typeof options.body.size==='number'?options.body.size:file.size;
        var bytes=Math.min(bodySize,Math.round(event.loaded/event.total*bodySize));
        onProgress(Math.min(file.size,(baseOffset||0)+bytes),file.size);
      });
      xhr.onload=function(){resolve({ok:xhr.status>=200&&xhr.status<300,status:xhr.status,
        headers:{get:function(name){return xhr.getResponseHeader(name);}},
        text:function(){return Promise.resolve(xhr.responseText||'');}});};
      xhr.onerror=function(){reject(new TypeError('Storage network request failed.'));};
      xhr.onabort=function(){reject(new TypeError('Storage upload was interrupted.'));};
      try{xhr.send(options.body===undefined?null:options.body);}catch(error){reject(error);}
    });
  }

  async function signedPutUpload(file,grant,status,onProgress){
    if(!grant.signed_url)throw new Error('نشانی آپلود امضاشده در دسترس نیست.');
    grant.signedPutAttempted = true;
    if(status)setStatusMessage(status,'در حال آپلود مستقیم «'+file.name+'»…');
    // Supabase's documented signed-upload REST endpoint accepts the raw
    // binary body. XHR.loaded/total therefore report the exact file bytes.
    var mime=grant.mime||'application/octet-stream';
    var uploadBlob=file.slice(0,file.size,mime);
    var put=await xhrUploadRequest(grant.signed_url,{
      method:'PUT',
      headers:{'Content-Type':mime},
      body:uploadBlob
    },file,onProgress,0);
    if(!put.ok){
      var body=await put.text().catch(function(){return '';});
      var failure=new Error(storageErrorMessage(put.status,body)||'آپلود امضاشدهٔ فایل ناموفق بود.');
      failure.status=put.status;
      throw failure;
    }
    if(typeof onProgress==='function')onProgress(file.size,file.size);
    if(status)setStatusMessage(status,'ارسال بایت‌های «'+file.name+'» پایان یافت؛ در حال تأیید Storage…');
  }

  /**
   * Turn a Storage answer into one short Persian sentence an editor can act on.
   * Raw English JSON ("Payload too large", "new row violates row-level security
   * policy") is not useful in the upload panel, so the common causes are named
   * and everything else keeps a short technical tail after a plain explanation.
   */
  function storageErrorMessage(status, body) {
    var text = String(body || '');
    var raw = '';
    try {
      var parsed = JSON.parse(text);
      if (parsed && (parsed.message || parsed.error)) raw = String(parsed.message || parsed.error);
    } catch (_) { raw = text.length > 300 ? text.slice(0, 300) : text; }
    var haystack = (raw + ' ' + text).toLowerCase();
    if (/invalid compact jws/.test(haystack)) {
      return 'کلید Storage پذیرفته نشد؛ تنظیمات Supabase پروژه را بررسی کنید.';
    }
    if (status === 413 || /exceeded the maximum allowed size|payload too large|too large|entity too large/.test(haystack)) {
      return 'حجم فایل از سقف مجاز Storage بیشتر است؛ فایل کوچک‌تری انتخاب کنید.';
    }
    if (/quota|storage limit|exceeded/.test(haystack) && /quota|limit/.test(haystack)) {
      return 'سهمیهٔ فضای Storage پر شده است؛ سهمیهٔ پروژهٔ Supabase را بررسی کنید.';
    }
    if (status === 401 || status === 403 || /row-level security|not authorized|invalid.*key/.test(haystack)) {
      return 'دسترسی Storage رد شد؛ کلید سرویس یا سیاست‌های bucket را بررسی کنید.';
    }
    if (status === 402) return 'پروژهٔ Supabase در وضعیت محدود است؛ وضعیت پروژه را بررسی کنید.';
    if (status === 404 || /bucket.*not found/.test(haystack)) {
      return 'مقصد Storage پیدا نشد؛ نام bucket را بررسی کنید.';
    }
    if (status === 0) return 'ارتباط با Storage برقرار نشد؛ اتصال اینترنت را بررسی کنید.';
    if (status >= 500) return 'Storage موقتاً پاسخ نداد؛ چند لحظه بعد دوباره تلاش کنید.';
    if (raw) return 'Storage فایل را نپذیرفت: ' + raw;
    return 'Storage فایل را نپذیرفت (کد ' + status + ').';
  }

  async function tusUpload(file, grant, status, onProgress) {
    var meta = [
      'bucketName ' + b64(grant.bucket),
      'objectName ' + b64(absolutePath(grant.path)),
      'contentType ' + b64(grant.mime || file.type || 'application/octet-stream')
    ].join(',');
    var create = await fetch(grant.tus_endpoint, {
      method: 'POST',
      headers: {
        'Tus-Resumable': '1.0.0',
        'Upload-Length': String(file.size),
        'Upload-Metadata': meta,
        'x-signature': grant.token
      }
    });
    if (!create.ok) {
      var msg = await create.text().catch(function(){ return ''; });
      var detail = storageErrorMessage(create.status, msg);
      var failure = new Error(detail || 'شروع آپلود resumable ناموفق بود.');
      failure.fallbackAllowed = [404,405,501].indexOf(create.status) >= 0;
      throw failure;
    }
    var location = create.headers.get('Location');
    if (!location) throw new Error('Storage نشانی ادامهٔ آپلود را برنگرداند.');
    location = new URL(location, grant.tus_endpoint).toString();
    if (new URL(location).origin !== new URL(grant.tus_endpoint).origin) throw new Error('مبدأ ادامهٔ آپلود معتبر نیست.');
    grant.tusCreated = true;

    var offset = 0;
    var retries = 0;
    while (offset < file.size) {
      var end = Math.min(offset + CHUNK_SIZE, file.size);
      var chunk = file.slice(offset, end);
      var patch = null;
      var serverOffset = NaN;
      var patchBody = '';
      // A dropped connection can happen after Storage has committed a chunk.
      // Never resend blindly: query the authoritative TUS offset before retry.
      for (var attempt = 0; attempt < 5; attempt++) {
        patch = await xhrUploadRequest(location, {
          method: 'PATCH',
          headers: {
            'Tus-Resumable': '1.0.0',
            'Upload-Offset': String(offset),
            'Content-Type': 'application/offset+octet-stream',
            'x-signature': grant.token
          },
          body: chunk
        }, file, onProgress, offset).catch(function(){ return {ok:false,status:0,headers:{get:function(){return null;}},text:async function(){return '';}}; });

        if (patch.ok) break;
        patchBody = await patch.text().catch(function(){ return ''; });
        // HEAD itself can fail while the mobile connection is recovering.
        // Retry it independently; do not switch to PUT unless zero is confirmed.
        var head = null;
        for (var headAttempt = 0; headAttempt < 3; headAttempt++) {
          head = await fetch(location, {
            method: 'HEAD',
            headers: {'Tus-Resumable': '1.0.0', 'x-signature': grant.token},
            cache: 'no-store'
          }).catch(function(){ return null; });
          if (head && head.ok) break;
          if (headAttempt < 2) await new Promise(function(resolve){ setTimeout(resolve, 750 * (headAttempt + 1)); });
        }
        serverOffset = head && head.ok ? parseInt(head.headers.get('Upload-Offset') || '', 10) : NaN;
        if (Number.isFinite(serverOffset) && serverOffset >= 0 && serverOffset <= file.size) {
          if (serverOffset > offset) {
            offset = serverOffset;
            retries = 0;
            patch = null;
            break;
          }
          if (serverOffset === offset && attempt < 4) {
            await new Promise(function(resolve){ setTimeout(resolve, Math.min(8000, 1000 * Math.pow(2, attempt))); });
            continue;
          }
        }
        break;
      }
      if (patch === null && offset > 0) continue;
      if (!patch || !patch.ok) {
        var patchFailure = new Error(
          storageErrorMessage(patch ? patch.status : 0, patchBody) || 'ارتباط با Storage قطع شد؛ وضعیت ادامهٔ آپلود قابل تأیید نیست. اینترنت را وصل کنید و دوباره تلاش کنید.'
        );
        patchFailure.fallbackAllowed = offset === 0
          && serverOffset === 0
          && [0, 404, 405, 500, 501, 502, 503, 504].indexOf(patch ? patch.status : 0) >= 0;
        throw patchFailure;
      }
      var next = parseInt(patch.headers.get('Upload-Offset') || '', 10);
      if (!Number.isFinite(next) || next <= offset || next > file.size) {
        throw new Error('Storage آفست معتبر برنگرداند.');
      }
      offset = next;
      retries = 0;
      if (typeof onProgress === 'function') onProgress(offset, file.size);
      if (status) {
        var percent = file.size > 0 ? Math.min(100, Math.round((offset / file.size) * 100)) : 100;
        setStatusMessage(status, 'در حال آپلود مستقیم «' + file.name + '» — ' + percent + '%');
      }
    }
    if (offset !== file.size) throw new Error('آپلود فایل در Storage کامل نشد.');
    // Bytes are fully in Storage; finalization may still fail, but the file
    // itself is safe and must not be discarded by a later error.
    grant.delivered = true;
  }

  /**
   * Upload one file to Storage, resumable first and signed PUT second.
   *
   * The resumable route is preferred because it survives a dropped connection;
   * the signed PUT is the documented fallback for a Storage deployment whose
   * resumable route is unavailable. Both paths keep the file bytes out of the
   * Vercel function, so neither can trip the 4.5 MB request-body limit.
   */
  async function uploadToStorage(file, grant, status, onProgress) {
    // Supabase recommends standard signed uploads for files up to about 6 MB.
    // They also avoid the browser's TUS PATCH preflight on common phone photos.
    if (file.size <= CHUNK_SIZE) {
      await signedPutUpload(file, grant, status, onProgress);
      return;
    }

    try {
      await tusUpload(file, grant, status, onProgress);
      return;
    } catch (error) {
      // Only retry via signed PUT when TUS was unavailable before any bytes
      // reached Storage. Policy, quota, token and partial-transfer errors fail
      // visibly instead of risking a duplicate or overwrite.
      var resumableBroken = error.fallbackAllowed || (error instanceof TypeError && !grant.tusCreated);
      if (!resumableBroken || !grant.signed_url) throw error;
      if (status) setStatusMessage(status, 'آپلود resumable در دسترس نبود؛ آپلود امضاشدهٔ مستقیم…');
      await signedPutUpload(file, grant, status, onProgress);
    }
  }

  async function finalizeUpload(grant, fileSize, csrf, useNativeFetch) {
    var verifyBody = new URLSearchParams();
    verifyBody.set('action', 'finalize');
    var token = csrf || csrfValue();
    if (token) verifyBody.set('csrf_token', token);
    verifyBody.set('path', grant.path);
    verifyBody.set('size', String(fileSize));
    var send = useNativeFetch || window.fetch;
    var post = function () {
      return send('/admin/storage/direct', {
        method: 'POST',
        credentials: 'same-origin',
        headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
        body: verifyBody.toString()
      }).then(function (response) {
        return response.json().catch(function(){ return {}; }).then(function (data) {
          return {response: response, data: data};
        });
      });
    };
    var attempt = await post();
    if (rotatedCsrf(attempt.response, attempt.data)) {
      rememberCsrf(attempt.data.csrf_token);
      verifyBody.set('csrf_token', attempt.data.csrf_token);
      attempt = await post();
    }
    var verify = attempt.response, result = attempt.data;
    if (!verify.ok || !result.ok) {
      var failure=new Error(result.error || 'تأیید فایل مستقیم ناموفق بود.');
      failure.status=verify.status;
      throw failure;
    }
    if (Number(result.size) !== fileSize) {
      var sizeFailure=new Error('حجم تأییدشدهٔ Storage با فایل اصلی برابر نیست.');
      sizeFailure.status=422;
      throw sizeFailure;
    }
    return grant.path;
  }

  // A signed PUT can reach Storage while its response is lost on a mobile
  // connection. Verify the object server-side before retrying: only an
  // authoritative 404 permits one repeat, preventing duplicate object writes.
  async function uploadAndFinalize(file,grant,status,onProgress,csrf,useNativeFetch){
    try {
      await uploadToStorage(file,grant,status,onProgress);
    } catch(error) {
      var statusCode=Number(error&&error.status||0);
      var transient=error instanceof TypeError || [0,408,429,500,502,503,504].indexOf(statusCode)>=0;
      if(!grant.signedPutAttempted||!transient)throw error;
      if(status)setStatusMessage(status,'پاسخ انتقال قطع شد؛ در حال بررسی ذخیره‌شدن فایل در Storage…');
      try {
        return await finalizeUpload(grant,file.size,csrf,useNativeFetch);
      } catch(verifyError) {
        if(Number(verifyError&&verifyError.status)!==404)throw verifyError;
      }
      await new Promise(function(resolve){setTimeout(resolve,600);});
      try {
        await signedPutUpload(file,grant,status,onProgress);
      } catch(retryError) {
        var retryStatus=Number(retryError&&retryError.status||0);
        var retryTransient=retryError instanceof TypeError || [0,408,429,500,502,503,504].indexOf(retryStatus)>=0;
        if(!retryTransient)throw retryError;
        try {
          return await finalizeUpload(grant,file.size,csrf,useNativeFetch);
        } catch(finalError) {
          if(Number(finalError&&finalError.status)===404)throw retryError;
          throw finalError;
        }
      }
    }
    return '';
  }

  function addHidden(form, field, value) {
    var name = 'jhd_direct[' + field + '][]';
    var existing = Array.prototype.slice.call(form.querySelectorAll('input[type="hidden"]'));
    if (existing.some(function(item){ return item.name === name && item.value === value; })) return;
    var input = document.createElement('input');
    input.dataset.jhdDirectReference = field;
    input.type = 'hidden';
    input.name = 'jhd_direct[' + field + '][]';
    input.value = value;
    form.appendChild(input);
  }

  function replaceSelectedFiles(input, keep, original) {
    if (keep.length === original.length) return;
    var assigned = false;
    try {
      if (typeof DataTransfer === 'function') {
        var dt = new DataTransfer();
        keep.forEach(function (file) { dt.items.add(file); });
        input.files = dt.files;
        var actual = Array.prototype.slice.call(input.files || []);
        assigned = actual.length === keep.length && actual.every(function (file, index) {
          return file === keep[index];
        });
      }
    } catch (_) {
      assigned = false;
    }

    if (!assigned) {
      // Older mobile browsers may not permit replacing FileList. Clearing is
      // safe for large-file privacy, but do not silently drop selected small files.
      input.value = '';
      var afterClear = Array.prototype.slice.call(input.files || []);
      if (afterClear.some(function (file) { return file.size > DIRECT_THRESHOLD; })) {
        throw new Error('مرورگر نتوانست فایل بزرگ را از فرم جدا کند؛ فرم ارسال نشد.');
      }
      if (keep.length > 0) {
        throw new Error('آپلود مستقیم انجام شد، اما مرورگر قدیمی اجازهٔ نگه‌داشتن فایل‌های کوچک را نداد. فایل‌های کوچک را جداگانه دوباره انتخاب کنید.');
      }
    }

    var remaining = Array.prototype.slice.call(input.files || []);
    if (remaining.some(function (file) { return file.size > DIRECT_THRESHOLD; })) {
      input.value = '';
      remaining = Array.prototype.slice.call(input.files || []);
      if (remaining.some(function (file) { return file.size > DIRECT_THRESHOLD; })) {
        throw new Error('فایل اصلی هنوز به فرم متصل است؛ برای جلوگیری از خطای 413 ارسال متوقف شد.');
      }
      if (keep.length > 0) {
        throw new Error('مرورگر نتوانست فایل‌های کوچک را نگه دارد؛ آن‌ها را جداگانه دوباره انتخاب کنید.');
      }
    }
    if (assigned) {
      var finalFiles = Array.prototype.slice.call(input.files || []);
      if (finalFiles.length !== keep.length || !finalFiles.every(function(file,index){return file === keep[index];})) {
        input.value = '';
        throw new Error('فهرست فایل‌های فرم پس از آپلود مستقیم قابل تأیید نیست؛ ارسال متوقف شد.');
      }
    }
  }

  function visibleStatus(form) {
    var status=document.querySelector('[data-jhd-direct-status-global]');
    if(!status){
      status=document.createElement('div');status.setAttribute('data-jhd-direct-status-global','');
      status.setAttribute('role','status');status.setAttribute('aria-live','polite');
      status.className='alert alert-info shadow';status.style.position='fixed';
      status.style.top='12px';status.style.left='12px';status.style.right='12px';
      status.style.maxWidth='760px';status.style.margin='0 auto';status.style.zIndex='2147483647';
      status.style.whiteSpace='normal';status.style.overflowWrap='anywhere';document.body.appendChild(status);
    }
    if(form)status.dataset.formId=form.id||'';
    if(!status.querySelector('[data-jhd-status-message]')){
      status.textContent='';
      var message=document.createElement('div');message.dataset.jhdStatusMessage='1';
      message.style.fontWeight='600';message.style.marginBottom='8px';status.appendChild(message);
    }
    status.style.display='block';return status;
  }
  function setStatusMessage(status,message){
    if(!status)return;
    var target=status.querySelector('[data-jhd-status-message]');
    if(!target){target=document.createElement('div');target.dataset.jhdStatusMessage='1';status.insertBefore(target,status.firstChild);}
    target.textContent=String(message||'');
  }
  function setStatus(status,message,failed){
    status.className=failed?'alert alert-danger shadow':'alert alert-info shadow';
    setStatusMessage(status,message);status.setAttribute('role',failed?'alert':'status');status.style.display='block';
  }
  function humanBytes(value){
    var bytes=Math.max(0,Number(value)||0);
    if(bytes<1024)return Math.round(bytes)+' B';
    var units=['KB','MB','GB','TB'],index=-1;
    do{bytes/=1024;index++;}while(bytes>=1024&&index<units.length-1);
    return bytes.toFixed(bytes>=100?0:1)+' '+units[index];
  }
  function humanDuration(seconds){
    if(!Number.isFinite(seconds)||seconds<0)return '—';
    var total=Math.ceil(seconds),minutes=Math.floor(total/60),secs=total%60;
    return minutes>0?minutes+' دقیقه '+secs+' ثانیه':secs+' ثانیه';
  }
  function createProgressTracker(status,entries){
    var panel=status.querySelector('[data-jhd-progress-panel]');
    if(!panel){panel=document.createElement('div');panel.dataset.jhdProgressPanel='1';panel.style.marginTop='8px';status.appendChild(panel);}
    panel.textContent='';
    var totalBytes=entries.reduce(function(sum,item){return sum+item.file.size;},0);
    var totalLabel=document.createElement('div');totalLabel.style.fontSize='12px';totalLabel.style.margin='6px 0 3px';
    var totalBar=document.createElement('progress');totalBar.max=100;totalBar.value=0;totalBar.style.width='100%';totalBar.style.height='10px';
    panel.appendChild(totalLabel);panel.appendChild(totalBar);
    var states=[],rows=entries.map(function(entry,index){
      var box=document.createElement('div');box.style.borderTop='1px solid rgba(0,0,0,.12)';box.style.paddingTop='7px';box.style.marginTop='7px';
      var name=document.createElement('div');name.style.fontWeight='600';name.style.fontSize='12px';name.textContent=entry.file.name;
      var bar=document.createElement('progress');bar.max=100;bar.value=0;bar.style.width='100%';bar.style.height='9px';
      var detail=document.createElement('div');detail.style.fontSize='11px';detail.style.overflowWrap='anywhere';
      var retry=document.createElement('button');retry.type='button';retry.textContent='تلاش دوباره';retry.style.display='none';retry.style.marginTop='4px';retry.className='btn btn-sm btn-outline-danger';
      box.appendChild(name);box.appendChild(bar);box.appendChild(detail);box.appendChild(retry);panel.appendChild(box);
      states[index]={loaded:0,size:entry.file.size,speed:0,lastAt:0,lastLoaded:0,state:'در صف',error:''};
      return {bar:bar,detail:detail,retry:retry};
    });
    function refresh(){
      var loaded=states.reduce(function(sum,s){return sum+s.loaded;},0);
      var speed=states.reduce(function(sum,s){return sum+(s.state==='در حال آپلود'?s.speed:0);},0);
      var pct=totalBytes?Math.min(100,Math.round(loaded/totalBytes*100)):100;
      totalBar.value=pct;
      totalLabel.textContent='پیشرفت کل: '+humanBytes(loaded)+' / '+humanBytes(totalBytes)+' · '+pct+'%'+
        (speed>0?' · سرعت مجموع: '+humanBytes(speed)+'/s':'')+
        (speed>0&&loaded<totalBytes?' · باقی‌مانده: '+humanDuration((totalBytes-loaded)/speed):'');
    }
    function render(index){
      var s=states[index],r=rows[index],pct=s.size?Math.min(100,Math.floor(s.loaded/s.size*100)):100;
      r.bar.value=pct;
      r.detail.textContent=humanBytes(s.loaded)+' / '+humanBytes(s.size)+' · '+pct+'% · سرعت: '+
        (s.speed>0?humanBytes(s.speed)+'/s':'—')+' · باقی‌مانده: '+
        (s.speed>0&&s.loaded<s.size?humanDuration((s.size-s.loaded)/s.speed):'—')+' · وضعیت: '+s.state+(s.error?' · '+s.error:'');
      r.retry.style.display=s.state==='ناموفق'?'inline-block':'none';refresh();
    }
    return {
      setState:function(i,state){states[i].state=state;states[i].error='';render(i);},
      start:function(i){var s=states[i];s.loaded=0;s.speed=0;s.lastAt=0;s.lastLoaded=0;s.state='در حال آپلود';s.error='';rows[i].retry.style.display='none';render(i);},
      progress:function(i,loaded){
        var s=states[i],now=Date.now();loaded=Math.min(s.size,Math.max(s.loaded,Number(loaded)||0));
        if(s.lastAt>0&&now>s.lastAt&&loaded>s.lastLoaded){var instant=(loaded-s.lastLoaded)/((now-s.lastAt)/1000);s.speed=s.speed>0?s.speed*.65+instant*.35:instant;}
        s.loaded=loaded;s.lastAt=now;s.lastLoaded=loaded;s.state='در حال آپلود';render(i);
      },
      done:function(i){var s=states[i];s.loaded=s.size;s.speed=0;s.state='آپلود کامل شد';s.error='';render(i);},
      fail:function(i,message,retryHandler){
        var s=states[i];s.state='ناموفق';s.error=String(message||'خطای آپلود');
        rows[i].retry.onclick=function(){rows[i].retry.disabled=true;rows[i].retry.textContent='در حال تلاش…';
          Promise.resolve().then(retryHandler).catch(function(error){s.state='ناموفق';s.error=error&&error.message?error.message:'تلاش دوباره ناموفق بود.';render(i);})
          .finally(function(){rows[i].retry.disabled=false;rows[i].retry.textContent='تلاش دوباره';render(i);});};
        render(i);
      }
    };
  }

  function setSubmitControlsDisabled(controls, disabled) {
    controls.forEach(function (item) {
      item.control.disabled = disabled ? true : item.wasDisabled;
    });
  }

  function formHandler(event){
    var target=event.target,form=target&&target.closest?target.closest('form'):null;if(!form)return;
    if(form.dataset.jhdDirectBusy==='1'){event.preventDefault();return;}
    if(form.dataset.jhdDirectReady==='1')return;
    var selected=activeFiles(form);if(selected.total<=DIRECT_THRESHOLD)return;
    event.preventDefault();form.dataset.jhdDirectBusy='1';
    var submitter=event.submitter||null,status=visibleStatus(form),tracker=createProgressTracker(status,selected.entries);
    var controls=Array.prototype.slice.call(form.querySelectorAll('button[type="submit"], input[type="submit"], button:not([type])'))
      .map(function(control){return {control:control,wasDisabled:control.disabled};});
    setSubmitControlsDisabled(controls,true);setStatus(status,'آپلود مستقیم آغاز شد؛ فایل‌ها مستقیماً به Supabase Storage می‌روند.',false);
    var csrf=csrfValue(new FormData(form)),paths=new Array(selected.entries.length),failureCount=0;

    async function uploadEntry(entry,index){
      tracker.start(index);
      var old=verifiedFiles.get(entry.file);
      if(old){paths[index]=old;tracker.done(index);return old;}
      var grant=await sign(entry.file,kindForInput(entry.input,entry.file),csrf);
      pendingGrants.set(entry.file,grant);
      var recoveredPath=await uploadAndFinalize(entry.file,grant,status,function(loaded){tracker.progress(index,loaded);},csrf,false);
      tracker.setState(index,'در حال تأیید فایل در Storage');
      var path=recoveredPath||await finalizeUpload(grant,entry.file.size,csrf,false);
      verifiedFiles.set(entry.file,path);paths[index]=path;tracker.done(index);return path;
    }
    /* The staging path whose bytes are fully in Storage, if any. */
    function deliveredPath(entry,index){
      if(paths[index])return paths[index];
      var grant=pendingGrants.get(entry.file);
      return grant&&grant.delivered&&grant.path?grant.path:'';
    }
    /*
     * A file whose bytes already reached Storage must never be thrown away just
     * because a later verification request failed in transit (a dropped
     * connection, a timeout, a temporary 5xx). The reference is kept so saving
     * retries the server side instead of losing a completed upload.
     *
     * A *deliberate* rejection is different: when the finalize endpoint answers
     * that Storage refused the object (quota, policy, MIME, size) or the session
     * no longer owns it, the upload really is unusable and must stay unverified.
     */
    function recoverableDelivery(error){
      var code=Number(error&&error.status||0);
      return code===0||code>=500||code===408||code===429;
    }
    function keepDelivered(entry,index,error){
      if(!recoverableDelivery(error))return false;
      var path=deliveredPath(entry,index);
      if(!path)return false;
      paths[index]=path;verifiedFiles.set(entry.file,path);
      addHidden(form,entry.input.name.replace(/\[\]$/,''),path);
      return true;
    }
    (async function(){
      var cursor=0,workers=Math.min(3,selected.entries.length);
      async function worker(){
        while(cursor<selected.entries.length){
          var index=cursor++,entry=selected.entries[index];
          try{await uploadEntry(entry,index);}
          catch(error){
            if(keepDelivered(entry,index,error)){tracker.done(index);continue;}
            failureCount++;
            var message=error instanceof TypeError?'ارتباط شبکه یا CORS قطع شد.':(error&&error.message?error.message:'آپلود این فایل ناموفق بود.');
            tracker.fail(index,message,async function(){await uploadEntry(entry,index);failureCount=Math.max(0,failureCount-1);
              setStatus(status,'فایل ناموفق دوباره آپلود و تأیید شد؛ برای ثبت فرم، دکمهٔ ذخیره را دوباره بزنید.',false);});
          }
        }
      }
      await Promise.all(Array.from({length:workers},function(){return worker();}));
      if(failureCount>0)throw new Error(failureCount+' فایل ناموفق است. فایل‌های دارای خطا را جداگانه دوباره امتحان کنید؛ اطلاعات فرم حفظ شده است.');
      selected.entries.forEach(function(entry,index){addHidden(form,entry.input.name.replace(/\[\]$/,''),paths[index]);});
      var inputs=Array.prototype.slice.call(form.querySelectorAll('input[type="file"]'));
      inputs.forEach(function(input){
        if(input.disabled||!input.name)return;
        var files=Array.prototype.slice.call(input.files||[]);
        var moving=selected.entries.filter(function(entry){return entry.input===input;}).map(function(entry){return entry.file;});
        if(!moving.length)return;
        var keep=files.filter(function(file){return moving.indexOf(file)===-1;});replaceSelectedFiles(input,keep,files);
        if(keep.length===0&&input.required){input.required=false;input.dataset.jhdDirectSatisfiedRequired='1';}
      });
      if(activeFiles(form).total>DIRECT_THRESHOLD)throw new Error('فایل هنوز در payload فرم باقی مانده است؛ ارسال متوقف شد.');
    })().then(function(){
      setSubmitControlsDisabled(controls,false);form.dataset.jhdDirectReady='1';form.dataset.jhdDirectBusy='0';
      if(!form.checkValidity()){setStatus(status,'آپلود فایل‌ها کامل شد، اما یکی از فیلدهای اجباری فرم تکمیل نیست.',true);
        if(typeof form.reportValidity==='function')form.reportValidity();form.dataset.jhdDirectReady='0';return;}
      setStatus(status,'همهٔ فایل‌ها در Storage تأیید شدند؛ در حال ثبت اطلاعات مطلب…',false);
      try{if(typeof form.requestSubmit==='function'){
        if(submitter&&submitter.form===form&&!submitter.disabled)form.requestSubmit(submitter);else form.requestSubmit();
      }else form.submit();}catch(error){form.dataset.jhdDirectReady='0';setStatus(status,'فایل‌ها آپلود شدند، اما ارسال فرم انجام نشد. دوباره تلاش کنید.',true);}
    }).catch(function(error){
      form.dataset.jhdDirectBusy='0';setSubmitControlsDisabled(controls,false);
      setStatus(status,error instanceof TypeError?'ارتباط با Storage برقرار نشد یا قطع شد (شبکه/CORS). اطلاعات فرم حفظ است.':
        (error&&error.message?error.message:'آپلود مستقیم ناموفق بود؛ فرم ارسال نشد.'),true);
    });
  }

  // AJAX endpoints (gallery/media management) share the same direct upload engine.
  var nativeFetch=window.fetch.bind(window);
  window.fetch=async function(input,init){
    var body=init&&init.body,targetUrl=new URL(typeof input==='string'||input instanceof URL?input:input.url,window.location.href);
    if(targetUrl.origin!==window.location.origin||!targetUrl.pathname.startsWith('/admin/'))return nativeFetch(input,init);
    if(!(body instanceof FormData))return nativeFetch(input,init);
    var originalEntries=[],fileEntries=[],fileBytes=0;
    body.forEach(function(value,key){originalEntries.push([key,value]);if(value instanceof File&&value.name&&value.size>0){fileBytes+=value.size;fileEntries.push({key:key,file:value});}});
    if(fileBytes<=DIRECT_THRESHOLD)return nativeFetch(input,init);
    var csrf=csrfValue(body),formData=new FormData(),status=visibleStatus(null),tracker=createProgressTracker(status,fileEntries);
    setStatus(status,'آپلود مستقیم رسانه آغاز شد؛ فایل‌ها به Supabase Storage منتقل می‌شوند.',false);
    var cursor=0,failures=0,paths=new Array(fileEntries.length);
    async function worker(){
      while(cursor<fileEntries.length){
        var index=cursor++,entry=fileEntries[index];
        try{
          tracker.start(index);var grant=await signWithCsrf(entry.file,kindForInput(null,entry.file),csrf);
          var recoveredPath=await uploadAndFinalize(entry.file,grant,status,function(loaded){tracker.progress(index,loaded);},csrf,nativeFetch);
          tracker.setState(index,'در حال تأیید فایل در Storage');
          if(!recoveredPath)await finalizeUpload(grant,entry.file.size,csrf,nativeFetch);
          paths[index]=grant.path;tracker.done(index);
        }catch(error){failures++;tracker.fail(index,error&&error.message?error.message:'آپلود ناموفق بود.',function(){
          throw new Error('برای تلاش مجدد، فایل را دوباره از کتابخانهٔ رسانه انتخاب کنید.');});}
      }
    }
    await Promise.all(Array.from({length:Math.min(3,fileEntries.length)},worker));
    if(failures>0){setStatus(status,failures+' فایل از '+fileEntries.length+' فایل در آپلود یا تأیید ناموفق بود. درخواست ثبت نشد.',true);
      throw new Error('Direct upload failed for '+failures+' file(s).');}
    var fileIndex=0;
    for(var i=0;i<originalEntries.length;i++){
      var key=originalEntries[i][0],value=originalEntries[i][1];
      if(!(value instanceof File)||!value.name||value.size<1){formData.append(key,value);continue;}
      var field=key.replace(/\[(?:\d*)\]$/,'');formData.append('jhd_direct['+field+'][]',paths[fileIndex++]);
    }
    var remainingBytes=0;formData.forEach(function(value){if(value instanceof File&&value.name&&value.size>0)remainingBytes+=value.size;});
    if(remainingBytes>DIRECT_THRESHOLD)throw new Error('یک فایل هنوز در درخواست AJAX باقی مانده است؛ ارسال متوقف شد.');
    var nextInit=Object.assign({},init,{body:formData});
    if(nextInit.headers){var headers=new Headers(nextInit.headers);headers.delete('Content-Type');nextInit.headers=headers;}
    setStatus(status,'همهٔ فایل‌ها آپلود و تأیید شدند؛ در حال ثبت پیوست‌ها…',false);
    return nativeFetch(input,nextInit);
  };

  async function signWithCsrf(file, kind, csrf) {
    var body = new URLSearchParams();
    body.set('action', 'sign');
    body.set('name', file.name);
    body.set('size', String(file.size));
    body.set('mime', file.type || 'application/octet-stream');
    body.set('kind', kind);
    if (csrf) body.set('csrf_token', csrf);
    var post = function () {
      return nativeFetch('/admin/storage/direct', {
        method: 'POST',
        credentials: 'same-origin',
        headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
        body: body.toString()
      }).then(function (response) {
        return response.json().catch(function(){ return {}; }).then(function (payload) {
          return {response: response, data: payload};
        });
      });
    };
    var attempt = await serialisedGrant(post);
    if (rotatedCsrf(attempt.response, attempt.data)) {
      rememberCsrf(attempt.data.csrf_token);
      body.set('csrf_token', attempt.data.csrf_token);
      attempt = await serialisedGrant(post);
    }
    var r = attempt.response, data = attempt.data;
    if (!r.ok || !data.ok) throw new Error(data.error || 'مجوز آپلود مستقیم صادر نشد.');
    if (!data.token || !data.path || !data.bucket) {
      throw new Error('مجوز Storage ناقص است؛ فایل ارسال نشد.');
    }
    if (!data.tus_endpoint && !data.signed_url) {
      throw new Error('مجوز Storage ناقص است؛ فایل ارسال نشد.');
    }
    return data;
  }

  document.addEventListener('change', function(event) {
    var input = event.target;
    if (!input || input.type !== 'file' || !input.form) return;
    var form = input.form;
    form.dataset.jhdDirectReady = '0';
    var field = input.name.replace(/\[\]$/, '');
    form.querySelectorAll('[data-jhd-direct-reference]').forEach(function(item) {
      if (item.dataset.jhdDirectReference === field) item.remove();
    });
    if (input.dataset.jhdDirectSatisfiedRequired === '1') {
      input.required = true;
      delete input.dataset.jhdDirectSatisfiedRequired;
    }
  }, true);
  document.addEventListener('submit', formHandler, true);
})();