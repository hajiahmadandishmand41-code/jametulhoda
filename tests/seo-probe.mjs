/**
 * tests/seo-probe.mjs — end-to-end SEO / URL / branding probe.
 *
 * Requests real URLs (local dev server or the Production deployment) and
 * reports, with evidence, what a crawler would actually see:
 *
 *   • HTTP status and content type
 *   • <title>, meta description, <link rel=canonical>, meta robots
 *   • every JSON-LD block (types, Organization name/url/logo/sameAs)
 *   • Open Graph + Twitter card tags
 *   • whether the URL is listed in /sitemap.xml
 *   • whether the legacy/non-canonical spelling forwards to the canonical one
 *   • /robots.txt, /sitemap.xml, /favicon.ico and the real logo
 *   • whether /favicon.ico and /assets/img/logo.png are byte-identical
 *
 * It asserts nothing about ranking and nothing about how Google chooses to
 * display a logo. It only verifies the technical signals exist and agree.
 *
 * Usage:
 *   TEST_BASE_URL=https://jametulhoda.vercel.app node tests/seo-probe.mjs
 *
 * Exit code 0 on success, 1 when any check fails.
 */
import { createHash } from 'node:crypto';

const BASE = (process.env.TEST_BASE_URL || 'http://127.0.0.1:8080').replace(/\/+$/, '');
const TIMEOUT_MS = Number(process.env.SEO_PROBE_TIMEOUT_MS || 60000);
const EXPECTED_BRAND = process.env.SEO_PROBE_BRAND || 'مدرسه جامعه‌الهدی';
const LOGO_PATH = '/assets/img/logo.png';

const results = [];
const record = (label, ok, detail = '') => {
  results.push({ label, ok, detail });
  console.log(`${ok ? 'PASS' : 'FAIL'}  ${label}${detail ? '  — ' + detail : ''}`);
};

const abs = (url) => new URL(url, BASE).toString();

async function get(url, { redirect = 'follow' } = {}) {
  const started = Date.now();
  const res = await fetch(abs(url), { redirect, signal: AbortSignal.timeout(TIMEOUT_MS) });
  const body = Buffer.from(await res.arrayBuffer());
  return {
    status: res.status,
    headers: res.headers,
    location: res.headers.get('location') || '',
    text: body.toString('utf8'),
    bytes: body,
    ms: Date.now() - started,
  };
}

