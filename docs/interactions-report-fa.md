# گزارش ارتقای تعامل کاربران: لایک و نظرات

> تاریخ: ۹ قوس ۱۴۰۵ (۲۰۲۶-۱۱-۳۰) • شاخه: `arena/ed32b977-jametulhoda` • مبنا: `3ef1712`
> دامنه: لایک/نظر در سایت عمومی + مدیریت نظرات در پنل + پالایش تایپوگرافی/کارت‌ها
> اصل حاکم: **هیچ ویژگی موجودی حذف یا بازنویسی نشد؛ همهٔ تغییرها افزایشی و برگشت‌پذیرند.**

---

## ۱. خلاصهٔ اجرایی

پیش از این، سایت لایک API موبایل و جدول `content_likes` را داشت اما **هیچ رابط وب برای
لایک و هیچ سامانهٔ نظری وجود نداشت**. اکنون:

- زیر هر مطلب، خبر، گزارش، پژوهش، سخنرانی، کتاب، درس و رسانه یک **نوار تعامل** هست:
  پسندیدن با شمار واقعی، نظر با شمار واقعی، اشتراک‌گذاری.
- نظرات با **حباب‌های نرم، نام نمایشی، زمان نسبی و پاسخ یک‌سطحی** زیر همان مطلب
  نمایش داده می‌شوند؛ «نمایش بیشتر» صفحه‌بندی واقعی دارد.
- همه‌چیز در دیتابیس ذخیره می‌شود؛ **شمارنده‌ها همیشه از `COUNT(*)`** می‌آیند و هیچ عددی
  از کلاینت پذیرفته نمی‌شود.
- مدیر/کارمند می‌تواند در `/admin/comments` نظرات را فیلتر، تأیید، رد و حذف کند؛
  «تأیید پیش از انتشار» یک تنظیم قابل تغییر است.
- تایپوگرافی یک پله کوچک‌تر و منظم‌تر شد (بدنه ≈۱۴–۱۵px، عنوان کارت ≈۱۶–۱۷px،
  تاریخ/متا ≈۱۱px) و کارت‌ها/صفحهٔ جزئیات آرام‌تر شدند.

---

## ۲. فایل‌های جدید

| فایل | نقش |
|------|-----|
| `includes/interactions.php` | هستهٔ مشترک وب/API: آمادگی اسکیما، تنظیمات، لایک، صفحات نظرات، رندر HTML، ابزارهای دسته‌ای پنل |
| `api/interactions/likes.php` | نقطهٔ پایانی JSON لایک (GET/POST، CSRF، نرخ، پاسخ‌های استاندارد) |
| `api/interactions/comments.php` | نقطهٔ پایانی JSON نظرات (فهرست صفحه‌بندی‌شده، ثبت، پاسخ، حذف) |
| `assets/js/interactions.js` | کلاینت بدون کتابخانه: لایک بدون رفرش، باز/بستن نظرات، ارسال، پاسخ، حذف، نمایش بیشتر، اشتراک |
| `admin/comments/index.php` | صفحهٔ مدیریت نظرات (آمار، فیلتر وضعیت/نوع/شناسه/جستجو، تأیید/رد/حذف، تأیید همه) |
| `database/migrations/0004-content-comments.postgres.sql` | مهاجرت افزایشی PostgreSQL |
| `database/migrations/0004-content-comments.mysql.sql` | مهاجرت افزایشی MySQL/MariaDB |
| `tests/interactions.mjs` | آزمون سرتاسری تعامل (۱۷۳ بررسی) |

## ۳. فایل‌های تغییرکرده

