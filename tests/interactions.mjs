/**
 * tests/interactions.mjs — آزمون سرتاسری لایک و نظرات
 *
 * فقط روی نمونهٔ محلی اجرا می‌شود (نگهبان hostname). جریان کامل را می‌سنجد:
 * لایک مهمان/عضو، یکتایی لایک، CSRF، ثبت نظر، تأیید مدیر، پاسخ، حذف،
 * XSS، تلهٔ ربات، و تنظیمات «نظرات» در پنل مدیریت.
 *
 * اجرا:
 *   TEST_BASE_URL=http://127.0.0.1:8080 node tests/interactions.mjs
 * متغیرهای اختیاری: TEST_ADMIN_USERNAME / TEST_ADMIN_PASSWORD
 */
import assert from 'node:assert/strict';

const base = (process.env.TEST_BASE_URL || 'http://127.0.0.1:8080').replace(/\/$/, '');
assert.ok(['localhost', '127.0.0.1', '[::1]'].includes(new URL(base).hostname), 'Never mutate production');

const adminUser = process.env.TEST_ADMIN_USERNAME || process.env.ADMIN_USER || 'admin';
const adminPass = process.env.TEST_ADMIN_PASSWORD || process.env.ADMIN_PASSWORD || 'TestAdmin123!@#';
const stamp = Date.now().toString().slice(-7);
const PASSWORD = 'MemberTest123!';

let checks = 0;
const check = (ok, label) => {
  assert.ok(ok, label);
  checks++;
  console.log('PASS ' + label);
};

const decode = s => String(s)
  .replace(/&amp;/g, '&').replace(/&quot;/g, '"').replace(/&#0?39;/g, "'")
  .replace(/&lt;/g, '<').replace(/&gt;/g, '>');

class Client {
  constructor(name) {
    this.name = name;
    this.cookies = new Map();
  }
  cookieHeader() {
    return [...this.cookies].map(([k, v]) => `${k}=${v}`).join('; ');
  }
  async request(path, { method = 'GET', form = null, csrf = null, follow = 0, headers = {} } = {}) {
    const init = {
      method,
      redirect: 'manual',
      signal: AbortSignal.timeout(20000),
      headers: { Cookie: this.cookieHeader(), ...headers },
    };
    if (form !== null) {
      const params = form instanceof URLSearchParams ? new URLSearchParams(form) : new URLSearchParams(form);
      // APIهای تعامل، ref را هم در کوئری و هم در بدنه می‌خوانند (مانند کلاینت واقعی).
      const target = new URL(path, base);
      if (target.pathname.includes('/api/interactions/')) {
        if (!params.has('ref_type') && target.searchParams.get('ref_type')) params.set('ref_type', target.searchParams.get('ref_type'));
        if (!params.has('ref_id') && target.searchParams.get('ref_id')) params.set('ref_id', target.searchParams.get('ref_id'));
      }
      init.body = params;
      init.headers['Content-Type'] = 'application/x-www-form-urlencoded';
    }
    if (csrf) init.headers['X-CSRF-Token'] = csrf;
    const response = await fetch(new URL(path, base), init);
    for (const cookie of response.headers.getSetCookie()) {
      const pair = cookie.split(';')[0];
      const i = pair.indexOf('=');
      if (i > 0) this.cookies.set(pair.slice(0, i), pair.slice(i + 1));
    }
    const body = await response.text();
    check(!/Warning:|Fatal error:|Uncaught|شناسه پیگیری/.test(body), `${this.name}: no PHP error on ${path}`);
    if (follow > 0 && [301, 302, 303, 307, 308].includes(response.status)) {
      const location = response.headers.get('location') || '/';
      const url = new URL(location, base);
      return this.request(url.pathname + url.search, { method: 'GET', follow: follow - 1 });
    }
    return { response, body, status: response.status, location: response.headers.get('location') };
  }
  get(path, options = {}) { return this.request(path, options); }
  post(path, form, options = {}) { return this.request(path, { method: 'POST', form, ...options }); }
  async json(path, options = {}) {
    const r = await this.request(path, options);
    let data = null;
    try { data = JSON.parse(r.body); } catch { /* HTML */ }
    return { ...r, data };
  }
}

const csrfField = html => html.match(/name="csrf_token"\s+value="([^"]+)"/)?.[1] || '';
const engageAttrs = html => {
  const tag = html.match(/<section[^>]*data-jhd-engage[^>]*>/)?.[0] || '';
  const attr = name => decode(tag.match(new RegExp(`data-${name}="([^"]*)"`))?.[1] || '');
  return {
    tag,
    refId: attr('ref-id'),
    refType: attr('ref-type') || 'post',
    csrf: attr('csrf'),
    loggedIn: attr('logged-in') === '1',
    loginUrl: attr('login-url'),
    commentsEnabled: attr('comments-enabled') === '1',
    likesEnabled: attr('likes-enabled') === '1',
  };
};
const apiUrl = (type, id) => `/api/interactions/likes.php?ref_type=${encodeURIComponent(type)}&ref_id=${encodeURIComponent(id)}`;
const commentsUrl = (type, id, extra = '') =>
  `/api/interactions/comments.php?ref_type=${encodeURIComponent(type)}&ref_id=${encodeURIComponent(id)}${extra}`;

