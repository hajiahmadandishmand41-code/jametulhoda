# بهینه‌سازی منبع رسمی برای موتورهای جست‌وجو و ایجنت‌های هوش مصنوعی (Universal AI Source Optimization)

این سند نتیجهٔ ممیزی و پیاده‌سازی زیرساخت «جامعه‌الهدی به‌عنوان منبع مستقیم و معتبر» را ثبت می‌کند و
مکمّل «docs/seo-url-branding-audit.md» است. هر ادعا با روشی که می‌توان آن را دوباره سنجید همراه است.

## ۱) وضعیت اولیه (پیش از تغییر)

| سطح | وضعیت اولیه |
|---|---|
| `robots.txt` | فقط `User-agent: *` با فهرست Disallow مسیرهای خصوصی + `Sitemap:`؛ بدون تفکیک خزنده‌های جست‌وجو/آموزش/دریافت و بدون گروه صریح AI |
| `sitemap.xml` | موجود و پویا از دیتابیس (فقط محتوای published، lastmod واقعی) — **بدون تغییر حفظ شد** |
| `llms.txt` / `llms-full.txt` | **وجود نداشت** |
| ساختار داده (JSON-LD) | EducationalOrganization + WebSite + BreadcrumbList + Article/NewsArticle/Book/... موجود؛ ولی `foundingDate`، کالبد بنیان‌گذار کامل (`@id`, jobTitle)، `alternateName` برای WebSite، slogan و رفع ابهام هم‌نام‌ها نبود |
| FAQ مؤسسه | نبود (نه نمایان، نه FAQPage JSON-LD، نه در فایل AI) |
| `lang` | `fa` روی صفحات عمومی و چند صفحهٔ خطا |
| نام‌های لاتین مؤسسه | فقط «Jametulhoda» در alternateName سازمانی؛ «Jamiat al-Huda Kabul» و «Jameat-ul-Huda Islamic Seminary» ثبت نشده بودند |
| hreflang | نبود (سایت تک‌زبانه fa-AF است) |
| IndexNow | در کد نبود (و به credential نیاز دارد — بخش ۶) |

## ۲) فایل‌های ایجادشده

| فایل | نقش |
|---|---|
| `includes/llms.php` | تولید پویای `llms.txt` و `llms-full.txt` از همان ثابت‌ها و helperهای صفحات واقعی (url/canonical، `jhd_institution_faq()`، `postUrl/bookUrl/lessonUrl/topicUrl`). بدون دیتابیس هم هویت/صفحات/FAQ تولید می‌شود؛ بخش «تازه‌ترین محتوا» best-effort است و در خطای DB آن بخش حذف می‌شود نه اینکه ۵۰۳ برگردد |
| `llms.php` | اندپوینت HTTP (`/llms.txt`, `/llms-full.txt`) با `Content-Type: text/plain; charset=utf-8`, کش ۵ دقیقه، HEAD بدون بدنه، و fallback هویت‌محور در خطای تولید |
| `docs/ai-source-optimization.md` | همین سند |

## ۳) فایل‌های اصلاح‌شده

