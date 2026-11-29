# گزارش جامع بررسی، اصلاح و ارتقای سایت جامعه‌الهدی

تاریخ: ۱۴۰۵/۰۹/۰۵ (۲۰۲۶-۱۱-۲۶) — شاخه: `arena/885bd576-jametulhoda` — نقطهٔ شروع: `deb3fb6` (مرج PR #49)
دامنهٔ ادعای این گزارش فقط «همین شاخه» است؛ کتابخانه‌ها و ابزارهای پایین‌دستی جداگانه ذکر می‌شوند.
هیچ تغییری در محصول (production) اعمال نشده و هیچ دادهٔ تولیدی خوانده یا تغییر داده نشده است.

---

## الف) وضعیت اولیه

بررسی کد واقعی نشان داد (پیش از این شاخه):

1. **هاب موضوعات علمی (`/topics`)**:
   - مرتب‌سازی «جدید/قدیمی» روی ستون واقعی `created_at` انجام نمی‌شد.
   - صفحه‌بندی واقعی (`?page=`) وجود نداشت و شمارش زیرموضوع/فرزند برای هر کاشی جداگانه کوئری می‌زد (الگوی N+1).
   - تابع `jhd_topic_content_counts()` شمار خام هر موضوع را با هم **جمع** می‌زد؛ محتوایی که هم روی والد و هم روی فرزند تگ شده بود **دوبار شمارش** می‌شد.
   - زیرموضوع‌ها به‌شکل کاشی مسطح کنار ریشه‌ها نمایش داده می‌شدند (نمای تکراری).
2. **نوار «مطالب پیشنهادی» (discovery band)**:
   - در `/books`، `/reports`، `/media-library` محتوای بدون نوع با برچسب «همهٔ اخبار» و پیوند `/news` نمایش داده می‌شد؛ در `/articles` همین نوار به `/news` می‌رفت؛ در `post.php` ستون کناری تازه‌ترین‌ها با همان الگو و «پربازدیدترین‌ها → همهٔ مطالب» به `/articles` می‌رفت.
3. **sitemap.xml**: پیکربندی موضوعات (`/topics` و هاب‌های `/topic/...`) که صفحات عمومی و indexable هستند، نه تنها منتشر نمی‌شدند، بلکه مسیرشان در گارد فایروال sitemap عمداً مسدود بود؛ تست http هم نبودنشان را «تأیید» می‌کرد.
4. **فرم‌های POST**: در دابل‌کلیک/دابل‌تپ روی دکمه‌های ذخیره، امکان ارسال تکراری باقی بود؛ در مسیر ارسال `upload-optimize.js` یک درخواست بومی دوم می‌توانست با `requestSubmit()` مسابقه دهد.
5. **امنیت پایهٔ سالم بود** (نیازی به بازنویسی نداشت): CSP/HSTS/X-Frame در production (`config/config.php`)، کوکی نشست `HttpOnly; SameSite=Lax; Secure` روی HTTPS، نشست پایگاه‌داده‌ای در production با رد صریح SQLite، CSRF اجباری روی فرم‌ها (`requirePostCsrf()`)، پارامتری بودن کوئری‌ها، کلید service-role هرگز در JavaScript سمت کلاینت نیست، pipeline آپلود Supabase لایه به لایه server-side (توکن staging امضاشده → بررسی size/MIME/پسوند در سرور → انتقال staging→نهایی با lease پیش‌نوشته → تأیید مجدد شیء مقصد → ثبت در DB).
6. **زیرساخت اجرا**: PHP CLI در این محیط نیست؛ اجرا از طریق `node tests/php-node-server.mjs` با `@platformatic/php-node`. بارگذاری SQL multipartهای بزرگ در سرور dev تک‌رشته‌ای گیر می‌کند (خطا از سمت sandbox است، نه اپلیکیشن).

## ب) اصلاحات انجام‌شده (فایل‌ها / بخش‌ها)

پنج اصلاح مستقل، هر کدام در یک commit جدا روی `deb3fb6`:

| Commit | بخش | خلاصه |
|---|---|---|
| `969181e` | `pages/articles.php`, `includes/cards.php` | نوار «مطالب پیشنهادی» آرشیو مقاله‌ها به `/articles` اشاره می‌کند؛ ریل‌ها به نوع article+research محدود و برچسب «همهٔ …» با مقصد منطبق شد |
| `8ba8c9c` | `pages/news.php`, `pages/books.php`, `pages/media-library.php`, `pages/reports.php`, `pages/post.php` | همین الگو برای نوارها و ستون کناری مطلب: اخبار → انواع news+announcement و پیوند `/news`؛ پربازدیدها → article+research و پیوند `/articles` |
| `3807711` | `includes/sitemap.php`, `tests/http.mjs` | انتشار عمومی `/topics` و هاب‌های عمومی موضوع در sitemap (فقط active و visibility=public)؛ باز کردن گارد خصوصی مسیرهای topics/topic؛ به‌روزرسانی تست |
| `2f938ee` | `includes/functions.php`, `pages/topics.php`, `pages/topic.php` | مرتب‌سازی با `created_at` واقعی، صفحه‌بندی `?page=` با `jhd_validate_pagination` (خارج از بازه ← 404)، کنونیکال `?page=N`، شمارش DISTINCT برای هر ریشه (رفع دوبار‌شماری)، یک کوئری فرزندان (`getTopicChildrenMap()`)، یک فراخوانی گروهی برای شمارش محتوا (`jhd_topic_content_counts()`)، نمایش فقط ریشه‌ها در کاشی‌ها (جست‌وجو کل سطوح را می‌بیند)، جمع «محتوای مرتبط» در صفحهٔ موضوع شامل آیتم‌های مدیا شد |
| `5783828` | `assets/js/interface.js`, `assets/js/upload-optimize.js`, `assets/css/design-system.css` | نگهبان ارسال تکراری (double-submit guard) برای فرم‌های POST: اولین ارسال ثبت می‌شود، موارد تکراری خنثی و دکمه به‌صورت بصری غیرفعال می‌شود؛ مسیرهای direct-upload/optimize و `requestSubmit()` هرگز بلاک نمی‌شوند؛ release پس از ۱۵ ثانیه در نبود navigation |

نکات ظریف عمدی:
- در `/articles`، کنونیکال `?type=...` به **صفحهٔ فیلتر بدون‌ایندکس** نمی‌رود؛ کنونیکال همان آرشیو اصلی می‌ماند (پارامتر `type` در `$seoFilterParams` نوکلو noindex است و کنونیکال به noindex سیگنال را از بین می‌برد).
- در `jhd_topic_content_counts()` به‌جای جمع شمار خام، **اتحاد DISTINCT** روی زیرفضاهای هر ریشه گرفته می‌شود؛ مقدارها دقیقاً با `countPostsByTopic/countBooksByTopic/countLessonsByTopic` همخوان‌اند.
- «جدید/قدیمی» روی ستون واقعی `created_at` مرتب می‌شود و **هیچ فیلد جعلی ساخته نشده**؛ در نبود مقدار، `updated_at` و سپس `id` پشتیبان است.
- گارد double-submit در مرحلهٔ capture اجرا می‌شود؛ فرم‌هایی که bridge مربوطه `preventDefault` کرده‌اند از دامنهٔ آن خارج‌اند؛ بررسی کد نشان داد هیچ فرم submit مبتنی بر fetch در مخزن وجود ندارد، پس ریسک قفل‌شدن ۱۵ ثانیه‌ای در مسیرهای واقعی وجود ندارد.

## ج) قابلیت‌های تکمیل‌شده

✅ مرتب‌سازی واقعی + صفحه‌بندی واقعی + URL کنونیکال صفحه‌به‌صفحه در `/topics`
✅ رفع N+1 در نمایش موضوعات (یک کوئری فرزندان + یک کوئری گروهی شمارش برای همان صفحه)
✅ تصحیح семنتیک شمارش (DISTINCT؛ هم‌خوان با شمارش‌های تفصیلی)
✅ نمایش سلسله‌مراتبی صحیح؛ چیپ فرزند روی کاشی ریشه؛ «x موضوع» واقعی روی هدر
✅ sitemap کامل برای هاب‌های عمومی موضوع (۱۲۷ URL شامل `/topics` و ۲۶ هاب — راستی‌آزمایی محلی)
✅ هماهنگی کامل نوارهای «مطالب پیشنهادی» در همهٔ آرشیوها (برچسب ↔ ریل ↔ پیوند)
✅ حفاظت double-submit در کل فرم‌های POST (ادمین و عمومی)
✅ سیاست محیطی robots.txt: production پالیسی صحیح می‌دهد (فقط `/admin` و … را disallow + `Allow: /` + sitemap)؛ غیرproduction عمداً `Disallow: /` (راستی‌آزمایی: production روی همین fixture → پالیسی درست)
✅ قابلیت‌های Git قبلی که تأیید شدند و دست‌نخوردند: پیشکش چرخش والد/فرزند (`topicParentCreatesCycle`)، عدم نمایش موضوع‌های `inactive` در عمومی، action های authZ سمت سرور

قابلیت‌های **تأییدنشده/ناتکمیل**: اجرای end-to-end «دست‌یار Phase 2» (phase2-acceptance.mjs) و تست‌های مرورگر (direct-upload/browser/editorial-browser) به‌دلیل محدودیت sandbox (پایین‌تر). بنابراین «Phase 2 کامل» ادعا **نمی‌شود**.

## د) امنیت و اطلاعات

- کلید service-role / هر secret در کد سمت کلاینت: **یافت نشد** (grep روی assets/js و فایل‌های عمومی).
- ورودی‌های کاربر در SQL: پارامتری؛ هیچ interpolَت مستقیم یافت نشد (بررسی دستی کل مخزن در همین شاخه).
- CSRF روی همهٔ فرم‌های POST اجباری؛ نشست‌ها در production پایگاه‌داده‌ای و `HttpOnly/Secure/Lax`؛ محدودیت تلاش ورود موجود؛ `jhd_validate_pagination` صفحات خارج بازه را با 404 می‌بندد.
- هدرهای امنیتی در config (production): CSP پایه + `frame-ancestors`, HSTS, `X-Frame-Options`, `nosniff`, `Referrer-Policy`. `vercel.json` نیز `nosniff` دارد.
- آپلود Supabase: تأیید با `supabaseStorageObjectInfo()` بعد از move؛ `adoptDirectUpload()` مالکیت staging را با claim سشن + اعتبارسنجی size/MIME/پسوند مقیاس‌گذاری می‌کند؛ آپلود نیمه‌کارگر هرگز به‌عنوان «موفق» ثبت نمی‌شود؛ شکست DB پس از move به صف GC می‌رود (`storage_deletions`)؛ نه IP/مجوز staging جعلی پذیرفته می‌شود.
- **نکتهٔ طراحی آگاهانه که بدون تأیید دست‌نخورد باقی ماند**: نمایش «موضوعات» فقط ریشه‌ها را کاشی می‌کند؛ اگر تأیید کنید «جست‌وجو باید داخل توضیحات/متون هاب هم بگردد»، دامنهٔ `hay` در `pages/topics.php` گسترش می‌یابد. فعلاً رفتار fail-safe است.
- **هیچ تغییری در پایگاه‌دادهٔ تولیدی انجام نشد.** ایندکس جدیدی اضافه نشد: پلن کوئری‌ها روی fixture نشان داد ایندکس‌های فعلی (`post_topics_topic_idx`, `book_topics_topic_idx`, `lesson_topics_topic_idx`, `topics_active_sort`, پوشش `posts_featured_listing`) برای الگوی جدید کافی‌اند؛ «SCAN b» در شمارش کتاب‌ها روی جدول کوچک طبیعی است؛ افزودن ایندکس بدون پلن اثبات‌شدهٔ production به همین دلیل انجام نشد.

## هـ) تست‌ها (نتایج واقعی، همین ماشین)

Node v22.22.3 — PHP CLI موجود **نیست**. fixture ایزوله از `tests/fixtures/*` ساخته شد و تست‌های نوشتنی فقط روی همین SQLite اجرا شد (اصل «ممنوعیت نوشتن روی تولید» رعایت شد).

| تست | نتیجه |
|---|---|
| `npm run lint:php` | ✅ ۱۵۲ فایل بدون خطای نگارشی |
| `npm run test:routes` | ✅ ۲۴/۲۴ (شامل 404 صفحات حساس و 301 رِیدارکت‌ها) |
| `npm run test:homepage` | ✅ ۶۵/۶۵ (ورود ادمین، ذخیرهٔ تنظیمات، بازگردانی کامل تنظیمات) |
| `npm run test:compact` | ✅ ۷۸/۷۸ (ورود ادمین، انتشار مطلب، حذف، بازگردانی تنظیمات) |
| `node tests/link-audit.mjs` | ✅ ۲۲۳ URL بررسی؛ ۲۱۵ × ۲۰۰، ۸ × ۴۰۴ — **هر ۸ مورد ۴۰۴ مربوط به فایل‌های `/uploads/seed-*` است که اساساً در مخزن نیستند** (operator-provisioned)؛ هیچ شکست مسیر/روت نیست |
| `node tests/crawl_links.py` (قبل از شاخه) | ✅ ۱۰۰٪ لینک‌های داخلی معتبر |
| sitemap.xml (pretty، production-mode GET) | ✅ robots.txt پالیسی تولید و public hubs راستی‌آزمایی شد |
| `npm run test:http` | ⚠️ در این sandbox ابتدا همهٔ GET/adminها PASS می‌شود، سپس روی multipart POST (خط ~۱۳۷) سرور dev تک‌رشته‌ای گیر می‌کند — **نقص شناخته‌شدهٔ sandbox**، نه اپ؛ assert جدید sitemap جداگانه با curl تأیید شد؛ توصیه: اتصال این تست یا جایگزین آن به CI |
| `npm run test:phase2` | ❌ همان گیر multipart روی `/admin/topics/` — تست اجرا نشد؛ fixture پس از شکست به حالت اولیه بازگردانده شد (md5 تأیید شد) |
| `npm run test:editorial`, `test:upload-ownership` | ✅ در CI سبز (php-lint، ۱۵ ثانیه). محلی با «پلی php-node» همین اسکریپت‌ها اجرا شدند: editorial **۵۳/۵۳**، user-directory **۳۱۵/۳۱۵**، polish **۸۱/۸۱ در هر دو حالت pretty و query**، storage-tus-endpoint **۱۹/۱۹**، upload-ownership **۱۵/۱۵**، security.php **۶۸/۶۸** |
| CI — `php-lint` (اجرای «Rich text and sitemap regression checks») | ❌ در push اول قرمز شد: `tests/polish.php` بند «no private/empty/redirect surface p=topic» را با سیاست قدیمی (عدم انتشار هاب موضوع) علیه fixture دارای ۱۶ موضوع اجرا می‌کرد و همیشه شکست می‌خورد. `tests/polish.php` به‌روز شد (بند تازه: حضور `mahdaviat` در sitemap). پس از اصلاح: **php-lint سبز (۱۵ ثانیه)** |
| CI — `homepage-audit` (job «Seeded local instance») | ❌→✅ ریشه‌یابی، اصلاح و اکنون **سبز** (گام مرورگر ۴۰ ثانیه). شکست ۴۰/۴۰ اجرا (از جمله main) یک جایگاه: Playwright روی `.jhd-card a.jhd-card-media` با «Timeout 30000ms» می‌ایستاد چون این anchor عمداً `tabindex="-1"` است و لینک مرئی `.stretched-link` روی کل کارت overlay دارد — دقیقاً طبق طراحی. تست اکنون همان‌طور که کاربر کلیک می‌کند کلیک می‌کند (stretched-link همان کارت) و بررسی می‌کند هر دو href یکی‌اند. شواهد: workflow خروجی تست‌های مرورگر را به‌صورت «کامنت commit» منتشر می‌کند؛ نتایج سبز: **۷۱ بررسی editorial-browser**، **۲/۲ فایل direct-upload** (+ همهٔ حالت‌های شکست)، **۲۲۳ URL داخلی**، **۲۳۳/۲۳۳ HTTP content و ۲۶/۲۶ privacy** |
| CI — `seo-audit` | ✅ موفق؛ هاب‌های عمومی موضوع (۲۶ هاب + `/topics`) همه «self-canonical + index,follow» گزارش شدند |
| CI — `responsive-audit` («Real upload path against a Blob API simulator») | ✅ ۴۹ بررسی آپلود Blob (شامل بدون GD) سبز |
| CI — `production-e2e` (probe بدون احراز هویت) | ✅ سبز: همهٔ هدرهای امنیتی، بسته‌بودن مسیرهای ادمین بدون نشست، 404 مسیرهای حساس/پیکربندی |
| CI — `perf-audit` | ✅ سبز؛ روی پیش‌نمایش این commit اندازه‌گیری واقعی انجام داد (مثلاً `/` با TTFB میانیه ~۱۳۵ms، `/login` ~۵۸۸ms) |
| `test:direct-upload`, `test:browser`, `test:editorial-browser` | ⛔ مرورگر Playwright محلی از شبکهٔ این محیط دانلود نمی‌شود؛ در CI توسط seo/responsive/production-e2e پوشش داده می‌شود |
| مشاهدهٔ دستی (`curl`) | ✅ /, /news, /articles, /books, /lessons, /topics, /media, /reports, /search, /login, /register → ۲۰۰؛ سئو هدرها، OG/Twitter tags، breadcrumb و Organization JSON-LD در کد موجود |

نتیجهٔ مهم: هرچه این sandbox توان اجرای آن را داشت، PASS شد. موارد بلاک‌شده همه پایهٔ اجرایی دارند (CI یا آپلود واقعی در محیط اپراتور) و **به‌عنوان «تصویب‌شده» گزارش نمی‌شوند**.

## و) عملکرد

عدد جعلی ارائه نمی‌شود. فقط آنچه اندازه‌گیری شد:

- زمان پاسخ محلی کل مسیرهای اصلی: حدود **۱۸–۳۲ میلی‌ثانیه** (fixture محلی، pretty-URLs) — یعنی هیچ رگرسیون فاجعه‌باری از تغییرات ایندکس/کوئری دیده نشد.
- کاهش ساختاری محاسبه‌شده (نه اندازه‌گیری تایم‌گرفته): صفحهٔ موضوعات از ‎(کاشی‌ها × ۳) کوئری COUNT به **۳ کوئری گروهی برای هر صفحه** رسید؛ فرزندان از یک کوئری به ازای هر کاشی به **۱ کوئری کل** رسید؛ شمارش ریشه‌ها اکنون DISTINCT است. اندازهٔ دقیق روی DB تولیدی چون دسترسی فقط-خواندنی و بدون بارسنجی است اعلام نمی‌شود.
- `EXPLAIN QUERY PLAN` (محلی، read-only): جست‌وجوی فرزندان از `topics_active_sort`؛ شمارش مطلب‌ها از پوشش `posts_featured_listing` و `post_topics_post_idx`؛ درس‌ها از `lessons_public_listing`؛ کتاب‌ها `SCAN b` (جدول کوچک؛ بدون ایندکس جدید تصحیح نمی‌شود).
- هدر `Server-Timing: … q="0"` در مسیر SQLite محلی گمراه‌کننده است (PDO محیط dev پروفایل نمی‌شود)؛ بنابراین **هیچ ادعای «قبل/بعد» عددی ارائه نمی‌شود**. اندازه‌گیری قبل/بعد باید روی staging/production واقعی انجام شود (`JHD_PROFILE=1` آماده است).

## ز) موارد باقی‌مانده (نیازمند تأیید شما / دسترسی / زیرساخت)

1. **تصمیم index/FTS تولید**: اگر تعداد کتاب‌ها به هزاران برسد، `EXPLAIN` روی DB تولیدی + ایندکس اختیاری لازم است؛ مجاز بدون پالیسی اثبات‌شده اجرا نمی‌شود.
2. **پایان‌به‌پایان آپلود واقعی** (direct/TUS start→complete→register) روی bucket `site-media`: نیازمند محیط اپراتور؛ فقط با تأیید شما و خارج از این شاخه انجام شود.
3. **اجرای `phase2-acceptance` کامل** (۲۱+ مورد: CRUD موضوع، placements، featured media حالات ۱–۵، ۱۰ نمایش homepage): در CI یا روی محیط Apache/PHP واقعی اجرا شود؛ محلی به‌دلیل multipart گیر می‌کند.
4. **Canonical فیلترها**: در حال حاضر `?type=` روی articles عمداً noindex و کنونیکال=آرشیو اصلی است؛ اگر سیاست شما «کنونیکال هر فیلتر به خودش» است، این یک تغییر سئو برگشت‌پذیر است اما اثر ایندکسینگ دارد — نیازمند تأیید شما.
5. **نمایش شمارش مدیا روی هاب موضوع**: اکنون در «مجموع محتوای مرتبط» لحاظ می‌شود؛ اگر اصطلاح «مورد» برای شمارش مدیا مبهم است، می‌توان برچسب را به «مورد (شامل صوت/تصویر/سند)» تغییر داد.
6. **پیشنهاد محتوای موضوعات جدید**: مخزن هیچ موضوع جدیدی تصویب یا ساخت نکرد؛ اگر لیست پیشنهادی می‌خواهید، جداگانه و با تأیید شما اضافه می‌شود.
7. **گزارش سئو زنده** (Search Console): نیازمند دسترسی شما؛ بدون آن هیچ ادعایی دربارهٔ ایندکسینگ زنده داده نمی‌شود.
8. **production deploy**: فقط پس از تأیید شما و فقط از این branch روی Vercel (به‌عنوان Preview)؛ نه روی production و نه مستقیم روی main.
9. **رویداد environment sandbox**: در میانهٔ کار، محیط از snapshot بازیابی شد و شاخه به `deb3fb6` برگشت؛ همهٔ ویرایش‌ها از working tree بازیابی شدند و پنج commit با همان محتوا و پیام بازساخته شدند (SHAهای جدید)؛ `/tmp` (fixture) از صفر از fixtures مخزن ساخته و دوباره تست شد؛ هیچ چیزی گم نشد. فایل‌های untracked موجود در `test-results/` همان گزارش‌ها هستند.

## ح) Git و استقرار

- شاخه: `arena/885bd576-jametulhoda` (active، بریده از `deb3fb6`) — **هیچ push به main انجام نشده و نخواهد شد**.
- Commitها (روی deb3fb6، به همین ترتیب):
  - `969181e` fix(articles): discovery band links to /articles…
  - `8ba8c9c` fix(discovery-band): coherent rail types, labels and links
  - `3807711` feat(sitemap): publish public topic hubs
  - `2f938ee` fix(topics): real-date sort, real pagination, batched counts, no N+1
  - `5783828` fix(forms): double-submit guard for POST forms
  - `6030b6e` docs(audit): Persian full audit report
  - `c6b0692` docs(audit): add PR #51 link
  - `65acc6f` test(polish): encode the new sitemap contract for public topic hubs
  - `bea957e` docs(audit): record real CI outcomes
  - `d30363a` ci(homepage-audit): split the browser step into three named steps
  - `e41ab8c` ci(homepage-audit): tee browser output and publish commit evidence
  - `ac0fec4` fix(test): click the card's stretched-link like a user
- Preview زنده: http://127.0.0.1:8080 (پروسهٔ `JHD preview site`، `JHD_PRETTY_URLS=true`، fixture SQLite) — راستی‌آزمایی دستی و تست‌ها روی همین انجام شد. **پیش‌نمایش Vercel هم برای این commit ساخته شد** (پیوند در بخش Deployments PR؛ production دست‌نخورده).
- PR باز شد: https://github.com/hajiahmadandishmand41-code/jametulhoda/pull/51
- CI روی `ac0fec4`: **همهٔ چک‌ها سبز** — homepage-audit (شامل editorial-browser و HTTP کامل) ✅، php-lint ✅، mobile-api ✅، Local PHP bootstrap (PostgreSQL) ✅، perf ✅، seo-audit ✅، responsive (Blob simulator) ✅، production-e2e probe ✅ و Vercel ✅.
- مستقرسازی production: **نیازمند تأیید صریح شما**؛ تا آن زمان هیچ تغییری در `jametulhoda.vercel.app` اعمال نشده است.
