<?php
/**
 * includes/mahdi-banner.php — بنر متحرک مهدوی «او می‌آید»
 *
 * یک اسلایدر سه‌اسلایدی، سبک و کم‌حجم برای صفحهٔ اصلی:
 *   ۱. «او می‌آید» — وعدهٔ ظهور
 *   ۲. عبارت منسوب: «إِنَّ جَدِّيَ الْحُسَيْنَ قَتَلُوهُ عَطْشَانًا»
 *   ۳. وعدهٔ عدالت: «أَمْلَأُ الْأَرْضَ قِسْطاً وَعَدْلاً»
 *
 * اصول طراحی:
 *   - تصویرها نمادین و بدون چهره‌پردازی‌اند (حرمت نگارهٔ معصوم)، از پیش
 *     بهینه شده‌اند (WebP، مجموعاً ≈۱۳۰ کیلوبایت) و اسلایدهای ۲ و ۳ تنبل
 *     بارگذاری می‌شوند.
 *   - حرکت‌ها فقط CSS هستند (میان‌بر fade + آرام‌زوم)؛ JS کوچکِ همراه،
 *     تعویض خودکار را با مکث روی هاور/فوکوس، تب پنهان و بیرونِ دید مدیریت
 *     می‌کند و prefers-reduced-motion را محترم می‌شمارد.
 *   - روشن/خاموش و دور تعویض از /admin/settings کنترل می‌شود
 *     (کلید settings: mahdi_banner_config — بدون جدول تازه).
 */
declare(strict_types=1);

require_once __DIR__ . '/functions.php';

/** هنجارسازی تنظیمات بنر مهدوی؛ ورودی نامعتبر هرگز صفحه را نمی‌شکند. */
function jhd_normalize_mahdi_banner(array $cfg): array
{
    $interval = (int)($cfg['interval'] ?? 7);
    if ($interval < 4) $interval = 4;
    if ($interval > 15) $interval = 15;
    return [
        'enabled'  => array_key_exists('enabled', $cfg) ? (bool)$cfg['enabled'] : true,
        'interval' => $interval,
    ];
}

function jhd_mahdi_banner_settings(): array
{
    $cfg = json_decode((string)getSetting('mahdi_banner_config', ''), true);
    return jhd_normalize_mahdi_banner(is_array($cfg) ? $cfg : []);
}

/** متن‌های ثابت و مراقبت‌شدهٔ اسلایدها؛ تصویرها نمادین و بدون چهره‌اند. */
function jhd_mahdi_banner_slides(): array
{
    return [
        [
            'image'   => 'assets/img/mahdi/slide-1.webp',
            'alt'     => 'پیکری نورانی در مسیر روشن به سوی حرم؛ تصویری نمادین از انتظار ظهور',
            'kicker'  => 'وعدهٔ الهی',
            'title'   => 'او می‌آید',
            'arabic'  => false,
            'sub'     => 'جهان در انتظار منجی موعود است؛ حضرت مهدی (عج) خواهد آمد و زمین را نورانی خواهد کرد.',
        ],
        [
            'image'   => 'assets/img/mahdi/slide-2.webp',
            'alt'     => 'مشک آب و پرچم سبز در غروب کنار فرات؛ یادآور تشنه‌لبی کربلا',
            'kicker'  => 'عبارت منسوب به امام مهدی (عج)',
            'title'   => 'إِنَّ جَدِّيَ الْحُسَيْنَ قَتَلُوهُ عَطْشَانًا',
            'arabic'  => true,
            'sub'     => 'ای مردم جهان! جدّ من حسین (ع) را تشنه‌لب شهید کردند.',
        ],
        [
            'image'   => 'assets/img/mahdi/slide-3.webp',
            'alt'     => 'سپیده‌دم شهر مقدس با گنبد سبز و پرواز کبوترها؛ نوید عدالت و صلح',
            'kicker'  => 'وعدهٔ منجی',
            'title'   => 'أَمْلَأُ الْأَرْضَ قِسْطاً وَعَدْلاً',
            'arabic'  => true,
            'sub'     => 'زمین را پر از عدل و داد خواهم کرد، آن‌سان که از ستم و بیداد آکنده شده است.',
        ],
    ];
}