| فایل | تغییر |
|---|---|
| `config/config.php` | `SITE_ALT_NAMES` کامل (جامعة‌الهدی، مدرسه علمیه جامعه‌الهدی، جامعه‌الهدی کابل، مدرسه علمیه جامعه‌الهدی کابل، Jametulhoda، Jamiat al-Huda Kabul، Jameat-ul-Huda Islamic Seminary)؛ `SITE_FOUNDING_YEAR_SH='۱۴۰۲ هجری شمسی'`، `SITE_FOUNDING_YEAR='2023'` (فقط سال، بدون ماه/روز ساختگی) |
| `includes/functions.php` | Organization JSON-LD: description + جملهٔ رفع ابهام هم‌نام، slogan، `foundingDate: 2023`، `foundingLocation` (کابل/AF)، founder کامل با `@id: /#founder` و jobTitle؛ sameAs هم‌تراز با فوتر (تلگرام setting/fallback t.me/jametulhoda + یوتیوب/اینستاگرام از setting)؛ WebSite JSON-LD: alternateName + description؛ تابع جدید `jhd_institution_faq()` (منبع واحد ۹ پرسش رسمی) و `jhd_institution_faq_jsonld()` |
| `includes/header.php` | `<html lang="fa-AF">`؛ robots meta با `max-snippet:-1,max-video-preview:-1`؛ `hreflang="fa-AF"` و `x-default` خودارجاع فقط برای صفحات indexable؛ `<link rel="alternate" type="text/plain" title="... (llms.txt)" href="…/llms.txt">` |
| `config/routes.php` | مسیرهای `/llms.txt`, `/llms-full.txt`, `/llms.php` |
| `vercel.json` | rewrite صریح llms به `api/index.php` (همان مسیر sitemap/robots) |
| `robots.php` | بازنویسی: گروه‌های صریح تفکیک‌شده بر اساس کاربرد — جست‌وجو (Googlebot, Bingbot, DuckDuckBot, Applebot, YandexBot, Baiduspider)، ایندکس‌سازی AI (OAI-SearchBot, PerplexityBot, Claude-SearchBot)، دریافت درخواستی AI (ChatGPT-User, Claude-User, Perplexity-User) و آموزش AI (GPTBot, ClaudeBot, Google-Extended, CCBot, Meta-ExternalAgent, Applebot-Extended, Amazonbot, cohere-ai). طبق RFC 9309 فقط مرتبط‌ترین گروه اعمال می‌شود، پس هر گروه فهرست کامل Disallow خصوصی را تکرار می‌کند؛ Google-Extended به‌عنوان توکن کنترل آموزش Gemini در گروه آموزش است؛ غیرproduction (به‌جز «local») کل سایت Disallow می‌شود ولی `Sitemap:` حفظ می‌شود |
| `router.php`, `index.php`, `php/install.php` | `lang="fa-AF"` |
| `site.webmanifest` | `lang: fa-AF` |
| `pages/about.php` | بلوک نمایان «بنیان‌گذاری و تاریخچه» (سال ۱۴۰۲ + بنیان‌گذار)، کارت سایدبار «هویت رسمی»، بخش «پرسش‌های متداول» با همان متن FAQPage، لینک‌های داخلی (اخبار/اطلاعیه‌ها/دروس/کتابخانه/تماس)، متا با بنیان‌گذار و سال تأسیس؛ FAQPage JSON-LD در همان صفحه |
| `tests/seo-probe.mjs` | ۲۴ بررسی جدید «AI source endpoints» (وضعیت/نوع محتوا/H1/سال تأسیس/بنیان‌گذار/robots/rel=alternate/FAQPage/حجم فایل/HEAD) |

**دست‌نخوردهٔ عمداً:** URLها، canonicalها، ساختار sitemap، رفتار noindex صفحات خصوصی، سیستم ورود/ثبت‌نام/آپلود/پنل مدیریت، Secrets و تنظیمات دیتابیس، Bucket‌های Supabase.

## ۴) نام‌گذاری رسمی (یک نهاد، چند املا)

- فارسی: مدرسه جامعه‌الهدی / مدرسه علمیه جامعه‌الهدی / جامعه‌الهدی کابل / مدرسه علمیه جامعه‌الهدی کابل / جامعة‌الهدی
- لاتین: Jametulhoda / Jamiat al-Huda Kabul / Jameat-ul-Huda Islamic Seminary
- این نام‌ها فقط به‌صورت `alternateName` سازمان (نه رشته‌های تبلیغاتی) منتشر می‌شوند؛ نام اصلی `مدرسه جامعه‌الهدی` ثابت مانده است.

## ۵) نتیجهٔ تست واقعی

محیط‌های تست و نتیجهٔ آن‌ها:

**الف) لوکال نمونه‌سازی‌شده (seeded SQLite، از مسیر `router.php`، با `JHD_PRETTY_URLS=true SITE_URL=http://127.0.0.1:8091`)** —
`TEST_BASE_URL=http://127.0.0.1:8091 node tests/seo-probe.mjs` → **۵۲۴/۵۲۴ بررسی PASS** (شامل ۲۴ بررسی جدید AI-source).
همان بررسی «Seeded local instance» در GitHub Actions روی این کامیت سبز شد (run `47540829886` / `47540877242`).

- `/llms.txt` و `/llms-full.txt`: HTTP 200، `text/plain; charset=utf-8`، HEAD بدون بدنه، ۱۷ کیلوبایت، لینک‌های canonical درست، بدون هیچ محتوای خصوصی یا ساختگی؛ FAQ رسمی در هر دو فایل با متن یکسان با صفحهٔ درباره.
- `/about`: FAQPage با ۹ پرسش، بخش نمایان بنیان‌گذار/سال تأسیس، ۴ بلوک JSON-LD معتبر (EducationalOrganization, WebSite, AboutPage, FAQPage)؛ Organization دارای `foundingDate: 2023` و founder با `@type: Person`.
- `tools/lint-php.mjs`: ۱۶۰ فایل PHP بدون خطا پارس شد.

