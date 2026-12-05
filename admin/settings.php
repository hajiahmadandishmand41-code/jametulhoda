<?php
/**
 * admin/settings.php — تنظیمات امن و قابل‌اعتبارسنجی سایت
 */
$adminTitle = 'تنظیمات سایت';
require_once __DIR__ . '/includes/header.php';

$db = getDB();
$rows = $db->query('SELECT setting_key, value FROM settings')->fetchAll();
$sets = array_column($rows, 'value', 'setting_key');

/** Portable settings upsert: `setting_key` avoids MySQL's reserved `key`. */
function upsertSetting(PDO $db, string $key, string $value): void {
    if (databaseDriver() === 'mysql') {
        $db->prepare('INSERT INTO settings (setting_key,value) VALUES (?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)')->execute([$key, $value]);
        return;
    }
    $db->prepare('INSERT INTO settings (setting_key,value) VALUES (?,?) ON CONFLICT (setting_key) DO UPDATE SET value=EXCLUDED.value')->execute([$key, $value]);
}

$fieldLimits = [
    'site_name' => 100,
    'site_slogan' => 200,
    'about_short' => 1200,
    'about_long' => 12000,
    'address' => 300,
    'map_url' => 2048,
    'phone' => 50,
    'email' => 254,
    'social_telegram' => 2048,
    'social_youtube' => 2048,
    'social_instagram' => 2048,
];
$defaults = [
    'site_name' => SITE_NAME,
    'site_slogan' => SITE_SLOGAN,
    'about_short' => '',
    'about_long' => '',
    'address' => SITE_ADDRESS,
    'map_url' => SITE_MAP_URL,
    'phone' => SITE_PHONE,
    'email' => SITE_EMAIL,
    'social_telegram' => '',
    'social_youtube' => '',
    'social_instagram' => '',
];
/*
 * مدیریت صفحهٔ اصلی. برچسب‌ها همان کلیدهایی‌اند که
 * jhd_homepage_settings() می‌شناسد و صفحهٔ نخست (index.php) مستقیماً از
 * آن‌ها می‌خواند؛ پس هر تیک اینجا بلافاصله در صفحهٔ نخست اثر می‌گذارد.
 * کلیدهای قدیمی (گزارش‌ها، رویدادها، پرسش‌وپاسخ و …) در همان تابع به این
 * شش نگاشت می‌شوند، پس تنظیماتِ ذخیره‌شدهٔ نصب‌های پیشین بی‌صدا از دست
 * نمی‌رود.
 */
$homepageSectionLabels = jhd_home_section_labels();
$homepageCfg = jhd_homepage_settings();
$homepageEnabled = $homepageCfg['sections'];
$homepageHeroId = $homepageCfg['hero_post_id'];
$aboutStripCfg = jhd_home_about_strip_settings();
// بنر مهدوی «او می‌آید» — همان جدول settings، بدون migration.
require_once __DIR__ . '/../includes/mahdi-banner.php';
$mahdiCfg = jhd_mahdi_banner_settings();
// ریل‌های انتهای مطلب: کلیدهای تازه در همان جدول settings (بدون migration).
$railsCfg = jhd_content_rails_settings();
$internalPagesCfg = jhd_internal_pages_config();
$internalPagesDefs = jhd_internal_pages_defaults();
// تعامل اجتماعی: همان جدول settings، بدون جدول تازه. مقدارهای پیش‌فرض امن‌اند
// (نظرات فعال، اما پیش از انتشار نیازمند تأیید مدیر).
$interactionCfg = jhd_interaction_settings();
$interactionCfgValues = [
    'likes_enabled'             => $interactionCfg['likes'] ? '1' : '0',
    'comments_enabled'          => $interactionCfg['comments'] ? '1' : '0',
    'comments_require_approval' => $interactionCfg['require_approval'] ? '1' : '0',
    'comments_allow_replies'    => $interactionCfg['replies'] ? '1' : '0',
    'comments_per_page'         => (string)$interactionCfg['per_page'],
];
$homepageCategories = $db->query('SELECT id, name FROM categories ORDER BY name')->fetchAll();
$homepageTopics = getTopics();

$homepagePosts = [];
try {
    $homepagePostsStmt = $db->query(
        "SELECT id, title, post_type, published_at
         FROM posts
         WHERE status='published'
         ORDER BY published_at DESC, id DESC
"
    );
    $homepagePosts = $homepagePostsStmt->fetchAll();
} catch (Throwable) {
    $homepagePosts = [];
}

$homepageSources = ['post' => $homepagePosts];
foreach (['book' => 'books', 'lesson' => 'lessons'] as $kind => $table) {
    $homepageSources[$kind] = $db->query("SELECT id,title FROM $table WHERE status='published' ORDER BY created_at DESC,id DESC")->fetchAll();
}