/**
 * رندر بنر. وقتی فعال باشد پرچم سراسری نیاز به CSS/JS را روشن می‌کند تا
 * هدر و فوتر فقط در همین صفحه دارایی‌های بنر را بارگذاری کنند.
 */
function jhd_render_mahdi_banner(?array $settings = null): string
{
    $cfg = jhd_normalize_mahdi_banner($settings ?? jhd_mahdi_banner_settings());
    if (empty($cfg['enabled'])) return '';

    $GLOBALS['JHD_NEEDS_MAHDI_BANNER'] = true;
    $slides = jhd_mahdi_banner_slides();
    $count = count($slides);
    $faDigits = static fn(int $n): string => strtr((string)$n, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);

    $html = '<section class="jhd-mahdi" id="mahdi-banner" role="region" aria-roledescription="اسلایدر" aria-label="بنر مهدوی؛ او می‌آید" data-interval="' . (int)$cfg['interval'] . '" style="--jhd-mahdi-interval:' . (int)$cfg['interval'] . 's">';
    $html .= '<div class="jhd-mahdi__viewport">';
    foreach ($slides as $i => $slide) {
        $active = $i === 0;
        $html .= '<div class="jhd-mahdi__slide' . ($active ? ' is-active' : '') . '" role="group" aria-roledescription="اسلاید" aria-label="' . $faDigits($i + 1) . ' از ' . $faDigits($count) . '"' . ($active ? '' : ' aria-hidden="true"') . '>';
        $html .= '<img class="jhd-mahdi__img" src="' . sanitize(asset($slide['image'])) . '" alt="' . sanitize($slide['alt']) . '" width="1400" height="594" decoding="async"' . ($active ? ' fetchpriority="high"' : ' loading="lazy"') . '>';
        $html .= '<div class="jhd-mahdi__veil" aria-hidden="true"></div>';
        $html .= '<div class="jhd-mahdi__content">'
            . '<span class="jhd-mahdi__kicker"><i class="bi bi-stars" aria-hidden="true"></i>' . sanitize($slide['kicker']) . '</span>'
            . '<h2 class="jhd-mahdi__title' . ($slide['arabic'] ? ' jhd-mahdi__title--ar' : '') . '"' . ($slide['arabic'] ? ' lang="ar"' : '') . '>' . sanitize($slide['title']) . '</h2>'
            . '<span class="jhd-mahdi__rule" aria-hidden="true"></span>'
            . '<p class="jhd-mahdi__sub">' . sanitize($slide['sub']) . '</p>'
            . '</div>';
        $html .= '</div>';
    }
    $html .= '<span class="jhd-mahdi__glow" aria-hidden="true"></span>';
    $html .= '</div>';

    $html .= '<div class="jhd-mahdi__controls">';
    $html .= '<button type="button" class="jhd-mahdi__arrow" data-mahdi-prev aria-label="اسلاید قبلی"><i class="bi bi-chevron-right" aria-hidden="true"></i></button>';
    $html .= '<div class="jhd-mahdi__dots" role="tablist" aria-label="انتخاب اسلاید">';
    foreach ($slides as $i => $slide) {
        $html .= '<button type="button" class="jhd-mahdi__dot' . ($i === 0 ? ' is-active' : '') . '" role="tab" aria-selected="' . ($i === 0 ? 'true' : 'false') . '" data-mahdi-dot="' . $i . '" aria-label="اسلاید ' . $faDigits($i + 1) . '"><span class="jhd-mahdi__dot-fill" aria-hidden="true"></span></button>';
    }
    $html .= '</div>';
    $html .= '<span class="jhd-mahdi__count" aria-hidden="true"><b data-mahdi-current>۱</b> / ' . $faDigits($count) . '</span>';
    $html .= '<button type="button" class="jhd-mahdi__arrow" data-mahdi-next aria-label="اسلاید بعدی"><i class="bi bi-chevron-left" aria-hidden="true"></i></button>';
    $html .= '</div>';

    return $html . '</section>';
}