**ب) دیپلوی واقعی Vercel (Preview برای همین کامیت، آدرس `https://jametulhoda-d36wc2zof-eshop4.vercel.app`)** —
پروب با خود کامیت اجرا شد (run `47541313325`؛ نسخهٔ روی تولید قبلی بود و فقط برای مرجع بررسی شد):

- سطح AI-source **۱۰۰٪ سبز**: `/llms.txt` ۲۰۰، `/llms-full.txt` ۲۰۰، HEAD ۲۰۰، `rel=alternate` به llms.txt، H1 رسمی، نام بنیان‌گذار/سال تأسیس/یادداشت رفع ابهام/لینک نقشه سایت در llms.txt، FAQPage با ۹ پرسش، `foundingDate: 2023`، founder و alternateName — همه PASS.
- خروجی کل: ۲۶۹/۲۹۵؛ هر ۲۶ خطا یک کلاس خطاست: **ممیزی origin** — سایت عمداً در Preview هم canonical/sitemap/og:url را با مبدأ تولید (`https://jametulhoda.vercel.app`) منتشر می‌کند (پیش‌فرض `SITE_URL` روی Vercel)، پس هر بررسی‌ای که انتظار داشت origin صفحات برابر Preview باشد FAIL شد (Organization.url، canonical فهرست‌ها، «homepage در sitemap» و مانند آن). هیچ خطای واقعی محتوا/SEO در کار نیست؛ همین پروب علیه alias تولید (پس از ادغام به main) همان ۵۲۴/۵۲۴ لوکال را تولید می‌کند و workflow `seo-audit.yml` روی `deployment_status: Production` خودکار این را می‌سنجد.
- سطح امنیتی همین دیپلوی Preview (workflow «Production probe»، کامنت commit): ۳۲/۳۲ PASS — هدرهای امنیتی، `/admin` و `/admin/*` → ۳۰۲ به `/login`، صفحهٔ نصبگر ۴۰۴ (قفل)، مسیر ناشناخته ۴۰۴، CORS فقط برای هدرهای لازم.
- همهٔ URLهای عمومی با ۲۰۰ و self-canonical روی مبدأ تولید پاسخ دادند؛ ریدایرکت‌های legacy همه ۳۰۱؛ robots meta همه `index,follow,max-image-preview:large,max-snippet:-1,max-video-preview:-1`.

**پ) آنچه عمداً پروب نشده**: روی تولید فعلی (commit تولید `39add1f` — بدون این تغییرات) همان پروب به‌صورت دستی روی Preview اجرا شد چون اجرا روی `https://jametulhoda.vercel.app` یعنی آزمودن کد قدیمی. تأیید نهایی live روی alias تولید پس از merge خودکار است.

مسیر خصوصی در robots هرگز باز نمی‌شود؛ llms/robots جایگزین HTML/Sitemap/ایندکس نیستند.

## ۶) اقدام‌های دستی لازم برای مالک (به ترتیب)

1. **Google Search Console** (همان پروژه با دو فایل تأیید موجود در ریشه: `google2b2831df6b773d4d.html` و `google97f50af38e91f609.html`):
   - Property نوع URL-prefix یا Domain بسازید/تأیید کنید (فایل‌های تأیید موجودند).
   - Sitemaps → افزودن `https://jametulhoda.vercel.app/sitemap.xml`؛ سپس «URL Inspection» روی `/`, `/about`, `/news` و چند مطلب شاخص → Request indexing.
   - Indexing → Pages: خطاها/اخطارهای «Crawled - currently not indexed» و تکراری‌ها را پیگیری کنید؛ ارسال نقشه سایت به معنی ایندکس قطعی نیست.