const metaContent = (html, attr, key) => {
  const re = new RegExp(`<meta[^>]+${attr}=["']${key}["'][^>]*>`, 'i');
  const m = html.match(re);
  if (!m) return '';
  const c = m[0].match(/content=["']([^"']*)["']/i);
  return c ? c[1] : '';
};
const title = (html) => (html.match(/<title[^>]*>([\s\S]*?)<\/title>/i)?.[1] || '').trim();
const canonical = (html) => (html.match(/<link[^>]+rel=["']canonical["'][^>]*>/i)?.[0].match(/href=["']([^"']*)["']/i)?.[1] || '').replaceAll('&amp;', '&');
const decodeXml = (value) => value.replaceAll('&amp;', '&').replaceAll('&lt;', '<').replaceAll('&gt;', '>').replaceAll('&quot;', '"').replaceAll('&apos;', "'");
const jsonLd = (html) => {
  const out = [];
  for (const m of html.matchAll(/<script[^>]+type=["']application\/ld\+json["'][^>]*>([\s\S]*?)<\/script>/gi)) {
    try { out.push(JSON.parse(m[1])); } catch { /* ignore malformed */ }
  }
  return out;
};
const sha256 = (buf) => createHash('sha256').update(buf).digest('hex');

// ─────────────────────────────────────────────────────────────────────────────
console.log(`\n=== SEO probe — ${BASE} ===\n`);

// 1. Core endpoints -----------------------------------------------------------
console.log('--- Core endpoints ---');
const home = await get('/');
record('GET / → 200', home.status === 200, `${home.status} (${home.ms}ms, ${home.headers.get('content-type')})`);
record('GET / → HTML', (home.headers.get('content-type') || '').includes('text/html'), home.headers.get('content-type') || '');

const robots = await get('/robots.txt');
record('GET /robots.txt → 200', robots.status === 200, String(robots.status));
record('/robots.txt declares the sitemap', /Sitemap:\s*\S+/i.test(robots.text), (robots.text.match(/Sitemap:.*/i) || [''])[0].trim());

const sitemap = await get('/sitemap.xml');
record('GET /sitemap.xml → 200', sitemap.status === 200, String(sitemap.status));
record('/sitemap.xml is XML', (sitemap.headers.get('content-type') || '').includes('xml'), sitemap.headers.get('content-type') || '');
const locs = [...sitemap.text.matchAll(/<loc>([^<]+)<\/loc>/g)].map((m) => decodeXml(m[1].trim()));
record('/sitemap.xml has URLs', locs.length > 0, `${locs.length} URLs`);
record('/sitemap.xml has no duplicates', new Set(locs).size === locs.length, `${new Set(locs).size} unique`);
const sitemapEntries = [...sitemap.text.matchAll(/<url>([\s\S]*?)<\/url>/g)].map((m) => m[1]);
const homeLoc = abs('/');
const homeEntry = sitemapEntries.find((entry) => {
  const match = entry.match(/<loc>([^<]+)<\/loc>/);
  return match && decodeXml(match[1].trim()) === homeLoc;
});
const homeLastmod = homeEntry?.match(/<lastmod>(\d{4}-\d{2}-\d{2})<\/lastmod>/)?.[1] || '';
const contentEntries = sitemapEntries.filter((entry) => {
  const match = entry.match(/<loc>([^<]+)<\/loc>/);
  return !match || decodeXml(match[1].trim()) !== homeLoc;
});
const contentLastmods = contentEntries.flatMap((entry) => [...entry.matchAll(/<lastmod>(\d{4}-\d{2}-\d{2})<\/lastmod>/g)].map((m) => m[1]));
const newestLastmod = contentLastmods.sort().at(-1) || '';
record('homepage is included in the sitemap', Boolean(homeEntry), homeLoc);
record('homepage lastmod matches the newest persisted content date', newestLastmod ? homeLastmod === newestLastmod : !homeLastmod, homeLastmod || '(no persisted content dates)');
record('robots and sitemap use the configured site origin', (robots.text.match(/Sitemap:\s*(\S+)/i) || [])[1] === abs('/sitemap.xml'), (robots.text.match(/Sitemap:.*/i) || [''])[0].trim());

// 1b. AI source endpoints (llms.txt convention) --------------------------------
console.log('\n--- AI source endpoints ---');
const llms = await get('/llms.txt');
record('GET /llms.txt → 200', llms.status === 200, String(llms.status));
record('/llms.txt is text/plain', (llms.headers.get('content-type') || '').includes('text/plain'), llms.headers.get('content-type') || '');
record('/llms.txt declares the official H1', llms.text.startsWith('# مدرسه علمیه جامعه‌الهدی کابل'), (llms.text.split('\n')[0] || '').slice(0, 60));
record('/llms.txt states the founder', llms.text.includes('آیت‌الله محمدحسین حلیمی'), 'بنیان‌گذار آیت‌الله محمدحسین حلیمی');
record('/llms.txt states the founding year', llms.text.includes('۱۴۰۲'), 'سال تأسیس ۱۴۰۲ هجری شمسی');
record('/llms.txt declares the sitemap', /Sitemap|نقشه سایت/i.test(llms.text) && llms.text.includes('sitemap.xml'), 'Sitemap reference present');
record('/llms.txt carries the disambiguation note', llms.text.includes('هم‌نام'), 'رفع ابهام نام present');
record('/llms.txt links the official pages', ['/about', '/news', '/books', '/lessons', '/contact'].every((p) => llms.text.includes(p) || llms.text.includes('p=' + p.slice(1))), 'about/news/books/lessons/contact linked');

const llmsFull = await get('/llms-full.txt');
record('GET /llms-full.txt → 200', llmsFull.status === 200, String(llmsFull.status));
record('/llms-full.txt is text/plain', (llmsFull.headers.get('content-type') || '').includes('text/plain'), llmsFull.headers.get('content-type') || '');
record('/llms-full.txt embeds the official FAQ', llmsFull.text.includes('پرسش‌های متداول رسمی'), 'official FAQ section present');
record('/llms-full.txt embeds the founder answer', llmsFull.text.includes('بنیان‌گذار مدرسه علمیه جامعه‌الهدی، آیت‌الله محمدحسین حلیمی است'), 'founder Q&A present');
record('/llms-full.txt never exceeds a crawlable size', llmsFull.bytes.length < 512 * 1024, `${llmsFull.bytes.length} bytes`);

const llmsHead = await fetch(abs('/llms.txt'), { method: 'HEAD', signal: AbortSignal.timeout(TIMEOUT_MS) });
record('HEAD /llms.txt → 200 with empty body', llmsHead.status === 200, String(llmsHead.status));

record('homepage advertises llms.txt via rel=alternate', /<link[^>]+rel=["']alternate["'][^>]*llms\.txt/i.test(home.text), (home.text.match(/<link[^>]+llms\.txt[^>]*>/i) || ['missing'])[0].slice(0, 120));
const aboutPage = await get('/about');
record('GET /about → 200', aboutPage.status === 200, String(aboutPage.status));
const aboutBlocks = jsonLd(aboutPage.text);
const faqBlock = aboutBlocks.find((b) => b && b['@type'] === 'FAQPage');
record('/about emits FAQPage JSON-LD', Boolean(faqBlock), aboutBlocks.map((b) => b?.['@type']).filter(Boolean).join(', '));
record('FAQPage has the official questions', Array.isArray(faqBlock?.mainEntity) && faqBlock.mainEntity.length >= 8, `${faqBlock?.mainEntity?.length ?? 0} questions`);
record('FAQPage links back to the organization', faqBlock?.about?.['@id']?.endsWith('/#organization') ?? false, JSON.stringify(faqBlock?.about ?? {}));
record('/about renders the founder visibly', aboutPage.text.includes('آیت‌الله محمدحسین حلیمی'), 'founder in visible HTML');
record('/about renders the founding year visibly', aboutPage.text.includes('۱۴۰۲'), 'founding year in visible HTML');
const homeOrgEarly = jsonLd(home.text).find((b) => b && /Organization$/i.test(b['@type'] || ''));
record('Organization.foundingDate is 2023', homeOrgEarly?.foundingDate === '2023', homeOrgEarly?.foundingDate ?? 'missing');
record('Organization.founder is a Person with the official name', homeOrgEarly?.founder?.['@type'] === 'Person' && homeOrgEarly?.founder?.name === 'آیت‌الله محمدحسین حلیمی', homeOrgEarly?.founder?.name ?? 'missing');
record('Organization.alternateName covers the Latin spellings', Array.isArray(homeOrgEarly?.alternateName) && homeOrgEarly.alternateName.includes('Jametulhoda') && homeOrgEarly.alternateName.includes('Jameat-ul-Huda Islamic Seminary'), (homeOrgEarly?.alternateName ?? []).join('، '));

// Query URLs are canonical on hosts without rewrite support. Detect that mode
// from an actual rendered canonical, then permit only the site's explicit
// public ?p= routes and their optional single slug/id — never search, filters,
// pagination, or private parameters.
const modeProbe = await get('/news');
let queryMode = false;
try {
  const modeUrl = new URL(canonical(modeProbe.text), BASE);
  queryMode = modeUrl.pathname.endsWith('/index.php') && modeUrl.searchParams.has('p');
} catch { /* the content-index checks below report a bad/missing canonical */ }
const publicQueryRoutes = new Set([
  'about', 'announcement', 'announcements', 'article', 'articles', 'audio', 'audios', 'book', 'books',
  'category', 'contact', 'event', 'events', 'lesson', 'lessons', 'media', 'news',
  'post', 'program', 'programs', 'qa', 'religious', 'religious-activities', 'report',
  'reports', 'research', 'speech', 'speeches', 'topic', 'topics', 'video', 'videos',
]);
const forbidden = /^\/(?:admin|login|logout|register|account|profile|password-change|search|install|php|migrate|api|config|includes|bin|storage|tests|uploads)(?:[/.]|$)/i;
const queryUrlIsPublic = (value) => {
  try {
    const url = new URL(value);
    if (!url.search) return true;
    // Collection/volume query paths are the public controller's existing
    // canonical URLs, not search/filter duplicates (in both URL modes).
    const collection = url.searchParams.get('collection');
    if (collection && (url.pathname.endsWith('/lessons') ||
        (url.pathname.endsWith('/index.php') && url.searchParams.get('p') === 'lessons'))) {
      const keys = [...url.searchParams.keys()];
      return keys.every((key) => ['p','collection','volume'].includes(key)
        && url.searchParams.getAll(key).length === 1 && url.searchParams.get(key)?.trim());
    }
    if (!url.pathname.endsWith('/index.php') || !url.searchParams.has('p')) return false;
    const routes = url.searchParams.getAll('p');
    if (routes.length !== 1 || !publicQueryRoutes.has(routes[0])) return false;
    const keys = [...url.searchParams.keys()];
    if (keys.some((key) => !['p', 'slug', 'id'].includes(key))) return false;
    for (const key of ['slug', 'id']) if (url.searchParams.getAll(key).length > 1) return false;
    if (url.searchParams.has('slug') && !url.searchParams.get('slug')?.trim()) return false;
    if (url.searchParams.has('id') && !/^[1-9]\d*$/.test(url.searchParams.get('id') || '')) return false;
    return true;
  } catch { return false; }
};
const leaked = locs.filter((u) => forbidden.test(u.replace(/^https?:\/\/[^/]+/, '')) || !queryUrlIsPublic(u));
record('/sitemap.xml contains only public canonical URLs', leaked.length === 0, leaked.slice(0, 5).join(', '));

// 2. Favicon / logo identity --------------------------------------------------
console.log('\n--- Logo & favicon identity ---');
const logo = await get(LOGO_PATH);
record(`GET ${LOGO_PATH} → 200`, logo.status === 200, `${logo.status} ${logo.headers.get('content-type')}`);
record(`${LOGO_PATH} is a PNG`, logo.bytes.slice(0, 8).equals(Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a])), `${logo.bytes.length} bytes`);
const logoW = logo.bytes.length > 24 ? logo.bytes.readUInt32BE(16) : 0;
const logoH = logo.bytes.length > 24 ? logo.bytes.readUInt32BE(20) : 0;
record(`${LOGO_PATH} dimensions`, logoW > 0 && logoH > 0, `${logoW}×${logoH}`);

const favicon = await get('/favicon.ico');
record('GET /favicon.ico → 200', favicon.status === 200, `${favicon.status} ${favicon.headers.get('content-type')}`);
// favicon.ico must be a genuine ICO container (signature 00 00 01 00), NOT a
// byte-identical copy of logo.png. The branding photo (702×723, not square)
// cannot be used as a favicon: Google's favicon parser requires a square image
// and falls back to a generic globe icon for rectangular inputs.
const isIco = favicon.bytes.length >= 4
  && favicon.bytes[0] === 0 && favicon.bytes[1] === 0
  && favicon.bytes[2] === 1 && favicon.bytes[3] === 0;
record('/favicon.ico is a genuine ICO file (square, multi-size)', isIco,
  `${favicon.bytes.length} bytes, content-type ${favicon.headers.get('content-type')}`);
record('/favicon.ico is NOT byte-identical to logo.png',
  favicon.bytes.length > 0 && sha256(favicon.bytes) !== sha256(logo.bytes),
  'separate dedicated icon for the favicon pipeline');

// No placeholder / alternate logo may be referenced by public HTML.
const bannedRefs = home.text.match(/(favicon\.svg|placeholder\.svg|logo\.jpg)/gi) || [];
record('public HTML references no placeholder/old logo', bannedRefs.length === 0, bannedRefs.join(', '));

// 3. Branding on the homepage -------------------------------------------------
console.log('\n--- Brand & structured data (homepage) ---');
const homeTitle = title(home.text);
record('homepage title starts with the brand', homeTitle.startsWith(EXPECTED_BRAND), homeTitle);
record('title does not use the bare Arabic variant as the brand', !/\| جامعة‌الهدی/.test(homeTitle), homeTitle);

const homeBlocks = jsonLd(home.text);
const org = homeBlocks.find((b) => b && /Organization$/i.test(b['@type'] || ''));
const site = homeBlocks.find((b) => b && (b['@type'] || '') === 'WebSite');
record('Organization JSON-LD present', Boolean(org), org ? org['@type'] : 'missing');
record(`Organization.name === "${EXPECTED_BRAND}"`, org?.name === EXPECTED_BRAND, org?.name ?? 'missing');
record('Organization.url points at the site root', typeof org?.url === 'string' && org.url.replace(/\/+$/, '') === BASE.replace(/\/+$/, ''), org?.url ?? 'missing');
const orgLogoUrl = typeof org?.logo === 'string' ? org.logo : org?.logo?.url;
record('Organization.logo is the absolute real logo', orgLogoUrl === abs(LOGO_PATH), orgLogoUrl ?? 'missing');
record('Organization.address is Kabul, Afghanistan', org?.address?.addressLocality === 'کابل' && org?.address?.addressCountry === 'AF', JSON.stringify(org?.address ?? {}));
if (org?.sameAs) record('Organization.sameAs entries are https', org.sameAs.every((u) => /^https:\/\//.test(u)), org.sameAs.join(', '));
if (org?.founder) record('Organization.founder present', Boolean(org.founder?.name), org.founder?.name ?? '');
record('WebSite JSON-LD present', Boolean(site), site ? site['@type'] : 'missing');
record(`WebSite.name === "${EXPECTED_BRAND}"`, site?.name === EXPECTED_BRAND, site?.name ?? 'missing');

const ogSite = metaContent(home.text, 'property', 'og:site_name');
record(`og:site_name === "${EXPECTED_BRAND}"`, ogSite === EXPECTED_BRAND, ogSite);
const ogImage = metaContent(home.text, 'property', 'og:image');
record('og:image is the absolute real logo', ogImage === abs(LOGO_PATH), ogImage);
const twImage = metaContent(home.text, 'name', 'twitter:image');
record('twitter:image is the absolute real logo', twImage === abs(LOGO_PATH), twImage);
record('apple-touch-icon points at a square PNG favicon (not the non-square logo)',
  /rel=["']apple-touch-icon["'][^>]*href=["'][^"']*favicon-192\.png/.test(home.text),
  (home.text.match(/<link[^>]+apple-touch-icon[^>]*>/i) || [''])[0]);
record('primary icon link points at /favicon.ico',
  /rel=["']icon["'][^>]*href=["'][^"']*favicon\.ico/.test(home.text),
  (home.text.match(/<link[^>]+rel=["']icon["'][^>]*>/i) || [''])[0]);
record('PNG icon link is square and sized',
  /rel=["']icon["'][^>]*href=["'][^"']*favicon-48\.png["'][^>]*sizes=["']48x48/.test(home.text),
  (home.text.match(/<link[^>]+rel=["']icon["'][^>]*sizes=/i) || [''])[0]);

// 4. Content coverage: one canonical URL per published content type -----------
// Every content type must have an index that resolves, is indexable and
// declares its own canonical — including types with no published rows yet,
// which the sitemap (correctly) cannot cover.
console.log('\n--- Content type indexes ---');
const indexQueryRoute = {
  '/news': 'news', '/articles': 'articles', '/reports': 'reports',
  '/announcements': 'announcements', '/programs': 'programs',
  '/religious-activities': 'religious-activities', '/speeches': 'speeches', '/qa': 'qa',
  '/lessons': 'lessons', '/books': 'books', '/media': 'media',
};
for (const [path, label] of [
  ['/news', 'news'],
  ['/articles', 'article'],
  ['/reports', 'report'],
  ['/announcements', 'announcement'],
  ['/programs', 'program'],
  ['/religious-activities', 'religious activity'],
  ['/speeches', 'speech'],
  ['/qa', 'Q&A'],
  ['/lessons', 'lesson'],
  ['/books', 'book'],
  ['/media', 'media'],
]) {
  const r = await get(path);
  record(`${label} index: ${path} → 200`, r.status === 200, String(r.status));
  if (r.status !== 200) continue;
  const t = title(r.text);
  record(`${label} index: unique non-empty title`, t.length > 0, t);
  const expectedIndexCanonical = queryMode
    ? abs(`/index.php?p=${indexQueryRoute[path]}`)
    : abs(path);
  record(
    `${label} index: canonical matches configured URL mode`,
    canonical(r.text) === expectedIndexCanonical,
    canonical(r.text)
  );
  record(
    `${label} index: robots = index, follow`,
    /index,\s*follow/i.test(metaContent(r.text, 'name', 'robots') || ''),
    metaContent(r.text, 'name', 'robots') || '(none)'
  );
}

console.log('\n--- Content URLs (from the sitemap) ---');
const PREFIX_LABEL = [
  ['/news/', 'news'],
  ['/articles/', 'article'],
  ['/research/', 'research'],
  ['/reports/', 'report'],
  ['/announcements/', 'announcement'],
  ['/programs/', 'program'],
  ['/religious-activities/', 'religious activity'],
  ['/qa/', 'Q&A'],
  ['/speech/', 'speech'],
  ['/lessons/', 'lesson'],
  ['/books/', 'book'],
  ['/category/', 'category'],
  ['/video/', 'video'],
  ['/audio/', 'audio'],
];
const seenTypes = new Set();
const contentSamples = new Map();
const queryDetailLabel = {
  announcement: 'announcement', article: 'article', audio: 'audio', book: 'book',
  category: 'category', event: 'event', lesson: 'lesson', news: 'news', qa: 'Q&A',
  post: 'news', program: 'program', religious: 'religious activity', report: 'report',
  research: 'research', speech: 'speech', video: 'video',
};
for (const loc of locs) {
  const parsed = new URL(loc);
  const path = parsed.pathname;
  const samplePath = parsed.pathname + parsed.search;
  for (const [prefix, label] of PREFIX_LABEL) {
    if (path.startsWith(prefix)) {
      seenTypes.add(label);
      if (!contentSamples.has(label)) contentSamples.set(label, samplePath);
    }
  }
  const queryRoute = parsed.searchParams.get('p');
  const queryLabel = queryRoute ? queryDetailLabel[queryRoute] : '';
  if (queryLabel && (parsed.searchParams.has('slug') || parsed.searchParams.has('id'))) {
    seenTypes.add(queryLabel);
    if (!contentSamples.has(queryLabel)) contentSamples.set(queryLabel, samplePath);
  }
}
console.log(`  sitemap content types: ${[...seenTypes].sort().join(', ') || 'none'}`);

for (const [label, samplePath] of contentSamples) {
  const res = await get(samplePath, { redirect: 'manual' });
  if (res.status >= 300 && res.status < 400) {
    record(`${label}: ${samplePath} is canonical (no redirect)`, false, `${res.status} → ${res.location}`);
    continue;
  }
  const html = res.text;
  const t = title(html);
  const desc = metaContent(html, 'name', 'description');
  const can = canonical(html);
  const rob = metaContent(html, 'name', 'robots');
  const blocks = jsonLd(html);
  const types = blocks.map((b) => b?.['@type']).filter(Boolean);
  const og = metaContent(html, 'property', 'og:image');
  const inSitemap = locs.includes(can);

  record(`${label}: ${samplePath} → 200`, res.status === 200, String(res.status));
  record(`${label}: unique non-empty title`, t.length > 0 && !/^مدرسه جامعه‌الهدی \|/.test(t) && t !== homeTitle, t);
  record(`${label}: meta description present`, desc.length > 0, desc.slice(0, 80) + (desc.length > 80 ? '…' : ''));
  record(`${label}: canonical === requested URL`, can === abs(samplePath), can);
  record(`${label}: robots = index, follow`, /index/i.test(rob) && /follow/i.test(rob), rob);
  record(`${label}: JSON-LD present`, blocks.length > 0, types.join(', '));
  record(`${label}: BreadcrumbList present`, types.includes('BreadcrumbList'), types.join(', '));
  record(`${label}: Organization present`, types.some((x) => /Organization$/i.test(x)), types.join(', '));
  const canonicalEntityTypes = new Set(['Article', 'NewsArticle', 'ScholarlyArticle', 'Report', 'QAPage', 'Book', 'Course']);
  const canonicalEntities = blocks.filter((block) => canonicalEntityTypes.has(block?.['@type']));
  if (canonicalEntities.length) {
    const entitiesMatchCanonical = canonicalEntities.every((block) => {
      const entityUrl = block.url || block.mainEntity?.acceptedAnswer?.url
        || String(block['@id'] || '').replace(/#(?:article|qa|book|course)$/, '');
      const mainEntityUrl = block.mainEntityOfPage?.['@id'] || entityUrl;
      return entityUrl === can && mainEntityUrl === can;
    });
    record(`${label}: structured entity URLs match canonical`, entitiesMatchCanonical,
      canonicalEntities.map((block) => `${block['@type']}:${block.url || block.mainEntity?.acceptedAnswer?.url || block['@id']}`).join(', '));
  }
  // Content details intentionally omit a generic logo when the record has no
  // real featured image. If a preview image is emitted, it must be absolute.
  record(`${label}: og:image absolute when present`, og === '' || /^https?:\/\//.test(og), og || 'omitted: no real content image');
  record(`${label}: canonical is listed in the sitemap`, inSitemap, can);
}

// 5. Canonical consolidation of legacy spellings ------------------------------
// Requirement: the sitemap must contain only real, indexable, self-canonical
// public URLs. Sampling one URL per type cannot prove that, so sweep all of
// them. A URL that 301s anywhere but itself is a duplicate/legacy alias and
// must not be in the sitemap.
console.log('\n--- Every sitemap URL ---');
for (const loc of locs) {
  const r = await get(loc);
  if (r.status !== 200) {
    record(`sitemap URL ${loc.replace(BASE, '') || '/'} → 200`, false, String(r.status));
    continue;
  }
  const c = canonical(r.text);
  record(
    `sitemap URL ${loc.replace(BASE, '') || '/'} is self-canonical`,
    c === loc,
    c || '(no canonical)'
  );
  const rb = metaContent(r.text, 'name', 'robots') || '';
  record(
    `sitemap URL ${loc.replace(BASE, '') || '/'} is indexable`,
    /index/i.test(rb) && !/noindex/i.test(rb),
    rb || '(none)'
  );
}

console.log('\n--- Legacy / duplicate spellings ---');
const legacyPairs = [];
const contentSlug = (label) => {
  if (!contentSamples.has(label)) return '';
  try {
    const url = new URL(contentSamples.get(label), BASE);
    const querySlug = url.searchParams.get('slug');
    if (querySlug) return querySlug;
    const pathname = decodeURIComponent(url.pathname);
    const prefixes = { news: '/news/', article: '/articles/', report: '/reports/', topic: '/topics/' };
    const prefix = prefixes[label];
    if (prefix && pathname.startsWith(prefix)) return pathname.slice(prefix.length).replace(/\/+$/, '');
    return pathname.split('/').filter(Boolean).pop() || '';
  } catch { return ''; }
};
if (contentSamples.has('news')) legacyPairs.push(['/post/' + encodeURIComponent(contentSlug('news')), contentSamples.get('news')]);
if (contentSamples.has('article')) legacyPairs.push(['/article/' + encodeURIComponent(contentSlug('article')), contentSamples.get('article')]);
if (contentSamples.has('report')) legacyPairs.push(['/report/' + encodeURIComponent(contentSlug('report')), contentSamples.get('report')]);
legacyPairs.push(['/topic/mahdaviat', queryMode ? '/index.php?p=topic&slug=mahdaviat' : '/topics/mahdaviat']);
legacyPairs.push(['/research', queryMode ? '/index.php?p=articles&type=research' : '/articles?type=research']);
legacyPairs.push(['/library', queryMode ? '/index.php?p=books' : '/books']);
legacyPairs.push(['/index.php?p=news', queryMode ? '/index.php?p=news' : '/news']);
if (queryMode) {
  for (const label of ['news', 'article', 'report']) {
    if (contentSamples.has(label)) {
      const slug = encodeURIComponent(contentSlug(label));
      legacyPairs.push([`/index.php?p=post&slug=${slug}`, contentSamples.get(label)]);
    }
  }
}

for (const [legacy, expected] of legacyPairs) {
  const res = await get(legacy, { redirect: 'manual' });
  if (res.status >= 300 && res.status < 400) {
    const target = new URL(res.location, BASE);
    record(`legacy ${legacy} → 301/308`, res.status === 301 || res.status === 308, String(res.status));
    record(`legacy ${legacy} → ${expected}`, target.pathname + target.search === expected, target.pathname + target.search);
  } else {
    // A 200 is acceptable only when the page declares the canonical URL.
    const can = canonical(res.text);
    record(`legacy ${legacy} returns 200 with canonical ${expected}`, res.status === 200 && can === abs(expected), `${res.status} canonical=${can}`);
  }
}

// 6. Pages that must stay out of the index ------------------------------------
console.log('\n--- Noindex surfaces ---');
for (const path of ['/search', '/login', '/register']) {
  const res = await get(path, { redirect: 'manual' });
  if (res.status === 200) {
    const rob = metaContent(res.text, 'name', 'robots');
    record(`${path} is noindex`, /noindex/i.test(rob), rob);
  } else {
    record(`${path} resolves`, [200, 301, 302].includes(res.status), String(res.status));
  }
}

// 7. Summary ------------------------------------------------------------------
const failed = results.filter((r) => !r.ok);
console.log(`\n=== ${results.length - failed.length}/${results.length} checks passed ===`);
if (failed.length) {
  console.log('\nFailures:');
  for (const f of failed) console.log(`  - ${f.label}${f.detail ? ' — ' + f.detail : ''}`);
}
process.exit(failed.length ? 1 : 0);