async function register(client, label, suffix) {
  const page = await client.get('/register', { follow: 5 });
  check(page.status === 200, `${label}: register page`);
  const token = csrfField(page.body);
  const result = await client.post('/register', {
    csrf_token: token,
    full_name: `کاربر آزمون ${label}`,
    country: 'AF',
    phone: `0700${suffix}`,
    email: `${label.toLowerCase().replace(/[^a-z0-9]/g, '')}_${stamp}@example.test`,
    password: PASSWORD,
    password_confirm: PASSWORD,
    agreed_terms: '1',
  });
  check([301, 302, 303].includes(result.status), `${label}: registered`);
  return client;
}

async function adminLogin() {
  const client = new Client('admin');
  const page = await client.get('/login', { follow: 5 });
  const token = csrfField(page.body);
  const result = await client.post('/login', { csrf_token: token, identifier: adminUser, password: adminPass });
  check([301, 302, 303].includes(result.status), 'admin: logged in');
  const dashboard = await client.get(result.location || '/admin/dashboard', { follow: 5 });
  check(dashboard.status === 200, 'admin: dashboard reachable');
  return client;
}

function formValues(html) {
  const out = new URLSearchParams();
  const form = html.match(/<form[^>]*class="admin-form"[\s\S]*?<\/form>/)?.[0];
  assert.ok(form, 'settings form');
  for (const m of form.matchAll(/<input\b[^>]*>/g)) {
    const tag = m[0];
    const name = tag.match(/name="([^"]+)"/)?.[1];
    if (!name || /type="(?:file|submit)"/.test(tag)) continue;
    if (/type="checkbox"/.test(tag) && !tag.includes('checked')) continue;
    out.append(decode(name), decode(tag.match(/value="([^"]*)"/)?.[1] || ''));
  }
  for (const m of form.matchAll(/<textarea[^>]*name="([^"]+)"[^>]*>([\s\S]*?)<\/textarea>/g)) out.set(decode(m[1]), decode(m[2]));
  for (const m of form.matchAll(/<select[^>]*name="([^"]+)"[^>]*>([\s\S]*?)<\/select>/g)) {
    const opts = [...m[2].matchAll(/<option\b([^>]*)>([\s\S]*?)<\/option>/g)];
    const opt = opts.find(o => o[1].includes('selected')) || opts[0];
    out.set(decode(m[1]), decode(opt?.[1].match(/value="([^"]*)"/)?.[1] || ''));
  }
  return out;
}

const createdComments = [];
const admin = await adminLogin();
// توکن CSRF از صفحهٔ تنظیمات گرفته می‌شود؛ صفحهٔ نظرات فقط وقتی نظر/فرمی
// دارد توکن چاپ می‌کند، پس برای فهرست خالی قابل اتکا نیست.
const adminToken = csrfField((await admin.get('/admin/settings', { follow: 5 })).body);