$formValues = [];
$error = '';
$aboutStripPosted = false;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    beginContentUploadScope();
    $csrf = $_POST[CSRF_TOKEN_NAME] ?? '';
    if (!is_string($csrf) || !verifyCsrfToken($csrf)) {
        http_response_code(403);
        $error = 'درخواست معتبر نیست. صفحه را تازه‌سازی کنید و دوباره تلاش نمایید.';
    } else {
        foreach ($fieldLimits as $field => $maxLength) {
            $raw = $_POST[$field] ?? ($sets[$field] ?? $defaults[$field]);
            if (!is_string($raw)) {
                $error = 'یکی از مقادیر فرم معتبر نیست.';
                continue;
            }
            $value = trim($raw);
            $formValues[$field] = $value;
            if (mb_strlen($value, 'UTF-8') > $maxLength) {
                $error = 'طول یکی از مقادیر واردشده بیش از حد مجاز است.';
            }
        }

        if (($formValues['site_name'] ?? '') === '') {
            $error = 'نام سایت نمی‌تواند خالی باشد.';
        }
        $email = $formValues['email'] ?? '';
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'نشانی ایمیل معتبر نیست.';
        }
        $phone = $formValues['phone'] ?? '';
        if ($phone !== '' && preg_match('/^[\p{N}\s+().,#*;\-]+$/u', $phone) !== 1) {
            $error = 'شماره تلفن فقط می‌تواند شامل عدد و نشانه‌های رایج تلفن باشد.';
        }
        $mapUrl = $formValues['map_url'] ?? '';
        if ($mapUrl !== '' && safeExternalUrl($mapUrl) === '') {
            $error = 'پیوند موقعیت نقشه باید یک نشانی معتبر HTTPS باشد.';
        }
        foreach (['social_telegram' => 'تلگرام', 'social_youtube' => 'یوتیوب', 'social_instagram' => 'اینستاگرام'] as $field => $label) {
            $value = $formValues[$field] ?? '';
            if ($value !== '' && safeExternalUrl($value) === '') {
                $error = 'پیوند ' . $label . ' باید یک نشانی معتبر HTTPS باشد.';
            }
        }

        /*
         * مدیریت صفحهٔ اصلی فقط وقتی بازنویسی می‌شود که فرم واقعاً این بخش را
         * هم فرستاده باشد. یک فرم HTML، تیک‌های خالی را اصلاً نمی‌فرستد، پس
         * «بدون کلید» می‌تواند یا یعنی کاربر همه را برداشته، یا یعنی درخواست
         * از جای دیگری آمده است (مثلاً یک اسکریپت قدیمی که فقط نام سایت را
         * می‌فرستد). نشانگر پنهانِ فرم این دو را از هم جدا می‌کند: بدون آن،
         * چیدمانِ ذخیره‌شده دست‌نخورده می‌ماند و با یک درخواست ناقص به‌طور
         * تصادفی خالی نمی‌شود.
         */
        $homepagePanelPosted = !empty($_POST['homepage_sections_present']);
        if ($homepagePanelPosted) {
            foreach (['homepage_hero_post_id', 'homepage_hero_mode', 'homepage_hero_kind', 'homepage_other_id', 'homepage_feature_ref', 'homepage_density', 'homepage_thumb'] as $field) {
                if (isset($_POST[$field]) && !is_string($_POST[$field])) {
                    http_response_code(400); exit('Invalid homepage setting');
                }
            }
            $postedLayout = $_POST['homepage_layout'] ?? [];
            if (!is_array($postedLayout)) { http_response_code(400); exit('Invalid layout'); }
            foreach ($postedLayout as $item) {
                if (!is_array($item)) { http_response_code(400); exit('Invalid layout'); }
                foreach ($item as $value) {
                    if (!is_string($value)) { http_response_code(400); exit('Invalid layout'); }
                }
            }
            $postedSections = $_POST['homepage_sections'] ?? [];
            if (!is_array($postedSections)) $postedSections = [];
            $postedSections = array_values(array_filter(array_map(
                static fn($value) => is_string($value) ? $value : '',
                $postedSections
            )));
            foreach ($homepageSectionLabels as $sectionKey => $_label) {
                $homepageEnabled[$sectionKey] = in_array($sectionKey, $postedSections, true);
            }
            $homepageHeroId = max(0, (int)($_POST['homepage_hero_post_id'] ?? 0));
            $homepageCfg['hero_mode'] = (string)($_POST['homepage_hero_mode'] ?? ($homepageHeroId ? 'manual' : 'auto'));
            $homepageCfg['hero_kind'] = (string)($_POST['homepage_hero_kind'] ?? 'post');
            if ($homepageCfg['hero_kind'] !== 'post') $homepageHeroId = max(0, (int)($_POST['homepage_other_id'] ?? 0));
            if (isset($_POST['homepage_feature_ref'])) {
                $ref = (string)$_POST['homepage_feature_ref'];
                if (preg_match('/^(post|book|lesson):([0-9]+)$/D', $ref, $match)) {
                    $homepageCfg['hero_kind'] = $match[1];
                    $homepageHeroId = (int)$match[2];
                } else { $homepageHeroId = 0; }
            }
            $homepageCfg['layout'] = is_array($_POST['homepage_layout'] ?? null) ? $_POST['homepage_layout'] : $homepageCfg['layout'];
            // تراکم چیدمان و اندازهٔ بندانگشتی — jhd_normalize_home_config
            // مقدارها را به گزینه‌های مجاز محدود می‌کند.
            $homepageCfg['density'] = (string)($_POST['homepage_density'] ?? 'compact');
            $homepageCfg['thumb'] = (string)($_POST['homepage_thumb'] ?? 'sm');
        }
        if ($homepagePanelPosted) {
            $homepageCfg['sections'] = array_replace($homepageCfg['sections'], $homepageEnabled);
            $homepageCfg['hero_post_id'] = $homepageHeroId;
        }
        /*
         * ریل‌های انتهای مطلب هم مانند بخش‌های صفحهٔ اصلی با نشانگر پنهان
         * از «درخواست ناقص» جدا می‌شوند؛ بدون نشانگر، تنظیمات ذخیره‌شده
         * دست‌نخورده می‌ماند.
         */
        $railsPanelPosted = !empty($_POST['content_rails_present']);
        if ($railsPanelPosted) {
            foreach (['rails_latest_count', 'rails_popular_count', 'rails_min_views'] as $field) {
                if (isset($_POST[$field]) && !is_string($_POST[$field])) {
                    http_response_code(400); exit('Invalid rails setting');
                }
            }
            $postedRails = $_POST['content_rails'] ?? [];
            if (!is_array($postedRails)) $postedRails = [];
            $postedRails = array_values(array_filter(array_map(
                static fn($value) => is_string($value) ? $value : '',
                $postedRails
            )));
            $railsCfg['latest_enabled'] = in_array('latest', $postedRails, true);
            $railsCfg['popular_enabled'] = in_array('popular', $postedRails, true);
            $railsCfg['latest_count'] = (int)($_POST['rails_latest_count'] ?? 4);
            $railsCfg['popular_count'] = (int)($_POST['rails_popular_count'] ?? 4);
            $railsCfg['min_views'] = (int)($_POST['rails_min_views'] ?? 50);
        }
        $railsCfg = jhd_normalize_rails_config($railsCfg);
        $railsConfigValue = json_encode($railsCfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $internalPagesPosted = !empty($_POST['internal_pages_present']);
        if ($internalPagesPosted) {
            $postedInternal = $_POST['internal_pages'] ?? [];
            if (!is_array($postedInternal)) { http_response_code(400); exit('Invalid internal pages setting'); }
            foreach ($postedInternal as $pItem) {
                if (!is_array($pItem)) { http_response_code(400); exit('Invalid internal pages setting'); }
                foreach ($pItem as $pVal) {
                    if (!is_string($pVal)) { http_response_code(400); exit('Invalid internal pages setting'); }
                }
            }
            $internalPagesCfg = jhd_normalize_internal_pages_config($postedInternal);
        }
        $internalPagesConfigValue = json_encode($internalPagesCfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        /*
         * پنل تعامل اجتماعی: با نشانگر پنهان از درخواست ناقص جدا می‌شود، تا
         * فرم دیگری که این فیلدها را نمی‌فرستد، نظرات را بی‌صدا خاموش نکند.
         */
        $interactionsPosted = !empty($_POST['interactions_present']);
        if ($interactionsPosted) {
            foreach (['likes_enabled', 'comments_enabled', 'comments_require_approval', 'comments_allow_replies'] as $boolKey) {
                if (isset($_POST[$boolKey]) && !is_string($_POST[$boolKey])) {
                    http_response_code(400); exit('Invalid interaction setting');
                }
                $interactionCfgValues[$boolKey] = !empty($_POST[$boolKey]) ? '1' : '0';
            }
            $perPageRaw = $_POST['comments_per_page'] ?? '5';
            if (!is_string($perPageRaw) || !ctype_digit($perPageRaw)) {
                $error = 'تعداد نظرات در هر صفحه باید یک عدد صحیح باشد.';
            } else {
                $interactionCfgValues['comments_per_page'] = (string)max(3, min(20, (int)$perPageRaw));
            }
        }

        $homepageCfg = jhd_normalize_home_config($homepageCfg);
        if ($homepagePanelPosted && $homepageCfg['hero_mode'] === 'manual' && !jhd_home_feature($homepageCfg)) {
            $error = 'مطلب شاخص معتبر نیست؛ یک محتوای منتشرشده انتخاب کنید.';
        }
        $homepageConfigValue = json_encode($homepageCfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $aboutStripPosted = !empty($_POST['home_about_strip_present']);
        if ($aboutStripPosted) {
            $rawStrip = $_POST['home_about_strip'] ?? [];
            if (!is_array($rawStrip)) { http_response_code(400); exit('Invalid about strip setting'); }
            foreach (['enabled', 'title', 'text', 'link_label', 'tone'] as $stripField) {
                if (isset($rawStrip[$stripField]) && !is_string($rawStrip[$stripField])) {
                    http_response_code(400); exit('Invalid about strip setting');
                }
            }
            $rawStrip['enabled'] = !empty($rawStrip['enabled']) ? 1 : 0;
            $aboutStripCfg = jhd_normalize_home_about_strip($rawStrip);
        }
        $aboutStripConfigValue = json_encode($aboutStripCfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        /*
         * بنر مهدوی هم با نشانگر پنهان از درخواست ناقص جدا می‌شود؛ بدون
         * نشانگر، تنظیم ذخیره‌شده دست‌نخورده می‌ماند.
         */
        $mahdiPosted = !empty($_POST['mahdi_banner_present']);
        if ($mahdiPosted) {
            $rawMahdi = $_POST['mahdi_banner'] ?? [];
            if (!is_array($rawMahdi)) { http_response_code(400); exit('Invalid mahdi banner setting'); }
            foreach (['enabled', 'interval'] as $mahdiField) {
                if (isset($rawMahdi[$mahdiField]) && !is_string($rawMahdi[$mahdiField])) {
                    http_response_code(400); exit('Invalid mahdi banner setting');
                }
            }
            $mahdiCfg = jhd_normalize_mahdi_banner([
                'enabled'  => !empty($rawMahdi['enabled']) ? 1 : 0,
                'interval' => (int)($rawMahdi['interval'] ?? 7),
            ]);
        }
        $mahdiConfigValue = json_encode($mahdiCfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $newLogo = '';
        if ($error === '' && (isset($_FILES['logo']) || jhdDirectUploadPath('logo') !== '')) {
            $directLogo = jhdDirectUploadPath('logo');
            if ($directLogo !== '') {
                $newLogo = adoptDirectUpload($directLogo, 'image', 'site');
                if ($newLogo === '') {
                    $error = 'بارگذاری لوگو ناموفق بود. فایل مستقیم در Storage ثبت نشد.';
                }
            } else {
                $file = $_FILES['logo'];
                if (!is_array($file) || !is_string($file['name'] ?? null)) {
                    $error = 'فایل لوگو معتبر نیست.';
                } elseif (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    $newLogo = uploadImage($file, 'site');
                    if ($newLogo === '') {
                        $error = 'بارگذاری لوگو ناموفق بود. فقط تصویر معتبر با حجم مجاز پذیرفته می‌شود.';
                    }
                }
            }
        }

        if ($error === '') {
            $oldLogo = (string)($sets['site_logo'] ?? '');
            try {
                $db->beginTransaction();
                foreach ($fieldLimits as $field => $_maxLength) {
                    upsertSetting($db, $field, $formValues[$field] ?? '');
                }
                upsertSetting($db, 'homepage_config', $homepageConfigValue);
                if ($aboutStripPosted) {
                    upsertSetting($db, 'home_about_strip_config', $aboutStripConfigValue);
                }
                if ($mahdiPosted) {
                    upsertSetting($db, 'mahdi_banner_config', $mahdiConfigValue);
                }
                upsertSetting($db, 'content_rails_config', $railsConfigValue);
                if ($internalPagesPosted) {
                    upsertSetting($db, 'internal_pages_config', $internalPagesConfigValue);
                }
                if ($interactionsPosted) {
                    foreach ($interactionCfgValues as $interactionKey => $interactionValue) {
                        upsertSetting($db, $interactionKey, (string)$interactionValue);
                    }
                }
                if ($newLogo !== '') upsertSetting($db, 'site_logo', $newLogo);
                $db->commit();

                clearSettingCache();
                if ($newLogo !== '' && $oldLogo !== '' && $oldLogo !== $newLogo) {
                    scheduleFileDeletion($oldLogo);
                }
                $_SESSION['flash_msg'] = 'تنظیمات سایت با موفقیت ذخیره شد.';
                $_SESSION['flash_type'] = 'success';
                redirect(url('admin/settings'));
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                error_log('Admin settings save failed: ' . get_class($e));
                $error = 'ذخیره تنظیمات انجام نشد. دوباره تلاش کنید.';
            }
        }
    }
}

$sets = array_merge($sets, $formValues);
?>
<div class="admin-page-heading">
    <div>
        <h1 class="h4 mb-1">تنظیمات سایت</h1>
        <p class="text-muted mb-0">اطلاعات عمومی و راه‌های ارتباطی که در صفحه‌های عمومی نمایش داده می‌شوند.</p>
    </div>
</div>

<?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= sanitize($error) ?></div><?php endif; ?>

<form method="post" enctype="multipart/form-data" class="admin-form" autocomplete="off">
    <?= csrfField() ?>
    <?php /* فهرست چسبان بخش‌ها: پرش سریع به هر پنل تنظیمات + ذخیرهٔ در دسترس. */ ?>
    <nav class="admin-settings-nav" aria-label="فهرست بخش‌های تنظیمات">
        <a href="#admin-site-info-heading"><i class="bi bi-gear" aria-hidden="true"></i>اطلاعات سایت</a>
        <a href="#admin-about-strip-heading"><i class="bi bi-info-card" aria-hidden="true"></i>نوار معرفی</a>
        <a href="#admin-mahdi-heading"><i class="bi bi-stars" aria-hidden="true"></i>بنر مهدوی</a>
        <a href="#admin-interactions-heading"><i class="bi bi-chat-heart" aria-hidden="true"></i>لایک و نظرات</a>
        <a href="#admin-homepage-heading"><i class="bi bi-house" aria-hidden="true"></i>صفحهٔ اصلی</a>
        <a href="#admin-rails-heading"><i class="bi bi-layout-text-window-reverse" aria-hidden="true"></i>انتهای مطلب</a>
        <a href="#admin-internal-pages-heading"><i class="bi bi-files" aria-hidden="true"></i>صفحات داخلی</a>
        <a href="#admin-contact-heading"><i class="bi bi-telephone" aria-hidden="true"></i>تماس</a>
        <a href="#admin-social-heading"><i class="bi bi-share" aria-hidden="true"></i>شبکه‌ها</a>
        <a href="#admin-logo-heading"><i class="bi bi-image" aria-hidden="true"></i>نشان سایت</a>
        <button type="submit" class="admin-settings-nav__save"><i class="bi bi-check2-circle" aria-hidden="true"></i>ذخیره</button>
    </nav>
    <div class="row g-4 admin-settings-layout">
        <div class="col-lg-8">
            <section class="admin-card mb-4" aria-labelledby="admin-site-info-heading">
                <div class="admin-card-header" id="admin-site-info-heading"><span><i class="bi bi-gear ms-2" aria-hidden="true"></i>اطلاعات سایت</span></div>
                <div class="admin-card-body">
                    <div class="mb-3">
                        <label for="setting-site-name">نام سایت</label>
                        <input id="setting-site-name" type="text" name="site_name" class="form-control" maxlength="100" required value="<?= sanitize($sets['site_name'] ?? SITE_NAME) ?>">
                    </div>
                    <div class="mb-3">
                        <label for="setting-site-slogan">شعار سایت</label>
                        <input id="setting-site-slogan" type="text" name="site_slogan" class="form-control" maxlength="200" value="<?= sanitize($sets['site_slogan'] ?? SITE_SLOGAN) ?>">
                    </div>
                    <div class="mb-3">
                        <label for="setting-about-short">معرفی کوتاه</label>
                        <textarea id="setting-about-short" name="about_short" class="form-control" rows="4" maxlength="1200" aria-describedby="about-short-help"><?= sanitize($sets['about_short'] ?? '') ?></textarea>
                        <div class="form-text" id="about-short-help">این متن در صفحهٔ معرفی و بخش‌های عمومی سایت استفاده می‌شود.</div>
                    </div>
                    <div class="mt-3">
                        <label for="setting-about-long">معرفی کامل سایت</label>
                        <textarea id="setting-about-long" name="about_long" class="form-control" rows="12" maxlength="12000" aria-describedby="about-long-help"><?= sanitize($sets['about_long'] ?? '') ?></textarea>
                        <div class="form-text" id="about-long-help">برای متن کامل معرفی مدرسه، سابقه، اهداف، فعالیت‌های آموزشی، پژوهشی، فرهنگی و اطلاعات تکمیلی استفاده کنید. متن شما در صفحهٔ «درباره ما» نمایش داده می‌شود.</div>
                    </div>
                </div>
            </section>

            <section class="admin-card mb-4" aria-labelledby="admin-about-strip-heading">
                <div class="admin-card-header" id="admin-about-strip-heading"><span><i class="bi bi-info-card ms-2" aria-hidden="true"></i>نوار معرفی کوتاه صفحهٔ اصلی</span></div>
                <div class="admin-card-body">
                    <input type="hidden" name="home_about_strip_present" value="1">
                    <label class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" role="switch" id="home-about-strip-enabled" name="home_about_strip[enabled]" value="1"<?= !empty($aboutStripCfg['enabled']) ? ' checked' : '' ?>>
                        <span class="form-check-label">نمایش نوار معرفی جامعة‌الهدی در صفحهٔ اصلی</span>
                    </label>
                    <div class="mb-2">
                        <label class="form-label" for="home-about-strip-title">عنوان کوتاه</label>
                        <input id="home-about-strip-title" class="form-control" name="home_about_strip[title]" maxlength="90" value="<?= sanitize($aboutStripCfg['title']) ?>">
                    </div>
                    <div class="mb-2">
                        <label class="form-label" for="home-about-strip-text">متن یک‌خطی معرفی</label>
                        <textarea id="home-about-strip-text" class="form-control" name="home_about_strip[text]" rows="2" maxlength="200"><?= sanitize($aboutStripCfg['text']) ?></textarea>
                    </div>
                    <div class="row g-2">
                        <div class="col-12 col-sm-6">
                            <label class="form-label" for="home-about-strip-link">متن پیوند</label>
                            <input id="home-about-strip-link" class="form-control" name="home_about_strip[link_label]" maxlength="50" value="<?= sanitize($aboutStripCfg['link_label']) ?>">
                            <div class="form-text">پیوند به صفحهٔ رسمی «درباره ما» است.</div>
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label" for="home-about-strip-tone">رنگ نوار</label>
                            <select id="home-about-strip-tone" class="form-select" name="home_about_strip[tone]">
                                <option value="green"<?= $aboutStripCfg['tone'] === 'green' ? ' selected' : '' ?>>سبز جنگلی (پیشنهادی)</option>
                                <option value="midnight"<?= $aboutStripCfg['tone'] === 'midnight' ? ' selected' : '' ?>>سبز تیره و سرمه‌ای</option>
                                <option value="blue"<?= $aboutStripCfg['tone'] === 'blue' ? ' selected' : '' ?>>آبی تیره</option>
                                <option value="rose"<?= $aboutStripCfg['tone'] === 'rose' ? ' selected' : '' ?>>زرشکی و صورتی تیره</option>
                            </select>
                        </div>
                    </div>
                    <p class="form-text mt-2 mb-0">این نوار سراسری، کم‌ارتفاع و مستقل از بنرهای تبلیغاتی است؛ متن آن در صفحهٔ اصلی به‌صورت امن نمایش داده می‌شود.</p>
                </div>
            </section>

            <section class="admin-card admin-mahdi-card mb-4" aria-labelledby="admin-mahdi-heading">
                <div class="admin-card-header" id="admin-mahdi-heading"><span><i class="bi bi-stars ms-2" aria-hidden="true"></i>بنر مهدوی «او می‌آید»</span></div>
                <div class="admin-card-body">
                    <input type="hidden" name="mahdi_banner_present" value="1">
                    <p class="admin-settings-help">اسلایدر سه‌اسلایدیِ سبک بالای صفحهٔ اصلی با تصویرهای نمادین (بدون چهره‌پردازی) و عبارت‌های «او می‌آید»، «إِنَّ جَدِّيَ الْحُسَيْنَ قُتِلُوا عَطَاشَى» و «أَمْلَأُ الْأَرْضَ قِسْطاً وَعَدْلاً». تعویض خودکار با مکث روی هاور، و احترام به کاهش حرکت در دستگاه کاربر.</p>
                    <label class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" role="switch" id="mahdi-banner-enabled" name="mahdi_banner[enabled]" value="1"<?= !empty($mahdiCfg['enabled']) ? ' checked' : '' ?>>
                        <span class="form-check-label">نمایش بنر مهدوی در صفحهٔ اصلی</span>
                    </label>
                    <label class="form-label" for="mahdi-banner-interval">مدت نمایش هر اسلاید</label>
                    <select id="mahdi-banner-interval" class="form-select" name="mahdi_banner[interval]" style="max-width:200px">
                        <?php foreach ([5, 7, 10, 12] as $mahdiSeconds): ?>
                        <option value="<?= $mahdiSeconds ?>"<?= (int)$mahdiCfg['interval'] === $mahdiSeconds ? ' selected' : '' ?>><?= jhd_count_label($mahdiSeconds) ?> ثانیه</option>
                        <?php endforeach; ?>
                    </select>
                    <ul class="admin-mahdi-slides" aria-label="پیش‌نمایش اسلایدها">
                        <?php foreach (jhd_mahdi_banner_slides() as $mahdiSlide): ?>
                        <li>
                            <img src="<?= sanitize(asset($mahdiSlide['image'])) ?>" alt="" width="72" height="31" loading="lazy" decoding="async">
                            <span><?= sanitize($mahdiSlide['title']) ?></span>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <p class="form-text mt-2 mb-0">مجموع حجم تصویرها کمتر از ۱۵۰ کیلوبایت است؛ برای دیدن بنر زنده به <a href="<?= sanitize(url()) ?>#mahdi-banner" target="_blank" rel="noopener">صفحهٔ اصلی</a> بروید.</p>
                </div>
            </section>

            <section class="admin-card mb-4" aria-labelledby="admin-interactions-heading">
                <div class="admin-card-header" id="admin-interactions-heading"><span><i class="bi bi-chat-heart ms-2" aria-hidden="true"></i>تعامل اجتماعی: لایک و نظرات</span></div>
                <div class="admin-card-body">
                    <input type="hidden" name="interactions_present" value="1">
                    <p class="text-muted small">این تنظیمات روی همهٔ مطالب، کتاب‌ها، درس‌ها و رسانه‌ها اعمال می‌شود. هر نوشتن (لایک/نظر) فقط با حساب کاربریِ واردشده و توکن امنیتی انجام می‌گیرد.</p>
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" role="switch" id="likes-enabled" name="likes_enabled" value="1"<?= ($interactionCfgValues['likes_enabled'] ?? '1') === '1' ? ' checked' : '' ?>>
                        <label class="form-check-label" for="likes-enabled">دکمهٔ «پسندیدن» فعال باشد</label>
                    </div>
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" role="switch" id="comments-enabled" name="comments_enabled" value="1"<?= ($interactionCfgValues['comments_enabled'] ?? '1') === '1' ? ' checked' : '' ?>>
                        <label class="form-check-label" for="comments-enabled">بخش نظرات فعال باشد</label>
                    </div>
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" role="switch" id="comments-approval" name="comments_require_approval" value="1"<?= ($interactionCfgValues['comments_require_approval'] ?? '1') === '1' ? ' checked' : '' ?>>
                        <label class="form-check-label" for="comments-approval">نظرات پیش از انتشار نیاز به تأیید مدیر داشته باشند</label>
                    </div>
                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" role="switch" id="comments-replies" name="comments_allow_replies" value="1"<?= ($interactionCfgValues['comments_allow_replies'] ?? '1') === '1' ? ' checked' : '' ?>>
                        <label class="form-check-label" for="comments-replies">امکان پاسخ به نظرات</label>
                    </div>
                    <label for="comments-per-page" class="form-label">تعداد نظرات در هر بار بارگذاری</label>
                    <select id="comments-per-page" name="comments_per_page" class="form-select" style="max-width:180px">
                        <?php foreach ([3, 5, 8, 10, 15, 20] as $pageSize): ?>
                        <option value="<?= $pageSize ?>"<?= (string)$pageSize === (string)($interactionCfgValues['comments_per_page'] ?? '5') ? ' selected' : '' ?>><?= jhd_count_label($pageSize) ?> نظر</option>
                        <?php endforeach; ?>
                    </select>
                    <p class="text-muted small mt-3 mb-0">برای مدیریت نظرات به بخش <a href="<?= sanitize(url('admin/comments')) ?>">نظرات کاربران</a> بروید.</p>
                </div>
            </section>

            <section class="admin-card mb-4" aria-labelledby="admin-homepage-heading">
                <div class="admin-card-header" id="admin-homepage-heading"><span><i class="bi bi-house ms-2" aria-hidden="true"></i>مدیریت صفحهٔ اصلی</span></div>
                <div class="admin-card-body">
                    <?php if (APP_ENV === 'production' && env_value('VIEW_HASH_KEY', '') === ''): ?>
                    <div class="alert alert-warning">ثبت بازدید جدید تا تنظیم VIEW_HASH_KEY در محیط استقرار غیرفعال است؛ آمار قبلی حفظ شده است. پیش از فعال‌سازی، migration شمارهٔ ۰۰۰۳ را اجرا کنید.</div>
                    <?php endif; ?>
                    <p class="admin-settings-help">هر تیک، یکی از بخش‌های صفحهٔ اصلی را روشن یا خاموش می‌کند و نتیجه <strong>بلافاصله</strong> در صفحهٔ نخست دیده می‌شود. خاموش کردن یک بخش، آن را از سایت حذف نمی‌کند: آرشیو، ناوبری «بیشتر»، فوتر و نقشهٔ سایت همیشه پابرجا می‌مانند.</p>
                    <div class="mb-4">
                        <label class="form-label fw-bold">بخش‌های قابل نمایش در صفحهٔ اصلی</label>
                        <?php /* نشانگر پنهان: بدون آن، «تیکِ خالی» با «درخواستِ ناقص» فرقی ندارد. */ ?>
                        <input type="hidden" name="homepage_sections_present" value="1">
                        <div class="row g-2">
                            <?php
                            $allHomeModes = jhd_display_mode_options();
                            foreach ($homepageSectionLabels as $sectionKey => $sectionLabel):
                                $secCfg = $homepageCfg['layout'][$sectionKey];
                            ?>
                            <div class="col-12 col-sm-6">
                                <div class="border rounded-3 p-2 h-100 bg-light bg-opacity-25">
                                    <label class="form-check border rounded-3 p-2 d-flex gap-2 align-items-center bg-white mb-2">
                                        <input class="form-check-input m-0" type="checkbox" name="homepage_sections[]" value="<?= sanitize($sectionKey) ?>" <?= !empty($homepageEnabled[$sectionKey]) ? 'checked' : '' ?>>
                                        <span class="fw-bold"><?= sanitize($sectionLabel) ?></span>
                                    </label>
                                    <label class="form-label small mb-1">عنوان نمایشی بخش
                                      <input class="form-control form-control-sm" name="homepage_layout[<?= $sectionKey ?>][title]" maxlength="100" value="<?= sanitize($secCfg['title']) ?>">
                                    </label>
                                    <div class="d-flex gap-2 mb-2">
                                      <label class="small flex-grow-1">ترتیب (کوچک‌تر، بالاتر)<input class="form-control form-control-sm" type="number" min="0" max="99" name="homepage_layout[<?= $sectionKey ?>][order]" value="<?= (int)$secCfg['order'] ?>"></label>
                                      <label class="small flex-grow-1">تعداد آیتم<input class="form-control form-control-sm" type="number" min="1" max="<?= in_array($sectionKey, ['popular', 'latest'], true) ? 3 : 12 ?>" name="homepage_layout[<?= $sectionKey ?>][limit]" value="<?= (int)$secCfg['limit'] ?>"></label>
                                    </div>
                                    <?php if ($sectionKey !== 'feature'): ?>
                                    <label class="form-label small mb-1">حالت نمایش کارت‌ها
                                      <select class="form-select form-select-sm" name="homepage_layout[<?= $sectionKey ?>][mode]">
                                        <?php foreach ($allHomeModes as $modeValue => $modeLabel): ?>
                                        <option value="<?= $modeValue ?>" <?= $secCfg['mode'] === $modeValue ? 'selected' : '' ?>><?= sanitize($modeLabel) ?></option>
                                        <?php endforeach; ?>
                                      </select>
                                    </label>
                                    <?php endif; ?>
                                    <div class="row g-1 mb-2">
                                      <div class="col-6">
                                        <label class="form-label small mb-1">روش انتخاب محتوا</label>
                                        <select class="form-select form-select-sm" name="homepage_layout[<?= $sectionKey ?>][selection]">
                                          <?php foreach (['auto' => 'خودکار', 'featured' => 'اولویت شاخص‌ها', 'topic' => 'موضوع علمی', 'manual' => 'انتخاب دستی'] as $selKey => $selLbl): ?>
                                            <option value="<?= $selKey ?>" <?= ($secCfg['selection'] ?? 'auto') === $selKey ? 'selected' : '' ?>><?= $selLbl ?></option>
                                          <?php endforeach; ?>
                                        </select>
                                      </div>
                                      <div class="col-6">
                                        <label class="form-label small mb-1">ترتیب آیتم‌ها</label>
                                        <select class="form-select form-select-sm" name="homepage_layout[<?= $sectionKey ?>][sort]">
                                          <?php foreach (['newest' => 'جدیدترین', 'oldest' => 'قدیمی‌ترین', 'popular' => 'پربازدیدترین', 'featured' => 'شاخص‌ها اول', 'manual' => 'ترتیب دستی'] as $sKey => $sLbl): ?>
                                            <option value="<?= $sKey ?>" <?= ($secCfg['sort'] ?? 'newest') === $sKey ? 'selected' : '' ?>><?= $sLbl ?></option>
                                          <?php endforeach; ?>
                                        </select>
                                      </div>
                                    </div>
                                    <?php if (in_array($sectionKey, ['popular','latest','news','writing','research'], true)): ?>
                                    <label class="form-label small mb-1">دسته‌بندی
                                      <select class="form-select form-select-sm" name="homepage_layout[<?= $sectionKey ?>][category]">
                                        <option value="0">همهٔ دسته‌ها</option>
                                        <?php foreach ($homepageCategories as $cat): ?>
                                        <option value="<?= (int)$cat['id'] ?>" <?= (int)$secCfg['category'] === (int)$cat['id'] ? 'selected' : '' ?>><?= sanitize($cat['name']) ?></option>
                                        <?php endforeach; ?>
                                      </select>
                                    </label>
                                    <?php endif; ?>
                                    <label class="form-label small mb-1">موضوع علمی مرتبط (اختیاری)
                                      <select class="form-select form-select-sm" name="homepage_layout[<?= $sectionKey ?>][topic_id]">
                                        <option value="0">— همه موضوعات —</option>
                                        <?php foreach ($homepageTopics as $ht): ?>
                                        <option value="<?= (int)$ht['id'] ?>" <?= (int)($secCfg['topic_id'] ?? 0) === (int)$ht['id'] ? 'selected' : '' ?>><?= sanitize($ht['name']) ?></option>
                                        <?php endforeach; ?>
                                      </select>
                                    </label>

                                    <details class="mt-2 small">
                                      <summary class="text-muted" style="cursor:pointer">تنظیمات پیشرفته بخش (اجزای کارت، موبایل، لینک هدر و چیدمان دستی)</summary>
                                      <div class="pt-2">
                                        <div class="row g-1 mb-2">
                                          <div class="col-6">
                                            <label class="form-label small mb-0">تصویر/ویدیو</label>
                                            <select class="form-select form-select-sm" name="homepage_layout[<?= $sectionKey ?>][show_media]">
                                              <option value="1" <?= !empty($secCfg['show_media']) ? 'selected' : '' ?>>نمایش</option>
                                              <option value="0" <?= empty($secCfg['show_media']) ? 'selected' : '' ?>>پنهان</option>
                                            </select>
                                          </div>
                                          <div class="col-6">
                                            <label class="form-label small mb-0">خلاصه متن</label>
                                            <select class="form-select form-select-sm" name="homepage_layout[<?= $sectionKey ?>][show_excerpt]">
                                              <option value="1" <?= !empty($secCfg['show_excerpt']) ? 'selected' : '' ?>>نمایش</option>
                                              <option value="0" <?= empty($secCfg['show_excerpt']) ? 'selected' : '' ?>>پنهان</option>
                                            </select>
                                          </div>
                                          <div class="col-6">
                                            <label class="form-label small mb-0">تاریخ انتشار</label>
                                            <select class="form-select form-select-sm" name="homepage_layout[<?= $sectionKey ?>][show_date]">
                                              <option value="1" <?= !empty($secCfg['show_date']) ? 'selected' : '' ?>>نمایش</option>
                                              <option value="0" <?= empty($secCfg['show_date']) ? 'selected' : '' ?>>پنهان</option>
                                            </select>
                                          </div>
                                          <div class="col-6">
                                            <label class="form-label small mb-0">نویسنده/متا</label>
                                            <select class="form-select form-select-sm" name="homepage_layout[<?= $sectionKey ?>][show_meta]">
                                              <option value="1" <?= !empty($secCfg['show_meta']) ? 'selected' : '' ?>>نمایش</option>
                                              <option value="0" <?= empty($secCfg['show_meta']) ? 'selected' : '' ?>>پنهان</option>
                                            </select>
                                          </div>
                                          <?php if (in_array($sectionKey, ['popular', 'latest', 'news', 'announcements', 'writing', 'research'], true)): ?>
                                          <div class="col-6">
                                            <label class="form-label small mb-0">موضوعات مرتبط</label>
                                            <select class="form-select form-select-sm" name="homepage_layout[<?= $sectionKey ?>][show_topics]">
                                              <option value="1" <?= !empty($secCfg['show_topics']) ? 'selected' : '' ?>>نمایش</option>
                                              <option value="0" <?= empty($secCfg['show_topics']) ? 'selected' : '' ?>>پنهان</option>
                                            </select>
                                          </div>
                                          <?php endif; ?>
                                          <?php if ($sectionKey === 'topics'): ?>
                                          <div class="col-6">
                                            <label class="form-label small mb-0">شمارندهٔ مطالب مرتبط</label>
                                            <select class="form-select form-select-sm" name="homepage_layout[<?= $sectionKey ?>][show_counts]">
                                              <option value="1" <?= !empty($secCfg['show_counts']) ? 'selected' : '' ?>>نمایش</option>
                                              <option value="0" <?= empty($secCfg['show_counts']) ? 'selected' : '' ?>>پنهان</option>
                                            </select>
                                          </div>
                                          <?php endif; ?>
                                        </div>
                                        <div class="mb-2">
                                          <label class="form-label small mb-0">حالت نمایش اختصاصی در موبایل</label>
                                          <select class="form-select form-select-sm" name="homepage_layout[<?= $sectionKey ?>][mobile_mode]">
                                            <option value="same" <?= ($secCfg['mobile_mode'] ?? 'same') === 'same' ? 'selected' : '' ?>>هماهنگ با دسکتاپ</option>
                                            <?php foreach (['compact' => 'چیدمان فشرده', 'list' => 'فهرست تک‌ستونی', 'slider' => 'اسلایدر افقی', 'minimal' => 'فقط عنوان و پیوند'] as $mVal => $mLbl): ?>
                                              <option value="<?= $mVal ?>" <?= ($secCfg['mobile_mode'] ?? 'same') === $mVal ? 'selected' : '' ?>><?= sanitize($mLbl) ?></option>
                                            <?php endforeach; ?>
                                          </select>
                                        </div>
                                        <div class="row g-1 mb-2">
                                          <div class="col-6">
                                            <label class="form-label small mb-0">متن لینک هدر</label>
                                            <input class="form-control form-control-sm" name="homepage_layout[<?= $sectionKey ?>][more_label]" value="<?= sanitize((string)($secCfg['more_label'] ?? 'مشاهده همه')) ?>">
                                          </div>
                                          <div class="col-6">
                                            <label class="form-label small mb-0">نشانی صفحه اختصاصی</label>
                                            <input class="form-control form-control-sm" dir="ltr" name="homepage_layout[<?= $sectionKey ?>][more_url]" value="<?= sanitize((string)($secCfg['more_url'] ?? '')) ?>" placeholder="خالی = پیش‌فرض">
                                          </div>
                                        </div>
                                        <div>
                                          <label class="form-label small mb-0">شناسه‌های انتخاب دستی (با ویرگول، مثلاً 3,7,12)</label>
                                          <input class="form-control form-control-sm" dir="ltr" name="homepage_layout[<?= $sectionKey ?>][manual_ids]" value="<?= sanitize(implode(',', $secCfg['manual_ids'] ?? [])) ?>">
                                        </div>
                                      </div>
                                    </details>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div>
                        <label class="form-label">روش انتخاب مطلب شاخص
                          <select class="form-select" name="homepage_hero_mode">
                            <?php foreach (['auto' => 'خودکار: جدیدترین مطلب منتشرشده', 'manual' => 'انتخاب دستی', 'off' => 'غیرفعال'] as $mode => $label): ?>
                            <option value="<?= $mode ?>" <?= $homepageCfg['hero_mode'] === $mode ? 'selected' : '' ?>><?= $label ?></option>
                            <?php endforeach; ?>
                          </select>
                        </label>
                        <label for="homepage-hero-post" class="form-label fw-bold">انتخاب از همهٔ محتوای منتشرشده</label>
                        <select id="homepage-hero-post" name="homepage_feature_ref" class="form-select">
                          <option value="">انتخاب محتوا</option>
                          <?php foreach ($homepageSources as $kind => $items): ?>
                          <optgroup label="<?= $kind === 'post' ? 'مطالب' : ($kind === 'book' ? 'کتاب‌ها' : 'درس‌ها') ?>">
                            <?php foreach ($items as $hp): $ref = $kind . ':' . (int)$hp['id']; ?>
                            <option value="<?= $ref ?>" <?= $homepageCfg['hero_kind'] === $kind && $homepageHeroId === (int)$hp['id'] ? 'selected' : '' ?>><?= sanitize(postTypeLabel($kind === 'post' ? $hp['post_type'] : $kind)) ?> — <?= sanitize($hp['title']) ?></option>
                            <?php endforeach; ?>
                          </optgroup>
                          <?php endforeach; ?>
                        </select>
                        <div class="form-text">این مطلب با تصویر در یک طرف و تیتر و خلاصه در طرف دیگر، به‌شکل افقی و کنترل‌شده بالای صفحهٔ اصلی می‌نشیند؛ در موبایل هم افقی می‌ماند.</div>
                        <div class="row g-2 mt-1">
                          <div class="col-12 col-sm-6">
                            <label class="form-label">تراکم چیدمان صفحهٔ اصلی
                              <select class="form-select" name="homepage_density">
                                <?php foreach (['compact' => 'فشرده (اسکرول کمتر، مطالب بیشتر)', 'cozy' => 'راحت (فاصلهٔ بیشتر بین بخش‌ها)'] as $densityValue => $densityLabel): ?>
                                <option value="<?= $densityValue ?>" <?= $homepageCfg['density'] === $densityValue ? 'selected' : '' ?>><?= $densityLabel ?></option>
                                <?php endforeach; ?>
                              </select>
                            </label>
                          </div>
                          <div class="col-12 col-sm-6">
                            <label class="form-label">اندازهٔ بندانگشتی کارت‌های فشرده
                              <select class="form-select" name="homepage_thumb">
                                <?php foreach (['sm' => 'کوچک (پیش‌فرض)', 'md' => 'متوسط'] as $thumbValue => $thumbLabel): ?>
                                <option value="<?= $thumbValue ?>" <?= $homepageCfg['thumb'] === $thumbValue ? 'selected' : '' ?>><?= $thumbLabel ?></option>
                                <?php endforeach; ?>
                              </select>
                            </label>
                          </div>
                        </div>
                    </div>
                    <div class="alert alert-light border mt-3 mb-0 small">
                        تیک «برگزیدهٔ سردبیر» را هنگام ایجاد یا ویرایش هر مطلب فعال کنید تا در فهرست‌های دیگر هم بالا بیاید. در حالت خودکار، جدیدترین مطلب منتشرشده (با ترتیب تاریخ و سپس شناسه) شاخص می‌شود؛ حالت دستی فقط همان محتوای انتخاب‌شده را نمایش می‌دهد.
                    </div>
                </div>
            </section>

            <section class="admin-card mb-4" aria-labelledby="admin-rails-heading">
                <div class="admin-card-header" id="admin-rails-heading"><span><i class="bi bi-layout-text-window-reverse ms-2" aria-hidden="true"></i>انتهای مطلب: تازه‌ترین‌ها و پربازدیدترین‌ها</span></div>
                <div class="admin-card-body">
                    <p class="admin-settings-help">دو فهرست کوچک و افقی که پس از متن هر خبر/مقاله و پیش از فوتر می‌آیند: «تازه‌ترین‌های هم‌نوع» با تاریخ واقعی انتشار و «پربازدیدترین‌های هم‌نوع» با شمارندهٔ واقعی بازدید. اگر مطلب واجد شرایطی نباشد، بخش مربوطه نمایش داده نمی‌شود و هیچ محتوای ساختگی جای آن را نمی‌گیرد.</p>
                    <?php /* نشانگر پنهان: تیک‌های خالی از درخواست ناقص جدا می‌شوند. */ ?>
                    <input type="hidden" name="content_rails_present" value="1">
                    <div class="row g-2">
                        <div class="col-12 col-sm-6">
                            <label class="form-check border rounded-3 p-2 d-flex gap-2 align-items-center">
                                <input class="form-check-input m-0" type="checkbox" name="content_rails[]" value="latest" <?= $railsCfg['latest_enabled'] ? 'checked' : '' ?>>
                                <span>نمایش «تازه‌ترین‌های هم‌نوع»</span>
                            </label>
                            <label class="form-label">تعداد موارد تازه‌ترین‌ها
                                <input class="form-control" type="number" min="1" max="8" name="rails_latest_count" value="<?= (int)$railsCfg['latest_count'] ?>">
                            </label>
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-check border rounded-3 p-2 d-flex gap-2 align-items-center">
                                <input class="form-check-input m-0" type="checkbox" name="content_rails[]" value="popular" <?= $railsCfg['popular_enabled'] ? 'checked' : '' ?>>
                                <span>نمایش «پربازدیدترین‌های هم‌نوع»</span>
                            </label>
                            <label class="form-label">تعداد موارد پربازدیدترین‌ها
                                <input class="form-control" type="number" min="1" max="8" name="rails_popular_count" value="<?= (int)$railsCfg['popular_count'] ?>">
                            </label>
                            <label class="form-label">آستانهٔ پربازدیدشدن (حداقل بازدید واقعی)
                                <input class="form-control" type="number" min="1" max="100000" name="rails_min_views" value="<?= (int)$railsCfg['min_views'] ?>">
                            </label>
                            <div class="form-text">این آستانه برای بخش «پربازدیدترین‌ها» در صفحهٔ اصلی هم اعمال می‌شود.</div>
                        </div>
                    </div>
                </div>
            </section>

            <section class="admin-card mb-4" aria-labelledby="admin-internal-pages-heading">
                <div class="admin-card-header" id="admin-internal-pages-heading"><span><i class="bi bi-files ms-2" aria-hidden="true"></i>مدیریت نمایش صفحات داخلی (موضوعات، آرشیوها و صفحات تکی)</span></div>
                <div class="admin-card-body">
                    <p class="admin-settings-help">از این بخش می‌توانید نحوه نمایش، ترتیب محتوا، تعداد آیتم‌ها و نمایش یا پنهان‌سازی اجزای کارت را برای هر صفحهٔ داخلی به‌صورت مستقل از صفحهٔ اصلی تنظیم کنید.</p>
                    <input type="hidden" name="internal_pages_present" value="1">
                    <div class="row g-2">
                        <?php
                        $internalModes = jhd_display_mode_options();
                        foreach ($internalPagesDefs as $pageKey => $pageDef):
                            $pCfg = $internalPagesCfg[$pageKey] ?? $pageDef;
                            $isSinglePage = in_array($pageKey, ['post', 'lesson', 'book'], true);
                        ?>
                        <div class="col-12 col-md-6">
                            <div class="border rounded-3 p-2 h-100 bg-light bg-opacity-25">
                                <div class="fw-bold small mb-2 text-primary"><i class="bi bi-file-earmark-richtext ms-1"></i><?= sanitize($pageDef['label']) ?></div>
                                <?php if (!$isSinglePage): ?>
                                <div class="row g-1 mb-2">
                                    <div class="col-12">
                                        <label class="form-label small mb-1">حالت نمایش کارت‌ها</label>
                                        <select class="form-select form-select-sm" name="internal_pages[<?= $pageKey ?>][mode]">
                                            <?php foreach ($internalModes as $mVal => $mLbl): ?>
                                                <option value="<?= $mVal ?>" <?= ($pCfg['mode'] ?? 'grid') === $mVal ? 'selected' : '' ?>><?= sanitize($mLbl) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-7">
                                        <label class="form-label small mb-1">ترتیب پیش‌فرض محتوا</label>
                                        <select class="form-select form-select-sm" name="internal_pages[<?= $pageKey ?>][sort]">
                                            <?php foreach (['newest' => 'جدیدترین', 'oldest' => 'قدیمی‌ترین', 'popular' => 'پربازدیدترین', 'featured' => 'شاخص‌ها اول'] as $sVal => $sLbl): ?>
                                                <option value="<?= $sVal ?>" <?= ($pCfg['sort'] ?? 'newest') === $sVal ? 'selected' : '' ?>><?= $sLbl ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-5">
                                        <label class="form-label small mb-1">تعداد در صفحه</label>
                                        <input type="number" min="1" max="48" class="form-control form-control-sm" name="internal_pages[<?= $pageKey ?>][per_page]" value="<?= (int)($pCfg['per_page'] ?? 12) ?>">
                                    </div>
                                </div>
                                <div class="row g-1">
                                    <div class="col-6">
                                        <label class="form-label small mb-0">تصویر/ویدیو</label>
                                        <select class="form-select form-select-sm" name="internal_pages[<?= $pageKey ?>][show_media]">
                                            <option value="1" <?= !empty($pCfg['show_media']) ? 'selected' : '' ?>>نمایش</option>
                                            <option value="0" <?= empty($pCfg['show_media']) ? 'selected' : '' ?>>پنهان</option>
                                        </select>
                                    </div>
                                    <div class="col-6">
                                        <label class="form-label small mb-0">خلاصه متن</label>
                                        <select class="form-select form-select-sm" name="internal_pages[<?= $pageKey ?>][show_excerpt]">
                                            <option value="1" <?= !empty($pCfg['show_excerpt']) ? 'selected' : '' ?>>نمایش</option>
                                            <option value="0" <?= empty($pCfg['show_excerpt']) ? 'selected' : '' ?>>پنهان</option>
                                        </select>
                                    </div>
                                    <div class="col-6">
                                        <label class="form-label small mb-0">تاریخ و متا</label>
                                        <select class="form-select form-select-sm" name="internal_pages[<?= $pageKey ?>][show_date]">
                                            <option value="1" <?= !empty($pCfg['show_date']) ? 'selected' : '' ?>>نمایش</option>
                                            <option value="0" <?= empty($pCfg['show_date']) ? 'selected' : '' ?>>پنهان</option>
                                        </select>
                                        <input type="hidden" name="internal_pages[<?= $pageKey ?>][show_meta]" value="<?= !empty($pCfg['show_meta']) ? '1' : '0' ?>">
                                    </div>
                                    <div class="col-6">
                                        <label class="form-label small mb-0">نوار موضوعات</label>
                                        <select class="form-select form-select-sm" name="internal_pages[<?= $pageKey ?>][show_filter_bar]">
                                            <option value="1" <?= !empty($pCfg['show_filter_bar']) ? 'selected' : '' ?>>نمایش</option>
                                            <option value="0" <?= empty($pCfg['show_filter_bar']) ? 'selected' : '' ?>>پنهان</option>
                                        </select>
                                        <input type="hidden" name="internal_pages[<?= $pageKey ?>][show_topics]" value="1">
                                    </div>
                                </div>
                                <?php else: ?>
                                <div class="row g-1">
                                    <div class="col-6">
                                        <label class="form-label small mb-1">نمایش مطالب/موارد مرتبط</label>
                                        <select class="form-select form-select-sm" name="internal_pages[<?= $pageKey ?>][show_related]">
                                            <option value="1" <?= !empty($pCfg['show_related']) ? 'selected' : '' ?>>فعال</option>
                                            <option value="0" <?= empty($pCfg['show_related']) ? 'selected' : '' ?>>غیرفعال</option>
                                        </select>
                                    </div>
                                    <div class="col-6">
                                        <label class="form-label small mb-1">تعداد موارد مرتبط</label>
                                        <input type="number" min="1" max="12" class="form-control form-control-sm" name="internal_pages[<?= $pageKey ?>][related_limit]" value="<?= (int)($pCfg['related_limit'] ?? 4) ?>">
                                    </div>
                                    <div class="col-6">
                                        <label class="form-label small mb-0">نمایش برچسب موضوعات علمی</label>
                                        <select class="form-select form-select-sm" name="internal_pages[<?= $pageKey ?>][show_topics]">
                                            <option value="1" <?= !empty($pCfg['show_topics']) ? 'selected' : '' ?>>نمایش</option>
                                            <option value="0" <?= empty($pCfg['show_topics']) ? 'selected' : '' ?>>پنهان</option>
                                        </select>
                                    </div>
                                    <div class="col-6">
                                        <label class="form-label small mb-0">حالت کارت‌های مرتبط</label>
                                        <select class="form-select form-select-sm" name="internal_pages[<?= $pageKey ?>][mode]">
                                            <?php foreach ($internalModes as $mVal => $mLbl): ?>
                                                <option value="<?= $mVal ?>" <?= ($pCfg['mode'] ?? 'grid') === $mVal ? 'selected' : '' ?>><?= sanitize($mLbl) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </section>

            <section class="admin-card mb-4" aria-labelledby="admin-contact-heading">
                <div class="admin-card-header" id="admin-contact-heading"><span><i class="bi bi-telephone ms-2" aria-hidden="true"></i>اطلاعات تماس</span></div>
                <div class="admin-card-body">
                    <div class="mb-3">
                        <label for="setting-address">نشانی</label>
                        <input id="setting-address" type="text" name="address" class="form-control" maxlength="300" value="<?= sanitize($sets['address'] ?? SITE_ADDRESS) ?>">
                    </div>
                    <div class="mb-3">
                        <label for="setting-map-url">موقعیت مدرسه روی نقشه</label>
                        <input id="setting-map-url" type="url" name="map_url" class="form-control" maxlength="2048" inputmode="url" placeholder="https://maps.app.goo.gl/..." value="<?= sanitize($sets['map_url'] ?? SITE_MAP_URL) ?>">
                        <div class="form-text">پیوند گوگل‌مپ در صفحه‌های معرفی، تماس و فوتر نمایش داده می‌شود؛ بعداً از همین بخش قابل تغییر است.</div>
                    </div>
                    <div class="mb-3">
                        <label for="setting-phone">شماره تلفن</label>
                        <input id="setting-phone" type="tel" name="phone" class="form-control" maxlength="50" inputmode="tel" value="<?= sanitize($sets['phone'] ?? SITE_PHONE) ?>">
                    </div>
                    <div>
                        <label for="setting-email">ایمیل</label>
                        <input id="setting-email" type="email" name="email" class="form-control" maxlength="254" autocomplete="email" value="<?= sanitize($sets['email'] ?? SITE_EMAIL) ?>">
                    </div>
                </div>
            </section>

            <section class="admin-card" aria-labelledby="admin-social-heading">
                <div class="admin-card-header" id="admin-social-heading"><span><i class="bi bi-share ms-2" aria-hidden="true"></i>شبکه‌های اجتماعی</span></div>
                <div class="admin-card-body">
                    <p class="admin-settings-help">پیوندها باید با <code>https://</code> شروع شوند. موارد خالی در سایت نمایش داده نمی‌شوند.</p>
                    <div class="mb-3">
                        <label for="setting-telegram"><i class="bi bi-telegram ms-2 text-info"></i>تلگرام</label>
                        <input id="setting-telegram" type="url" name="social_telegram" class="form-control" maxlength="2048" inputmode="url" placeholder="https://t.me/..." value="<?= sanitize($sets['social_telegram'] ?? '') ?>">
                    </div>
                    <div class="mb-3">
                        <label for="setting-youtube"><i class="bi bi-youtube ms-2 text-danger"></i>یوتیوب</label>
                        <input id="setting-youtube" type="url" name="social_youtube" class="form-control" maxlength="2048" inputmode="url" placeholder="https://youtube.com/..." value="<?= sanitize($sets['social_youtube'] ?? '') ?>">
                    </div>
                    <div>
                        <label for="setting-instagram"><i class="bi bi-instagram ms-2 text-warning"></i>اینستاگرام</label>
                        <input id="setting-instagram" type="url" name="social_instagram" class="form-control" maxlength="2048" inputmode="url" placeholder="https://instagram.com/..." value="<?= sanitize($sets['social_instagram'] ?? '') ?>">
                    </div>
                </div>
            </section>
        </div>

        <div class="col-lg-4">
            <aside class="admin-settings-aside">
                <section class="admin-card mb-4" aria-labelledby="admin-media-heading">
                    <div class="admin-card-header" id="admin-media-heading"><span><i class="bi bi-images ms-2" aria-hidden="true"></i>مدیریت رسانه</span></div>
                    <div class="admin-card-body">
                        <p class="admin-settings-help mb-3">دسترسی سریع به کتابخانه رسانه، ویدیوها و صوت‌ها از همین بخش.</p>
                        <div class="d-flex flex-wrap gap-2">
                            <a class="btn btn-sm btn-outline-primary" href="<?= adminUrl('media') ?>"><i class="bi bi-images ms-1"></i>کتابخانه رسانه</a>
                            <a class="btn btn-sm btn-outline-primary" href="<?= adminUrl('videos') ?>"><i class="bi bi-camera-video ms-1"></i>ویدیوها</a>
                            <a class="btn btn-sm btn-outline-primary" href="<?= adminUrl('audios') ?>"><i class="bi bi-music-note-beamed ms-1"></i>صوت‌ها</a>
                        </div>
                        <div class="form-text mt-3">محدودیت فعلی برنامه: تصویر تا 20MB و ویدیو تا 150MB برای هر فایل؛ ویدیوهای بزرگ‌تر از سقف درخواست Vercel با آپلود مستقیم و resumable به Storage فرستاده می‌شوند.</div>
                    </div>
                </section>
                <section class="admin-card mb-4" aria-labelledby="admin-logo-heading">
                    <div class="admin-card-header" id="admin-logo-heading"><span><i class="bi bi-image ms-2" aria-hidden="true"></i>نشان سایت</span></div>
                    <div class="admin-card-body">
                        <?php $logoDisplay = (string)($sets['site_logo'] ?? 'assets/img/logo.png'); ?>
                        <img class="admin-settings-logo" src="<?= sanitize(imgUrl($logoDisplay)) ?>" alt="نشان فعلی سایت" loading="lazy" decoding="async">
                        <label for="setting-logo" class="mt-3">بارگذاری نشان تازه</label>
                        <input id="setting-logo" type="file" name="logo" class="form-control" accept="image/jpeg,image/png,image/gif,image/webp">
                        <div class="form-text">تصویر معتبر با حجم مجاز انتخاب کنید؛ فایل قبلی پس از ذخیره پاک‌سازی می‌شود.</div>
                    </div>
                </section>
                <div class="admin-card admin-settings-save">
                    <div class="admin-card-body">
                        <button type="submit" class="btn btn-success w-100"><i class="bi bi-check-circle ms-1" aria-hidden="true"></i>ذخیره تنظیمات</button>
                    </div>
                </div>
            </aside>
        </div>
    </div>
</form>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