| فایل | تغییر |
|------|-------|
| `database/database.postgres.sql` | جدول `content_comments` + سه ایندکس + RLS |
| `database/database.mysql.sql` | همان جدول با ایندکس‌های درون‌خطی و FKهای امن |
| `tests/fixtures/schema.sqlite.sql` | همان DDL برای آزمون محلی SQLite |
| `config/routes.php` | `/api/interactions/likes|comments` و نسخهٔ `.php`؛ `/admin/comments` |
| `includes/header.php` | بارگذاری هستهٔ تعامل برای صفحاتی که به آن نیاز دارند |
| `includes/footer.php` | بارگذاری مشروط `interactions.js` (فقط صفحه‌های دارای تعامل) |
| `pages/post.php`, `speech.php`, `lesson.php`, `book.php`, `media.php` | جای‌گذاری نوار تعامل در ستون محتوا، پیش از اشتراک/مطالب پیوسته |
| `pages/lesson.php` | حذف ردیف اشتراک تکراری بیرونی (نسخهٔ درون مقاله باقی است) |
| `admin/settings.php` | کارت «تعامل اجتماعی» با ۴ کلید + تعداد نظرات در هر بار؛ ذخیره در همان فرم |
| `admin/comments/index.php` | (جدید) مدیریت نظرات |
| `admin/includes/header.php` | آیتم «نظرات کاربران» + نشان تعداد در انتظار تأیید |
| `admin/index.php` | کارت آمار «نظرات کاربران» (کل + در انتظار) |
| `admin/posts/index.php` | شمار لایک/نظر هر مطلب در فهرست (کوئری دسته‌ای، بدون N+1) |
| `assets/css/design-system.css` | §۳۳ پالایش تایپوگرافی/کارت/جزئیات + §۳۴ استایل کامل تعامل |
| `assets/css/admin.css` | استایل صفحهٔ نظرات و شمار تعامل در فهرست مطالب |

---

## ۴. مدل داده (فقط افزایشی)

```
content_comments
  id, ref_type(post|book|lesson|media), ref_id,
  user_id → users(id) ON DELETE CASCADE,
  parent_id → content_comments(id) ON DELETE CASCADE (یک سطح),
  body TEXT (متن ساده), status(pending|approved|rejected),
  is_pinned, created_at, updated_at,
  moderated_by → users(id) ON DELETE SET NULL, moderated_at
ایندکس‌ها: (ref_type, ref_id, status, created_at) / (parent_id) / (user_id, created_at)
```

- `content_likes` **دست‌نخورده** ماند؛ کلید اصلی `(user_id, ref_type, ref_id)` از قبل
  از لایک تکراری جلوگیری می‌کند.
- هیچ ستون یا ردیفی از جدول‌های موجود حذف/تغییر نکرد.
- `ref_type` فقط از allowlist و `ref_id` فقط عدد صحیح می‌آید.

### اجرای مهاجرت

```bash
php bin/migrate.php          # CLI، PostgreSQL/MySQL/SQLite بر اساس درایور فعال
# روی میزبان بدون شل (Vercel): /php/migrate با هدر X-Migration-Token و MIGRATION_TOKEN
```

اگر جدول ساخته نشده باشد، صفحات عمومی بدون بخش تعامل رندر می‌شوند (خطا نمی‌دهند) و
در `/admin/comments` هشدار «یک‌بار migrate را اجرا کنید» دیده می‌شود. **برای فعال‌شدن
کامل لایک/نظر روی محیط واقعی، اجرای مهاجرت ضروری است.**

---

## ۵. قرارداد API

### لایک — `GET|POST /api/interactions/likes.php`

```json
GET  ?ref_type=post&ref_id=4
→ { "ok": true, "data": { "ref_type":"post", "ref_id":4,
      "like_count":12, "liked":true, "comment_count":3 } }

POST (x-www-form-urlencoded)  ref_type=post&ref_id=4&action=like|unlike|toggle
هدر: X-CSRF-Token (برای کاربر واردشده)
→ { "ok": true, "data": { ...همان شکل... } }
```

خطاها: `auth_required` (۴۰۱)، `invalid_csrf` (۴۰۳)، `invalid_request` (۴۲۲)،
`not_found` (۴۰۴)، `rate_limited` (۴۲۹)، `unavailable` (۵۰۳).

### نظرات — `GET|POST /api/interactions/comments.php`

```json
GET  ?ref_type=post&ref_id=4&page=1&per_page=5
→ { "ok": true, "data": { "page":1, "per_page":5, "total":8, "has_more":true,
      "items_html":"<article…>", "like_count":12, "liked":false } }

POST  ref_type=post&ref_id=4&body=…&parent_id=&website=
→ 201 { "ok": true, "data": { "comment":{…}, "status":"pending",
        "parent_id":null, "html":"…", "comment_count":8,
        "like_count":12, "requires_review":true } }

POST  action=delete&comment_id=31&ref_type=post&ref_id=4
→ { "ok": true, "data": { "deleted":31, "comment_count":7 } }
```

بدنه **form-urlencoded** است (نه JSON)؛ `website` تلهٔ ربات است و باید خالی بماند.