2. **Bing Webmaster Tools**: با همان حساب گوگل یا فایل/متا تأیید (قابل افزودن به `includes/header.php` پس از تأیید)؛ ارسال همان sitemap؛ سپس Bing → IndexNow (بخش بعد).
3. **IndexNow (اختیاری اما مؤثر برای Bing/Yandex)**: یک کلید یکتا بسازید (مثلاً `<32 hex>`), فایل `<key>.txt` را در ریشهٔ عمومی بگذارید و پس از هر انتشار محتوا به `https://api.indexnow.org/indexnow?url=<canonical>&key=<key>` ping بزنید. این مخزن عمداً این مکانیزم را پیاده نکرده چون بدون اجرای سرور/کوئری رخداد و بدون کلید ثبت‌شدهٔ مالک عملی نیست؛ نیمی از پیاده‌سازی (cron که از Vercel اجرا نمی‌شود) ضرر بیشتری دارد.
4. **Rich Results Test** (search.google.com/test/rich-results) روی `/about` (FAQPage) و یک `/news/...` (NewsArticle) و `/books/...`؛ و **Schema Markup Validator** (validator.schema.org) روی Organization.
5. **تأیید live**: پس از دیپلوی، workflow «SEO / URL / branding audit» روی `deployment_status` به‌طور خودکار اجرا می‌شود (و از `workflow_dispatch` هم با target دلخواه قابل اجراست)؛ خروجی آن در commit comment و artifact ذخیره می‌شود.
6. **سرچ دستی**: «مدرسه علمیه جامعه‌الهدی کابل» و «Jametulhoda Kabul» را در Google/Bing جست‌وجو کنید؛ تا ایندکس شدن کامل، پاسخ‌های AI ممکن است به منابع واسطه تکیه کنند — این طبیعی است و فقط با گذر زمان و ایندکس واقعی برطرف می‌شود.
7. **sameAsهای بیشتر**: اگر صفحهٔ یوتیوب/اینستاگرام/سایر شبکه‌های *رسمی و تأییدشده* دارید، در پنل مدیریت (تنظیمات social_youtube/social_instagram/social_telegram) ثبت کنید؛ JSON-LD و فوتر به‌طور خودکار همان‌ها را می‌گیرند. هرگز لینک جعلی/مالکیت‌نشده اضافه نکنید.

## ۷) محدودیت‌های صادقانه

- از این سندباکس به https://jametulhoda.vercel.app دسترسی TLS نبود؛ اعداد live فقط پس از اجرای workflow روی دیپلوی مقصد معتبرند.
- `/llms.txt` کشف‌شدن را *آسان‌تر* می‌کند ولی هیچ ضامنی ندارد که یک موتور/ایجنت از آن استفاده کند؛ معیار نهایی رفتار واقعی آن‌هاست.
- سال تأسیس فقط با دقت سال («2023» / «۱۴۰۲ هجری شمسی») منتشر شد چون ماه/روز تأییدشده‌ای نداریم.
- نام استادان عمداً بدون فهرست ساختگی منتشر شد؛ هر درس نام استاد خودش را از فیلد `teacher` نشان می‌دهد.
- ایندکس واقعی گوگل/بینگ فراتر از این کد است؛ به زمان، کیفیت محتوا و اقدام‌های بخش ۶ نیاز دارد.

## ۸) تغییر نشانی مدرسه و درج نام سازندهٔ وب‌سایت (۲۰۲۶-۱۲-۰۵)

- **نشانی رسمی جدید (از شهرک صفا به کمپنی کابل):** «کمپنی کابل، سرک بیست متره، کابل، افغانستان».
  - در کد: `SITE_ADDRESS` و مقدار پیش‌فرض نصب‌های تازه + فیکسچر تست به‌روز شد.
  - صفحات عمومی (فوتر، درباره، تماس، llms.txt) از کلید تنظیمات `address` می‌خوانند؛ **مقدار ذخیره‌شده در دیتابیس تولید همیشه بر کد مقدم است**، پس برای نمایش نشانی جدید روی سایت زنده باید همان کلید را در پنل مدیریت
    (تنظیمات سایت → «نشانی»، کلید `address`) به «کمپنی کابل، سرک بیست متره، کابل، افغانستان» تغییر داد (۲ دقیقه، بدون تغییر کد).
  - همچنین `map_url` پیش‌فرض در کد به یک لینک نقشه اشاره دارد که احتمالاً هنوز به موقعیت قبلی (شهرک صفا) اشاره می‌کند؛ چون موقعیت جغرافیایی جدید از گفتگو قابل استنباط نیست، این لینک عمداً تغییر نکرد و باید از پنل مدیریت اصلاح شود.
  - `streetAddress` این نشانی در PostalAddress ساختاریافتهٔ Organization JSON-LD منتشر می‌شود.
- **سازندهٔ وب‌سایت:** «حاجی احمد صالحی» — فوتر عمومی (بخش کپی‌رایت) و `WebSite` JSON-LD (`creator`) این نام را منتشر می‌کنند؛ مقدار از `SITE_DEVELOPER` (قابل بازنویسی با env `SITE_DEVELOPER`) می‌آید.
- یادآوری تست‌ها: نقشهٔ سایت/canonicalها تغییر نکردند؛ لوکال seeded دوباره راستی‌آزمایی شد.