async function adminAction(action, commentId) {
  return admin.post('/admin/comments', {
    csrf_token: adminToken,
    action,
    comment_id: String(commentId),
    return: '/admin/comments',
  });
}
async function adminDelete(commentId) {
  const r = await adminAction('delete', commentId);
  return r.status;
}
async function saveSettings(params) {
  const current = await admin.get('/admin/settings', { follow: 5 });
  const body = new URLSearchParams(params);
  body.set('csrf_token', csrfField(current.body));
  const result = await admin.post('/admin/settings', body);
  check(result.status === 303, 'admin: settings saved');
}
function interactionParam(params, key) {
  const copy = new URLSearchParams(params);
  copy.delete(key);
  return copy;
}
function settingsSnapshot(html) {
  const values = formValues(html);
  return {
    comments: values.get('comments_enabled') === '1',
    approval: values.get('comments_require_approval') === '1',
    perPage: values.get('comments_per_page'),
  };
}

try {
  // ── ۱) مهمان: نمایش، شمار صفر، لایک ممکن نیست ────────────────────────────
  const guest = new Client('guest');
  const article = await guest.get('/articles/aql-in-religion', { follow: 5 });
  check(article.status === 200, 'guest: article page');
  const eng = engageAttrs(article.body);
  check(eng.refId && eng.refType === 'post', 'guest: engagement section rendered');
  check(!eng.loggedIn && eng.likesEnabled && eng.commentsEnabled, 'guest: likes/comments enabled');
  check(/data-like-count>۰</.test(article.body), 'guest: zero like count');
  check(/data-comments-panel[^>]*hidden/.test(article.body), 'guest: empty comments panel collapsed');
  check(/aria-expanded="false"/.test(article.body), 'guest: toggle reports collapsed');
  check(/برای ثبت نظر، وارد حساب کاربری خود شوید/.test(article.body), 'guest: login prompt in comments');

  const anonLike = await guest.json(apiUrl(eng.refType, eng.refId), { method: 'POST', form: { action: 'like' } });
  check(anonLike.status === 401 && anonLike.data?.code === 'auth_required', 'guest: like requires login');

  const before = await guest.json(apiUrl(eng.refType, eng.refId));
  check(before.status === 200 && before.data?.data?.like_count === 0, 'guest: likes API reports 0');

  // ── ۲) عضو یک: ثبت‌نام، لایک یکتا، CSRF ─────────────────────────────────
  const m1 = await register(new Client('member1'), 'Member1', `10${stamp.slice(-4)}`);
  const memberPage = await m1.get('/articles/aql-in-religion', { follow: 5 });
  const m1Eng = engageAttrs(memberPage.body);
  check(m1Eng.loggedIn && m1Eng.csrf.length > 0, 'member1: csrf token exposed to logged-in viewer');
  check(!/jhd-comment-login/.test(memberPage.body), 'member1: comment form replaces login prompt');

  const likeNoCsrf = await m1.post(apiUrl(m1Eng.refType, m1Eng.refId), { action: 'like' });
  check(likeNoCsrf.status === 403 && /invalid_csrf/.test(likeNoCsrf.body), 'member1: like without CSRF blocked');

  const like1 = await m1.json(apiUrl(m1Eng.refType, m1Eng.refId), { method: 'POST', form: { action: 'like' }, csrf: m1Eng.csrf });
  check(like1.status === 200 && like1.data?.data?.liked === true && like1.data.data.like_count === 1, 'member1: like stored (count 1)');
  const likeAgain = await m1.json(apiUrl(m1Eng.refType, m1Eng.refId), { method: 'POST', form: { action: 'like' }, csrf: m1Eng.csrf });
  check(likeAgain.status === 200 && likeAgain.data?.data?.like_count === 1, 'member1: duplicate like is idempotent');

  const guestAfterLike = await guest.json(apiUrl(eng.refType, eng.refId));
  check(guestAfterLike.data?.data?.like_count === 1 && guestAfterLike.data.data.liked === false, 'guest: sees real count, no personal flag');

  // ── ۳) عضو دو: لایک دوم و لغو ────────────────────────────────────────────
  const m2 = await register(new Client('member2'), 'Member2', `20${stamp.slice(-4)}`);
  const m2Eng = engageAttrs((await m2.get('/articles/aql-in-religion', { follow: 5 })).body);
  const like2 = await m2.json(apiUrl(m2Eng.refType, m2Eng.refId), { method: 'POST', form: { action: 'like' }, csrf: m2Eng.csrf });
  check(like2.data?.data?.like_count === 2, 'member2: second like raises count to 2');
  const unlike2 = await m2.json(apiUrl(m2Eng.refType, m2Eng.refId), { method: 'POST', form: { action: 'unlike' }, csrf: m2Eng.csrf });
  check(unlike2.data?.data?.like_count === 1 && unlike2.data.data.liked === false, 'member2: unlike lowers real count');

  // ── ۴) اعتبارسنجی نظر ───────────────────────────────────────────────────
  const tooShort = await m1.json(commentsUrl(m1Eng.refType, m1Eng.refId), {
    method: 'POST', form: { body: 'ا' }, csrf: m1Eng.csrf,
  });
  check(tooShort.status === 422, 'member1: one-character comment rejected');

  const noCsrfComment = await m1.post(commentsUrl(m1Eng.refType, m1Eng.refId), { body: 'نظر بدون توکن امنیتی' });
  check(noCsrfComment.status === 403, 'member1: comment without CSRF blocked');

  const text1 = `نظر آزمایشی ${stamp} برای بررسی جریان تأیید`;
  const c1 = await m1.json(commentsUrl(m1Eng.refType, m1Eng.refId), {
    method: 'POST', form: { body: text1 }, csrf: m1Eng.csrf,
  });
  check(c1.status === 201 && c1.data?.data?.status === 'pending', 'member1: comment created as pending');
  const c1id = c1.data?.data?.comment?.id;
  createdComments.push(c1id);
  check(c1.data?.data?.comment_count === 0, 'member1: pending comment not counted publicly');

  const dup = await m1.json(commentsUrl(m1Eng.refType, m1Eng.refId), {
    method: 'POST', form: { body: text1 }, csrf: m1Eng.csrf,
  });
  check(dup.status === 409, 'member1: duplicate comment blocked');

  const xssText = '<script>alert(1)</script> متن با کد';
  const xss = await m1.json(commentsUrl(m1Eng.refType, m1Eng.refId), {
    method: 'POST', form: { body: xssText }, csrf: m1Eng.csrf,
  });
  createdComments.push(xss.data?.data?.comment?.id);
  check(xss.status === 201, 'member1: XSS payload accepted as plain text');
  check(!/<script/i.test(xss.data?.data?.html || ''), 'member1: XSS payload escaped in returned HTML');
  check(/&lt;script/.test(xss.data?.data?.html || ''), 'member1: escaped script markup rendered visibly');

  const bot = await m2.json(commentsUrl(m2Eng.refType, m2Eng.refId), {
    method: 'POST', form: { body: 'پیام ربات آزمایشی', website: 'http://spam.example' }, csrf: m2Eng.csrf,
  });
  check(bot.status === 422, 'member2: honeypot rejects bots');

  const publicPending = await guest.json(commentsUrl(eng.refType, eng.refId));
  check(publicPending.data?.data?.total === 0, 'guest: pending comments hidden from public list');
  check(!new RegExp(text1.slice(0, 12)).test(publicPending.data?.data?.items_html || ''), 'guest: pending body absent from public HTML');

  const ownList = await m1.json(commentsUrl(m1Eng.refType, m1Eng.refId));
  check(ownList.data?.data?.total === 0, 'member1: pending comments are not part of approved total');
  check((ownList.data?.data?.items_html || '').includes('در انتظار تأیید'), 'member1: sees own pending comment with status');

  // ── ۵) پاسخ‌ها ───────────────────────────────────────────────────────────
  const replyToPending = await m2.json(commentsUrl(m2Eng.refType, m2Eng.refId), {
    method: 'POST', form: { body: `پاسخ به نظر در انتظار ${stamp}`, parent_id: String(c1id) }, csrf: m2Eng.csrf,
  });
  check(replyToPending.status === 201 && replyToPending.data?.data?.parent_id === null, 'member2: reply to unapproved parent flattened');
  createdComments.push(replyToPending.data?.data?.comment?.id);

  // ── ۶) تأیید مدیر و نمایش عمومی ─────────────────────────────────────────
  const approved = await adminAction('approve', c1id);
  check(approved.status === 303, 'admin: comment approved');
  const publicApproved = await guest.json(commentsUrl(eng.refType, eng.refId));
  check(publicApproved.data?.data?.total === 1, 'guest: approved comment counted');
  const guestPage = await guest.get('/articles/aql-in-religion', { follow: 5 });
  check(/data-comment-count>۱</.test(guestPage.body), 'guest: page shows approved count');
  check(/data-comments-panel(?![^>]*hidden)/.test(guestPage.body), 'guest: comments panel opens when approved comments exist');

  const replyToApproved = await m2.json(commentsUrl(m2Eng.refType, m2Eng.refId), {
    method: 'POST', form: { body: `پاسخ تأییدشده ${stamp}`, parent_id: String(c1id) }, csrf: m2Eng.csrf,
  });
  check(replyToApproved.status === 201 && Number(replyToApproved.data?.data?.parent_id) === Number(c1id), 'member2: reply to approved parent is nested');
  const replyId = replyToApproved.data?.data?.comment?.id;
  createdComments.push(replyId);
  const approvedReply = await adminAction('approve', replyId);
  check(approvedReply.status === 303, 'admin: reply approved');

  // ── ۷) قواعد حذف ────────────────────────────────────────────────────────
  const foreignDelete = await m2.json(commentsUrl(m2Eng.refType, m2Eng.refId), {
    method: 'POST', form: { action: 'delete', comment_id: String(c1id) }, csrf: m2Eng.csrf,
  });
  check(foreignDelete.status === 403, 'member2: cannot delete another member comment');

  const deleteWithReplies = await m1.json(commentsUrl(m1Eng.refType, m1Eng.refId), {
    method: 'POST', form: { action: 'delete', comment_id: String(c1id) }, csrf: m1Eng.csrf,
  });
  check(deleteWithReplies.status === 409 && /has_replies/.test(deleteWithReplies.body), 'member1: cannot delete comment that has replies');

  const adminRemoved = await adminDelete(c1id);
  check(adminRemoved === 303, 'admin: comment deleted');
  const afterDelete = await guest.json(commentsUrl(eng.refType, eng.refId));
  check(afterDelete.data?.data?.total === 0, 'guest: count returns to zero after admin delete');

  // ── ۸) تنظیمات پنل ──────────────────────────────────────────────────────
  const settingsPage = await admin.get('/admin/settings', { follow: 5 });
  const original = formValues(settingsPage.body);
  const initial = settingsSnapshot(settingsPage.body);
  check(initial.comments === true, 'settings: comments enabled by default');
  check(initial.approval === true, 'settings: approval required by default');
  check(original.has('interactions_present'), 'settings: interaction marker present');

  await saveSettings(interactionParam(original, 'comments_enabled'));
  const disabledPage = await guest.get('/articles/aql-in-religion', { follow: 5 });
  check(!/data-comments-panel/.test(disabledPage.body), 'settings: disabling comments hides the panel');
  check(/data-like-button|jhd-reaction--like/.test(disabledPage.body), 'settings: likes stay available when comments are off');
  const disabledApi = await guest.json(commentsUrl(eng.refType, eng.refId));
  check(disabledApi.status === 403, 'settings: comments API refuses when disabled');

  const noApproval = interactionParam(original, 'comments_require_approval');
  await saveSettings(noApproval);
  const m1Token = engageAttrs((await m1.get('/articles/aql-in-religion', { follow: 5 })).body).csrf;
  const direct = await m1.json(commentsUrl(m1Eng.refType, m1Eng.refId), {
    method: 'POST', form: { body: `نظر مستقیم بدون تأیید ${stamp}` }, csrf: m1Token,
  });
  check(direct.status === 201 && direct.data?.data?.status === 'approved', 'settings: approval off publishes immediately');
  createdComments.push(direct.data?.data?.comment?.id);

  const perPageParams = new URLSearchParams(noApproval);
  perPageParams.set('comments_per_page', '3');
  await saveSettings(perPageParams);
  for (let i = 1; i <= 4; i++) {
    const r = await m1.json(commentsUrl(m1Eng.refType, m1Eng.refId), {
      method: 'POST', form: { body: `نظر صفحه‌بندی ${stamp} شماره ${i}` }, csrf: m1Token,
    });
    if (r.status === 201) createdComments.push(r.data?.data?.comment?.id);
    check(r.status === 201, `settings: seeded comment ${i} for pagination`);
  }
  const paged = await guest.json(commentsUrl(eng.refType, eng.refId, '&page=1'));
  check(paged.status === 200 && paged.data?.data?.per_page === 3, 'settings: per_page setting respected');
  check(Array.isArray(paged.data?.data?.items_html) === false && paged.data?.data?.items_html, 'guest: page returns rendered items');
  const pageItems = (paged.data?.data?.items_html.match(/data-comment-id=/g) || []).length;
  check(pageItems === 3, 'settings: first page holds exactly 3 comments');
  check(paged.data?.data?.has_more === true, 'settings: has_more true while more remain');

  // ── ۹) بازگردانی تنظیمات و پاک‌سازی ─────────────────────────────────────
  await saveSettings(original);
  const restored = settingsSnapshot((await admin.get('/admin/settings', { follow: 5 })).body);
  check(restored.comments === true && restored.approval === true, 'settings: restored to original values');
  check(restored.perPage === String(initial.perPage), 'settings: per_page restored');

  // ── ۱۰) محدودیت نرخ ارسال نظر ────────────────────────────────────────────
  const m3 = await register(new Client('member3'), 'Member3', `30${stamp.slice(-4)}`);
  const m3Eng = engageAttrs((await m3.get('/articles/aql-in-religion', { follow: 5 })).body);
  let rateLimited = false;
  let accepted = 0;
  for (let i = 1; i <= 15; i++) {
    const r = await m3.json(commentsUrl(m3Eng.refType, m3Eng.refId), {
      method: 'POST', form: { body: `نظر پیاپی ${stamp} شماره ${i}` }, csrf: m3Eng.csrf,
    });
    if (r.status === 201) {
      accepted++;
      createdComments.push(r.data?.data?.comment?.id);
      continue;
    }
    if (r.status === 429) { rateLimited = true; break; }
    check(false, `unexpected status while testing rate limit: ${r.status}`);
  }
  check(rateLimited && accepted === 12, 'security: per-user comment rate limit stops after 12');

  for (const id of createdComments.filter(Boolean)) await adminDelete(id);
  const leftLikes = await Promise.all([m1, m2].map(async c => {
    const e = engageAttrs((await c.get('/articles/aql-in-religion', { follow: 5 })).body);
    return c.json(apiUrl(e.refType, e.refId), { method: 'POST', form: { action: 'unlike' }, csrf: e.csrf });
  }));
  check(leftLikes.every(r => r.status === 200), 'cleanup: likes removed');

  const finalState = await guest.json(commentsUrl(eng.refType, eng.refId));
  check(finalState.data?.data?.total === 0, 'cleanup: no approved test comments remain');
  const finalLikes = await guest.json(apiUrl(eng.refType, eng.refId));
  check(finalLikes.data?.data?.like_count === 0, 'cleanup: no test likes remain');

  console.log(`\nInteractions: ${checks} checks passed.`);
} finally {
  // در صورت شکست، تلاش برای پاک‌کردن آثار آزمون
  for (const id of createdComments.filter(Boolean)) {
    try { await adminDelete(id); } catch { /* ignore */ }
  }
}