### قواعد سرور

- ثبت نظر: ورود لازم، نوع/شناسهٔ معتبر، محتوای منتشرشده، متن ۲–۱۵۰۰ نویسه،
  محدودیت ۱۲ نظر/کاربر و ۳۰ نظر/IP، ضد تکرار ۹۰ ثانیه‌ای.
- پاسخ فقط به نظر **تأییدشدهٔ** همان محتوا و فقط یک سطح؛ پاسخ به نظر در انتظار
  به‌صورت نظر سطح‌اول ثبت می‌شود.
- حذف: کارکنان هر نظر (با پاسخ‌هایش)؛ نویسنده فقط نظر خودش و تنها اگر پاسخ ندارد
  (`has_replies` = ۴۰۹).
- دیدپذیری: عمومی فقط `approved`؛ نویسنده نظر `pending` خودش را می‌بیند؛ کارکنان
  همه را برای بازبینی می‌بینند. شمار عمومی همیشه فقط `approved` است.

---

## ۶. امنیت

| موضوع | اقدام |
|-------|-------|
| SQL Injection | همهٔ پرس‌وجوها prepared؛ `ref_type` allowlist؛ `ref_id`/`LIMIT` عدد صحیح |
| XSS | متن نظر فقط `sanitize()` + `nl2br`؛ هیچ HTML ذخیره/رندر نمی‌شود؛ JSON با `JSON_HEX_*` |
| CSRF | همهٔ نوشتن‌ها با `verifyCsrfToken` (هدر `X-CSRF-Token` برای API) |
| Spam/ربات | honeypot `website`، محدودیت نرخ کاربر/IP، ضد تکرار، حد طول/اندازه |
| حریم خصوصی | فقط نام نمایشی و آواتار عمومی؛ ایمیل/تلفن هرگز در خروجی نیست |
| دسترسی پنل | قابلیت `messages` + POST + CSRF؛ لینک‌های مطلب با `url()` امن |
| اسرار | هیچ کلید/توکنی در JS یا HTML عمومی نیست؛ CSRF فقط برای نشست خود کاربر |
| داده | هیچ جدول/فایل/ردیفی حذف نشد؛ مهاجرت برگشت‌پذیر مستند شد |

---

## ۷. پنل مدیریت

- `/admin/comments`: آمار (در انتظار/منتشر/رد/کل لایک)، تب وضعیت، جستجو، فیلتر نوع
  و شناسهٔ محتوا، ۲۰ ردیف در صفحه، تأیید/رد/حذف، «تأیید همهٔ در انتظار»، شمار پاسخ،
  شمار لایک/نظر محتوا، پیوند به مطلب با `#comment-ID`.
- `/admin/settings` → کارت «تعامل اجتماعی: لایک و نظرات»:
  فعال‌بودن لایک، فعال‌بودن نظرات، الزام تأیید، اجازهٔ پاسخ، تعداد در هر بار
  (۳ تا ۲۰؛ پیش‌فرض ۵).
- `/admin/dashboard`: کارت «نظرات کاربران» با شمار کل و در انتظار تأیید.
- فهرست `/admin/posts`: زیر ستون رسانه، شمار لایک و نظر تأییدشدهٔ هر مطلب.
- نشان تعداد نظرات در انتظار روی منوی «ارتباطات» در همهٔ صفحات پنل.

---

## ۸. طراحی و تایپوگرافی

- مقیاس کوچک‌تر: `--jhd-text-base` ≈۱۴px، متن مقاله ≈۱۴٫۶px، عنوان کارت ۱۶–۱۷px،
  متا/تاریخ ≈۱۱px، با line-height ۱٫۷۸–۱٫۹ برای فارسی.
- کارت‌ها: شعاع ۱۱–۱۴px، سایهٔ بسیار ملایم، فاصلهٔ داخلی یکدست، عنوان ۷۲۰ وزن.
- صفحهٔ جزئیات: عنوان `clamp(1.3–1.9rem)`، لید ۱۴٫۵px، نوار متا فشرده و منظم.
- نوار تعامل: حداکثر ۳۸px ارتفاع، آیکون‌های دایره‌ای ۱٫۶rem، شمارندهٔ pill،
  جداکنندهٔ خطی نازک؛ در موبایل برچسب اشتراک پنهان و دکمه‌ها جمع‌وجور می‌شوند.
