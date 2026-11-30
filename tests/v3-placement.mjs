// Read-only HTTP regression on an isolated fixture server (never production).
import assert from 'node:assert/strict';
const base = process.env.TEST_BASE_URL || 'http://127.0.0.1:8080';
assert.ok(['127.0.0.1', 'localhost', '[::1]'].includes(new URL(base).hostname));
async function page(path) {
  const response = await fetch(new URL(path, base), { redirect: 'follow' });
  const html = await response.text();
  assert.equal(response.status, 200, path);
  assert.doesNotMatch(html, /(?:Warning|Fatal error|Notice):|Uncaught (?:Error|Exception)/);
  assert.equal((html.match(/data-jhd-engage/g) || []).length, 1, `${path}: one interaction bar`);
  assert.match(html, /data-like-count/);
  assert.match(html, /data-comment-count/);
  assert.match(html, /data-share-button/);
  assert.match(html, /<details class="jhd-engage-share"/);
  assert.match(html, /t\.me\/share\/url/);
  assert.match(html, /wa\.me/);
  assert.equal((html.match(/class="jhd-share"/g) || []).length, 1, `${path}: no duplicate share row`);
  assert.match(html, /data-comments-panel/);
  assert.match(html, /js\/interactions\.js/);
  return html;
}
function between(html, before, after, label) {
  const a = html.indexOf(before), b = html.indexOf('data-jhd-engage'), c = html.indexOf(after);
  assert.ok(a >= 0 && a < b && b < c, `${label}: ${before} < interactions < ${after}`);
}
let html = await page('/articles/aql-in-religion');
between(html, 'jhd-article-figure', 'itemprop="articleBody"', 'post with image');
html = await page('/articles/mahdaviat-hope');
between(html, 'jhd-article-head', 'itemprop="articleBody"', 'post without image');
html = await page('/news/new-school-year');
between(html, 'jhd-article-figure', 'itemprop="articleBody"', 'news');
html = await page('/lessons/fiqh-lesson-1');
between(html, 'jhd-article-figure', 'jhd-player--audio', 'lesson with image');
html = await page('/books/usul-aqaid');
between(html, 'jhd-book-cover-stage', 'jhd-book-metadata', 'book');
html = await page('/video/1');
between(html, '<video ', 'jhd-side-card mt-3', 'video');
html = await page('/speech/ramadan-speech');
between(html, 'single-post-header', 'single-post-content', 'speech');
html = await page('/audio/2');
between(html, '<audio ', 'jhd-side-card mt-3', 'audio');
const guest = await fetch(new URL('/admin/dashboard', base), { redirect: 'manual' });
assert.ok([301, 302, 303, 401, 403].includes(guest.status), 'dashboard requires authorization');
const homepage = await (await fetch(base)).text();
assert.doesNotMatch(homepage, /وضعیت ارتقای بصری نسخهٔ ۳/, 'upgrade status is not public');
console.log('V3 placement: 8 detail pages and guest access checks passed.');
