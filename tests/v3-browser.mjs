// Browser regression for V3. Destructive actions are limited to a throwaway
// local SQLite fixture and a local-only server. Never point this at production.
import { chromium } from '@playwright/test';
import { DatabaseSync } from 'node:sqlite';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';

const base = process.env.TEST_BASE_URL || 'http://127.0.0.1:8082';
const baseline = process.env.BASELINE_URL || '';
const dbPath = process.env.V3_TEST_SQLITE_PATH || '';
for (const url of [base, ...(baseline ? [baseline] : [])]) {
  assert.ok(['127.0.0.1', 'localhost', '[::1]'].includes(new URL(url).hostname), 'local server only');
}
assert.ok(/^\/tmp\/jhd-v3-browser[^/]*\.sqlite$/.test(dbPath), 'use a throwaway /tmp/jhd-v3-browser*.sqlite fixture');
const db = new DatabaseSync(dbPath);
const prefix = 'V3 browser fixture ' + Date.now();
const out = process.env.V3_SCREENSHOT_DIR || 'test-results/v3';
fs.mkdirSync(out, { recursive: true });
const browser = await chromium.launch({ executablePath: process.env.BROWSER_EXECUTABLE || undefined, args: ['--no-sandbox'], headless: true });
let likeWasChanged = false;
let browserPage;
try {
  // Baseline and upgrade screenshots use equivalent untouched seeded databases.
  for (const [label, origin] of [['after', base], ...(baseline ? [['before', baseline]] : [])]) {
    for (const width of [390, 1280]) {
      const page = await browser.newPage({ viewport: { width, height: 900 }, deviceScaleFactor: 1 });
      for (const [name, route] of [['home', '/'], ['article', '/articles/aql-in-religion'], ['book', '/books/usul-aqaid']]) {
        const res = await page.goto(new URL(route, origin).href, { waitUntil: 'networkidle' });
        assert.equal(res.status(), 200, `${label} ${route}`);
        await page.screenshot({ path: path.join(out, `${label}-${name}-${width}.png`), fullPage: true });
      }
      await page.close();
    }
  }
  const page = await browser.newPage({ viewport: { width: 320, height: 900 } });
  browserPage = page;
  const errors = [];
  page.on('pageerror', error => errors.push(String(error)));
  const routes = ['/', '/articles/aql-in-religion', '/news/new-school-year', '/books/usul-aqaid', '/lessons/fiqh-lesson-1', '/video/1', '/audio/2', '/speech/ramadan-speech'];
  for (const width of [320, 360, 390, 414, 768, 1024, 1280]) {
    await page.setViewportSize({ width, height: 900 });
    for (const route of routes) {
      const res = await page.goto(new URL(route, base).href, { waitUntil: 'domcontentloaded' });
      assert.equal(res.status(), 200, `${route} ${width}`);
      assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth), false, `${route} overflow at ${width}`);
      if (route !== '/') {
        assert.equal(await page.locator('[data-jhd-engage]').count(), 1, `${route}: one bar`);
        for (const button of await page.locator('.jhd-reaction').all()) {
          const box = await button.boundingBox();
          assert.ok(box && box.height >= 44, `${route} ${width}: touch height`);
        }
        if (route === '/books/usul-aqaid' && width >= 992) {
          const rows = await page.locator('.jhd-engage-bar .jhd-reaction').evaluateAll(nodes => nodes.map(n => Math.round(n.getBoundingClientRect().top)));
          assert.equal(new Set(rows).size, 1, 'book reactions fit on one row at ' + width);
        }
        const toggle = page.locator('[data-comments-toggle]');
        if (await toggle.getAttribute('aria-expanded') === 'false') await toggle.click();
        assert.equal(await page.locator('[data-comments-panel]').isVisible(), true, `${route}: comments open`);
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth), false, `${route}: opened comments overflow at ${width}`);
      }
    }
  }
  // Exercise the real drawer and search at the smallest width.
  await page.setViewportSize({ width: 320, height: 900 });
  await page.goto(new URL('/', base).href);
  await page.locator('#menuToggle').click();
  assert.equal(await page.locator('#menuToggle').getAttribute('aria-expanded'), 'true');
  await page.keyboard.press('Escape');
  assert.equal(await page.locator('#menuToggle').getAttribute('aria-expanded'), 'false');
  const mobileSearch = page.locator('.jhd-header-actions a[aria-label="جستجو"]');
  assert.equal(await mobileSearch.isVisible(), true);
  await Promise.all([page.waitForURL(/search/), mobileSearch.click()]);
  await page.locator('#archive-search-query').fill('قرآن');
  await Promise.all([page.waitForURL(url => url.searchParams.get('q') === 'قرآن'), page.locator('.jhd-search-form button[type=submit]').click()]);
  assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth), false);
  // Share feedback must be visible even while the comments panel is closed.
  await page.goto(new URL('/articles/aql-in-religion', base).href);
  const toggle = page.locator('[data-comments-toggle]');
  if (await toggle.getAttribute('aria-expanded') === 'true') await toggle.click();
  await page.evaluate(() => {
    Object.defineProperty(navigator, 'share', { configurable: true, value: undefined });
    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText: async text => { window.__sharedUrl = text; } } });
  });
  await page.locator('[data-share-button]').click();
  await page.locator('[data-share-status]').waitFor({ state: 'visible' });
  assert.match(await page.locator('[data-share-status]').innerText(), /کپی شد/);
  assert.ok(await page.evaluate(() => Boolean(window.__sharedUrl)));
  await page.goto(new URL('/books/usul-aqaid', base).href);
  await page.evaluate(() => {
    Object.defineProperty(navigator, 'share', { configurable: true, value: undefined });
    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText: async text => { window.__sharedUrl = text; } } });
  });
  await page.locator('[data-share-button]').click();
  await page.locator('[data-share-status]').waitFor({ state: 'visible' });
  assert.match(await page.evaluate(() => window.__sharedUrl), /^https?:\/\//, 'book share URL is absolute');
  await page.goto(new URL('/articles/aql-in-religion', base).href);
  await page.locator('.jhd-engage-share summary').click();
  assert.equal(await page.locator('.jhd-engage-share a[href*="t.me"]').isVisible(), true);
  assert.equal(await page.locator('.jhd-engage-share a[href*="wa.me"]').isVisible(), true);

  // Seed seven approved comments on the fixture only to exercise real paging.
  const insert = db.prepare("INSERT INTO content_comments (ref_type, ref_id, user_id, body, status) VALUES ('post', 4, 1, ?, 'approved')");
  for (let i = 0; i < 7; i++) insert.run(`${prefix} approved ${i}`);
  await page.goto(new URL('/login', base).href);
  await page.locator('[name=identifier]').fill(process.env.TEST_ADMIN_USERNAME || 'admin');
  await page.locator('[name=password]').fill(process.env.TEST_ADMIN_PASSWORD || 'TestAdmin123!@#');
  await Promise.all([page.waitForURL(/admin\/dashboard/), page.locator('.jhd-auth-form [type=submit]').click()]);
  assert.equal(await page.locator('#upgrade-status-title').isVisible(), true, 'super-admin sees upgrade status');
  const editor = await browser.newPage();
  await editor.goto(new URL('/login', base).href);
  await editor.locator('[name=identifier]').fill('editor');
  await editor.locator('[name=password]').fill(process.env.TEST_ADMIN_PASSWORD || 'TestAdmin123!@#');
  await Promise.all([editor.waitForURL(/admin\/dashboard/), editor.locator('.jhd-auth-form [type=submit]').click()]);
  assert.equal(await editor.locator('#upgrade-status-title').count(), 0, 'content admin without settings permission cannot see upgrade status');
  await editor.close();
  await page.goto(new URL('/articles/aql-in-religion', base).href);
  assert.equal(await page.locator('[data-comment-list] .jhd-comment').count(), 5, 'fixture and server use same DB');
  await page.evaluate(() => { window.__noRefreshMarker = 'alive'; });
  const like = page.locator('[data-like-button]');
  const prior = await like.getAttribute('aria-pressed');
  await Promise.all([page.waitForResponse(r => r.url().includes('/api/interactions/likes') && r.request().method() === 'POST' && r.status() === 200), like.click()]);
  assert.notEqual(await like.getAttribute('aria-pressed'), prior);
  likeWasChanged = true;
  assert.equal(await page.evaluate(() => window.__noRefreshMarker), 'alive', 'like did not refresh');
  await Promise.all([page.waitForResponse(r => r.url().includes('/api/interactions/comments') && r.request().method() === 'GET' && r.status() === 200), page.locator('[data-load-more]').click()]);
  assert.equal(await page.locator('[data-comment-list] .jhd-comment').count(), 7);
  assert.equal(await page.evaluate(() => window.__noRefreshMarker), 'alive', 'pagination did not refresh');
  await page.locator('[data-reply-to]').first().click();
  assert.equal(await page.locator('[data-reply-chip]').isVisible(), true);
  assert.notEqual(await page.locator('[data-comment-parent]').inputValue(), '');
  await page.locator('[data-cancel-reply]').click();
  assert.equal(await page.locator('[data-reply-chip]').isVisible(), false, 'cancel reply closes chip');
  assert.equal(await page.locator('[data-comment-parent]').inputValue(), '', 'cancel reply clears parent');
  await page.locator('[data-reply-to]').first().click();
  const replyText = `${prefix} pending reply`;
  await page.locator('[data-comment-input]').fill(replyText);
  await Promise.all([page.waitForResponse(r => r.url().includes('/api/interactions/comments') && r.request().method() === 'POST' && r.status() === 201), page.locator('[data-comment-submit]').click()]);
  await page.getByText(replyText).waitFor();
  assert.equal(await page.getByText(replyText).locator('xpath=ancestor::div[contains(@class,"jhd-comment__replies")]').count(), 1, 'reply is nested');
  assert.equal(await page.evaluate(() => window.__noRefreshMarker), 'alive', 'comment did not refresh');
  assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth), false, 'mobile filled comments do not overflow');
  for (const width of [390, 1280]) {
    await page.setViewportSize({ width, height: 900 });
    await page.evaluate(() => window.scrollTo(0, 0));
    await page.screenshot({ path: path.join(out, `after-comments-${width}.png`), fullPage: true });
  }
  const guest = await browser.newPage();
  await guest.goto(new URL('/articles/aql-in-religion', base).href);
  assert.equal(await guest.getByText(replyText).count(), 0, 'pending reply hidden from guest');
  await guest.close();
  assert.deepEqual(errors, [], 'no browser script errors');
  console.log('V3 browser: 8 routes × 7 widths, menu/search, share, role access, login, likes, paging, reply/cancel, pending privacy and no-refresh passed.');
} finally {
  if (likeWasChanged && browserPage) {
    try {
      await Promise.all([browserPage.waitForResponse(r => r.url().includes('/api/interactions/likes') && r.request().method() === 'POST', { timeout: 5000 }), browserPage.locator('[data-like-button]').click()]);
    } catch (error) { console.error('WARNING: fixture like cleanup failed:', error.message); }
  }
  db.prepare('DELETE FROM content_comments WHERE body LIKE ?').run(prefix + '%');
  db.close();
  await browser.close();
}