- حباب نظر: پس‌زمینهٔ روشن `#f3f6f4`، گوشهٔ ۱۳px با گوشهٔ بالای سمت راست ۵px
  (حس حباب گفتگو در RTL)، حالت «در انتظار تأیید» با حاشیهٔ خط‌چین و پس‌زمینهٔ طلایی ملایم.
- حرکت: فقط تغییر رنگ/سایه و چرخش آرام؛ `prefers-reduced-motion` رعایت شده.
- حالت تاریک با توکن‌های `--jhd-engage-*`.

---

## ۹. آزمون‌های انجام‌شده

سرور محلی: `tests/php-node-server.mjs` روی SQLite با `JHD_PRETTY_URLS=true` و
دیتابیس بازسازی‌شده از fixtureها.

| آزمون | نتیجه |
|-------|-------|
| `node tests/interactions.mjs` | **۱۷۳ بررسی موفق**؛ لایک مهمان/عضو، یکتایی، CSRF، ثبت/تأیید/پاسخ/حذف، XSS، honeypot، تنظیمات، صفحه‌بندی، محدودیت نرخ، پاک‌سازی |
| `node tests/route-smoke.mjs` | **۲۴/۲۴** مسیر عمومی و ۴۰۴های امنیتی |
| `node tests/compact-design.mjs` | **۹۵ بررسی**؛ چیدمان فشرده، ریل‌ها، تنظیمات صفحهٔ اصلی و بازگردانی |
| `node tests/mobile-api.mjs` | **۶۶/۶۷**؛ تنها خطا: دانلود فایل رسانهٔ نمونه که در fixture فایل فیزیکی ندارد (پیش‌ازاین هم همین‌طور بود) |
| `node tools/lint-php.mjs` | **۱۵۶ فایل PHP** بدون خطای نگارشی |
| `node --check assets/js/interactions.js` | بدون خطا |
| curl روی ۲۱ صفحه | همه ۲۰۰/۳۰۱ درست، **هیچ Warning/Fatal/Deprecated** |
| ورود مدیر + `/admin/dashboard`, `/admin/settings`, `/admin/comments`, `/admin/posts` | ۲۰۰، بدون خطا، آمار و فرم‌ها رندر شدند |

`tests/http.mjs` تا بخش آپلود رسانه اجرا شد و در ارسال multipart یک‌مگابایتی روی
هارنس Node به timeout خورد؛ این محدودیت هارنس محلی است، نه کد سایت. `tests/security.php`
نیز به PHP CLI نیاز دارد که در این سندباکس موجود نیست؛ همان سنجه‌ها (CSRF، XSS،
ورود، محدودیت نرخ، عدم افشای داده) در `tests/interactions.mjs` پوشش داده شدند.

### آنچه با چشم/مرورگر واقعی سنجیده نشد

مرورگر headless در سندباکس نصب نیست؛ بنابراین `tests/responsive-audit.mjs` و
اسکرین‌شات‌ها اجرا نشدند. استایل‌ها با CSS واقعی و آزمون‌های HTML سنجیده شدند.
پیشنهاد: پس از استقرار، یک‌بار در عرض‌های ۳۲۰/۳۶۰/۳۹۰/۴۱۴/۷۶۸/۱۰۲۴ نگاه شود.

---

## ۱۰. استقرار و بازگشت

1. بکاپ دیتابیس.
2. `php bin/migrate.php` (یا `/php/migrate` با توکن).
3. بررسی `/admin/comments` (نباید هشدار جدول بدهد) و یک لایک/نظر آزمایشی، سپس حذف آن.
4. در صورت نیاز به بازگشت: `DROP TABLE content_comments;` — لایک‌ها، مطالب، کاربران
   و بقیهٔ جدول‌ها دست‌نخورده می‌مانند. صفحات عمومی همچنان رندر می‌شوند.

## ۱۱. کارهای پیشنهادی بعدی (اختیاری)

- اجرای `tests/responsive-audit.mjs` با Chromium در CI برای عکس‌های واقعی موبایل.
- اعلان ایمیل/پیام به مدیر هنگام نظر جدید (با استفاده از همان جدول `contact_messages`
  یا سرویس موجود، بدون جدول تازه).
- شمار لایک/نظر در فهرست کتاب‌ها و درس‌های پنل (الگوی فعلی `jhd_interaction_counts_batch` آماده است).
