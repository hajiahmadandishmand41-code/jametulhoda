<?php
/**
 * includes/cards.php — لایهٔ اجزای محتوایی Design System
 * ───────────────────────────────────────────────────────────────────────────
 * همهٔ فهرست‌ها و صفحهٔ اصلی از همین چند تابع استفاده می‌کنند تا یک زبان بصری
 * واحد داشته باشیم: کارت، آیتم فشرده، ردیف سرمقاله‌ای، ردیف رویداد، کاشی
 * موضوع، کاشی کتاب، ردیف درس، کارت رسانه، ردیف صوت، نگارخانه، فایل‌ها،
 * اشتراک‌گذاری و حالت خالی.
 *
 * اصل: «محتوا قهرمان است» — هیچ تصویر جایگزین ساختگی تولید نمی‌کنیم؛ وقتی
 * رسانه‌ای وجود ندارد کارت به شکل متنیِ سرمقاله‌ای نمایش داده می‌شود.
 */

/* ══════════════════════════════════════════════════════════════════════════
 * ۱) هستهٔ Design System — یک کارت واحد برای تمام انواع محتوا
 * ──────────────────────────────────────────────────────────────────────────
 * هر خبر، مقاله، گزارش، پژوهش، اطلاعیه، رویداد، پرسش‌وپاسخ، کتاب، درس،
 * ویدیو، صوت و موضوع در سراسر سایت با همین یک تابع رندر می‌شود؛ بنابراین
 * اندازه، نسبت تصویر، فاصله، تایپوگرافی، دکمه‌ها و رفتار Responsive همه‌جا
 * یکسان است. هر تفاوتی فقط «گونه» (variant) همین کارت است، نه یک طرح تازه.
 * ══════════════════════════════════════════════════════════════════════════ */

/** ستون استاندارد گرید کارت‌ها (یک ستون در موبایل، دو در تبلت، سه در دسکتاپ). */
const JHD_CARD_COL = 'col-12 col-sm-6 col-lg-4';

/** آیکون پیش‌فرض هر نوع محتوا — برای قاب تصویرِ بدون عکس. */
function jhd_type_icon(string $type): string {
    return match ($type) {
        'news'         => 'bi-newspaper',
        'article'      => 'bi-file-earmark-richtext',
        'research'     => 'bi-journal-richtext',
        'report'       => 'bi-card-text',
        'announcement' => 'bi-megaphone',
        'speech'       => 'bi-mic',
        'program'      => 'bi-calendar-event',
        'religious'    => 'bi-moon-stars',
        'event'        => 'bi-calendar-event',
        'qa'           => 'bi-patch-question',
        'book'         => 'bi-book',
        'lesson'       => 'bi-mortarboard',
        'topic'        => 'bi-diagram-3',
        'video'        => 'bi-camera-video',
        'audio'        => 'bi-soundwave',
        'document'     => 'bi-file-earmark-pdf',
        'media'        => 'bi-play-circle',
        default        => 'bi-journal-text',
    };
}

/** کلاس CSS امن برای نوع محتوا. */
function jhd_type_class(string $type): string {
    $clean = preg_replace('/[^a-z]/', '', strtolower($type));
    return $clean !== '' ? $clean : 'post';
}

/**
 * پیش‌بارگذاری موضوعات چند مطلب با یک کوئری (رفع N+1 در فهرست‌های بزرگ).
 * فهرست‌ها پیش از رندر کارت‌ها این تابع را صدا می‌زنند؛ jhd_card_topics()
 * سپس از همان حافظهٔ درخواست می‌خواند و هیچ کوئری تکراری اجرا نمی‌شود.
 */
/** حافظهٔ موضوعات مطالب در طول یک درخواست؛ برای جلوگیری از کوئری‌های تکراری. */
function &jhd_post_topics_cache(): array {
    static $cache = [];
    return $cache;
}

function jhd_preload_post_topics(array $posts): void {
    jhd_preload_post_images($posts);
    static $loaded = [];
    $ids = [];
    foreach ($posts as $post) {
        if (!is_array($post)) continue;
        $id = (int)($post['id'] ?? 0);
        if ($id > 0 && !isset($loaded[$id])) $ids[$id] = $id;
    }
    if (!$ids) return;
    $cache =& jhd_post_topics_cache();
    try {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = getDB()->prepare(
            "SELECT pt.post_id, t.* FROM post_topics pt JOIN topics t ON t.id = pt.topic_id
             WHERE pt.post_id IN ($marks) ORDER BY t.sort_order ASC, t.id ASC"
        );
        $stmt->execute(array_values($ids));
        foreach ($ids as $id) { $cache[$id] = $cache[$id] ?? []; $loaded[$id] = true; }
        foreach ($stmt->fetchAll() as $row) {
            $pid = (int)$row['post_id'];
            unset($row['post_id']);
            $cache[$pid][] = $row;
        }
    } catch (Throwable) {
        foreach ($ids as $id) { $cache[$id] = $cache[$id] ?? []; $loaded[$id] = true; }
    }
}

/**
 * پیش‌بارگذاری تصاویر گالری مطالب با یک Query مشترک.
 * تصاویر فقط برای یافتن تصویر شاخصِ جایگزین در نبود featured_image خوانده می‌شوند.
 * کارت‌ها همواره تک‌تصویری‌اند؛ گالری فقط داخل صفحهٔ خود مطلب باقی می‌ماند.
 */
function jhd_preload_post_images(array $posts): void {
    static $loaded = [];
    $ids = [];
    foreach ($posts as $post) {
        if (!is_array($post)) continue;
        $id = (int)($post['id'] ?? 0);
        if ($id > 0 && !isset($loaded[$id])) $ids[$id] = $id;
    }
    if (!$ids) return;

    $cache =& jhd_post_images_cache();
    foreach ($ids as $id) {
        $cache[$id] = $cache[$id] ?? [];
        $loaded[$id] = true;
    }
    $marks = implode(',', array_fill(0, count($ids), '?'));
    // ترتیب دستی مدیر در گالری (`post_images.sort_order`) باید در پیش‌نمایش
    // عمومی هم رعایت شود؛ نصبی که مهاجرت را اجرا نکرده، با همان کوئری بدون
    // ستون ترتیب پاسخ می‌گیرد (بدون خطای ۵۰۰ روی میزبان اشتراکی).
    try {
        $stmt = getDB()->prepare(
            "SELECT post_id, image_path, alt_text FROM post_images
             WHERE post_id IN ($marks) ORDER BY post_id ASC, sort_order ASC, id ASC"
        );
        $stmt->execute(array_values($ids));
        foreach ($stmt->fetchAll() as $row) {
            $pid = (int)$row['post_id'];
            $cache[$pid][] = [
                'path' => (string)($row['image_path'] ?? ''),
                'alt'  => (string)($row['alt_text'] ?? ''),
            ];
        }
    } catch (Throwable) {
        try {
            $stmt = getDB()->prepare(
                "SELECT post_id, image_path, alt_text FROM post_images
                 WHERE post_id IN ($marks) ORDER BY post_id ASC, id ASC"
            );
            $stmt->execute(array_values($ids));
            foreach ($stmt->fetchAll() as $row) {
                $pid = (int)$row['post_id'];
                $cache[$pid][] = [
                    'path' => (string)($row['image_path'] ?? ''),
                    'alt'  => (string)($row['alt_text'] ?? ''),
                ];
            }
        } catch (Throwable) {
            // حافظهٔ خالیِ بارگذاری‌شده یعنی «تصویری نیست»؛ فهرست بی‌وقفه رندر می‌شود.
        }
    }
}

/** حافظهٔ تصاویر گالری هر مطلب در طول یک درخواست. */
function &jhd_post_images_cache(): array {
    static $cache = [];
    return $cache;
}

/** تصاویر قابل نمایش در پیش‌نمایش عمومی کارت، حداکثر ۵ تصویر. */
function jhd_card_image_set(array $post): array {
    $id = (int)($post['id'] ?? 0);
    $rows = [];
    if ($id > 0) {
        $cache =& jhd_post_images_cache();
        if (array_key_exists($id, $cache)) {
            $rows = $cache[$id];
        } else {
            try {
                $stmt = getDB()->prepare(
                    'SELECT image_path, alt_text FROM post_images WHERE post_id = ? ORDER BY sort_order ASC, id ASC'
                );
                $stmt->execute([$id]);
                $rows = array_map(static fn(array $row): array => [
                    'path' => (string)($row['image_path'] ?? ''),
                    'alt'  => (string)($row['alt_text'] ?? ''),
                ], $stmt->fetchAll());
                $cache[$id] = $rows;
            } catch (Throwable) {
                try {
                    $stmt = getDB()->prepare(
                        'SELECT image_path, alt_text FROM post_images WHERE post_id = ? ORDER BY id ASC'
                    );
                    $stmt->execute([$id]);
                    $rows = array_map(static fn(array $row): array => [
                        'path' => (string)($row['image_path'] ?? ''),
                        'alt'  => (string)($row['alt_text'] ?? ''),
                    ], $stmt->fetchAll());
                    $cache[$id] = $rows;
                } catch (Throwable) {
                    $rows = [];
                    $cache[$id] = [];
                }
            }
        }
    }

    $featured = trim((string)($post['featured_image'] ?? ''));
    if ($featured !== '' && function_exists('jhd_is_usable_media_path') && !jhd_is_usable_media_path($featured, 'image')) {
        $featured = '';
    }
    $hasFeatured = false;
    foreach ($rows as $row) {
        if ($featured !== '' && (string)($row['path'] ?? '') === $featured) {
            $hasFeatured = true;
            break;
        }
    }
    if ($featured !== '' && !$hasFeatured) {
        array_unshift($rows, ['path' => $featured, 'alt' => (string)($post['title'] ?? '')]);
    }

    $out = [];
    $seen = [];
    foreach ($rows as $row) {
        $path = trim((string)($row['path'] ?? ''));
        if ($path === '' || isset($seen[$path])) continue;
        if (function_exists('jhd_is_usable_media_path') && !jhd_is_usable_media_path($path, 'image')) continue;
        $seen[$path] = true;
        $out[] = ['path' => $path, 'alt' => (string)($row['alt'] ?? $post['title'] ?? '')];
    }

    /*
     * تصویر اصلی (posts.featured_image) همیشه اول می‌آید، حتی اگر sort_orderِ
     * گالری آن را در جای دیگری گذاشته باشد: همان تصویری که در کارت، og:image و
     * صفحهٔ مطلب «شاخص» شمرده می‌شود.
     */
    if ($featured !== '' && count($out) > 1) {
        foreach ($out as $index => $row) {
            if ($row['path'] === $featured && $index > 0) {
                array_unshift($out, array_splice($out, $index, 1)[0]);
                break;
            }
        }
    }
    return $out;
}

/** پیش‌نمایش چندتصویری کارت؛ کلید هر تصویر لایت‌باکس داخلی را باز می‌کند. */
function jhd_card_gallery(array $images, string $title, string $badge = '', bool $eager = false): string {
    if (count($images) < 2) return '';
    $GLOBALS['JHD_NEEDS_GALLERY'] = true;
    $uid = 'jhdcg-' . substr(bin2hex(random_bytes(5)), 0, 10);
    $count = count($images);
    $shown = array_slice($images, 0, 4);
    $extra = max(0, $count - count($shown));

    $cells = '';
    foreach ($shown as $index => $image) {
        $src = imgUrl((string)$image['path']);
        if ($src === '') continue;
        $overlay = ($extra > 0 && $index === count($shown) - 1)
            ? '<span class="jhd-card-gallery__more" aria-hidden="true"><strong>+' . jhd_persian_digits($extra) . '</strong><span>تصویر دیگر</span></span>'
            : '';
        /*
         * سلول‌ها پیوند به خودِ تصویرند، نه دکمهٔ بی‌عمل: بدون JavaScript هم
         * «مشاهدهٔ تصویر» کار می‌کند (باز شدن فایل اصلی) و درون کارت، که
         * `overflow: hidden` دارد، هیچ گرهٔ interactive تودرتو تولید نمی‌شود.
         */
        $cells .= '<a class="jhd-gallery__cell jhd-card-gallery__cell" href="' . sanitize($src) . '"'
            . ' data-jhd-lightbox-open data-index="' . $index . '"'
            . ' aria-label="نمایش تصویر ' . jhd_persian_digits($index + 1) . ' از ' . jhd_persian_digits($count) . '">'
            . '<img src="' . sanitize($src) . '" alt="' . sanitize((string)($image['alt'] ?? $title)) . '"'
            . ($eager ? ' loading="eager" fetchpriority="high"' : ' loading="lazy"')
            . ' decoding="async" width="800" height="500">'
            . $overlay . '</a>';
    }
    if ($cells === '') return '';

    $data = [];
    foreach ($images as $image) {
        $src = imgUrl((string)$image['path']);
        if ($src === '') continue;
        $data[] = ['src' => $src, 'alt' => (string)($image['alt'] ?? $title)];
    }

    $html = '<div class="jhd-card-media jhd-card-gallery jhd-card-gallery--' . count($shown) . '" data-jhd-gallery="' . $uid . '" aria-label="تصاویر ' . sanitize($title) . '">'
        . '<div class="jhd-card-gallery__grid">' . $cells . '</div>'
        . '<span class="jhd-card-gallery__count"><i class="bi bi-images" aria-hidden="true"></i>' . jhd_persian_digits($count) . ' تصویر</span>'
        . ($badge !== '' ? '<span class="jhd-card-badge">' . sanitize($badge) . '</span>' : '')
        . '<div class="jhd-lightbox" data-jhd-lightbox="' . $uid . '" role="dialog" aria-modal="true" aria-label="' . sanitize($title) . '" tabindex="-1" hidden>'
        . '<div class="jhd-lightbox__backdrop" data-jhd-lightbox-close></div>'
        . '<div class="jhd-lightbox__frame">'
        . '<div class="jhd-lightbox__top"><span class="jhd-lightbox__counter" data-jhd-lightbox-counter></span><div class="jhd-lightbox__tools">'
        . '<a class="jhd-lightbox__tool" data-jhd-lightbox-download href="' . sanitize($data[0]['src']) . '" download title="دانلود تصویر"><i class="bi bi-download" aria-hidden="true"></i></a>'
        . '<button type="button" class="jhd-lightbox__tool" data-jhd-lightbox-close title="بستن" aria-label="بستن"><i class="bi bi-x-lg" aria-hidden="true"></i></button>'
        . '</div></div>'
        . '<button type="button" class="jhd-lightbox__nav jhd-lightbox__nav--prev" data-jhd-lightbox-prev title="تصویر قبلی" aria-label="تصویر قبلی"><i class="bi bi-chevron-right" aria-hidden="true"></i></button>'
        . '<figure class="jhd-lightbox__figure"><img data-jhd-lightbox-image src="" alt=""><figcaption data-jhd-lightbox-caption></figcaption></figure>'
        . '<button type="button" class="jhd-lightbox__nav jhd-lightbox__nav--next" data-jhd-lightbox-next title="تصویر بعدی" aria-label="تصویر بعدی"><i class="bi bi-chevron-left" aria-hidden="true"></i></button>'
        . '<div class="jhd-lightbox__thumbs" data-jhd-lightbox-thumbs></div>'
        . '</div></div></div>'
        . '<script type="application/json" data-jhd-lightbox-data="' . $uid . '">'
        . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP)
        . '</script>';
    return $html;
}

function jhd_card_topics(array $post, int $limit = 2): array {
    $id = (int)($post['id'] ?? 0);
    if ($id < 1) return [];
    $cache =& jhd_post_topics_cache();
    if (!array_key_exists($id, $cache)) {
        try {
            $cache[$id] = getTopicsForPost($id);
        } catch (Throwable) {
            $cache[$id] = [];
        }
    }
    return array_slice($cache[$id], 0, $limit);
}

/** برچسب‌های موضوع به‌شکل چیپ کوچک. */
function jhd_topic_chips(array $topics): string {
    $html = '';
    foreach ($topics as $tp) {
        if (!is_array($tp) || empty($tp['name'])) continue;
        $html .= '<a class="jhd-chip" href="' . sanitize(topicUrl($tp)) . '">' . sanitize((string)$tp['name']) . '</a>';
    }
    return $html;
}

/**
 * قاب رسانهٔ کارت — همیشه با نسبت استاندارد.
 * تصویر با object-fit پوشش داده می‌شود تا هیچ‌گاه کشیده یا خراب نشود؛ جلد
 * کتاب با گونهٔ «contain» و پس‌زمینهٔ محو نمایش داده می‌شود تا کامل دیده شود.
 */
function jhd_card_media(array $card, array $opts = []): string {
    if (!empty($opts['hide_media'])) return '';
    $href    = (string)($card['url'] ?? '');
    $title   = (string)($card['title'] ?? '');
    $image   = trim((string)($card['image'] ?? ''));
    $alt     = (string)($card['image_alt'] ?? $title);
    $type    = (string)($card['type'] ?? 'post');
    $badge   = (string)($card['badge'] ?? '');
    $fit     = (string)($opts['media'] ?? $card['media_fit'] ?? 'cover');
    $eager   = !empty($opts['eager']);
    $ratio   = (string)($opts['ratio'] ?? '');
    $icon    = (string)($card['icon'] ?? jhd_type_icon($type));
    $gallery = (array)($card['gallery'] ?? []);
    $resolved = is_array($card['resolved_media'] ?? null) ? $card['resolved_media'] : null;
    $resolvedKind = (string)($resolved['kind'] ?? ($card['featured_media_kind'] ?? ''));

    $classes = ['jhd-card-media'];
    if ($ratio !== '') $classes[] = 'jhd-card-media--' . $ratio;
    if ($fit === 'contain') $classes[] = 'jhd-card-media--contain';

    // Archive cards navigate to the content; galleries belong only inside it.
    if ($image === '' && $resolvedKind !== 'video' && $resolvedKind !== 'audio' && $resolvedKind !== 'document' && $resolvedKind !== 'none' && !empty($gallery[0]['path'])) {
        $image = (string)$gallery[0]['path'];
    }

    $src = $image !== '' ? imgUrl($image) : '';
    $inner = '';
    if ($resolvedKind === 'video' && !empty($resolved['url'])) {
        $classes[] = 'jhd-card-media--video';
        $posterAttr = !empty($resolved['poster']) ? ' poster="' . sanitize((string)$resolved['poster']) . '"' : '';
        $inner .= '<video class="jhd-card-media__video" preload="metadata" muted playsinline' . $posterAttr
            . ' onerror="var m=this.closest(\'.jhd-card-media\');if(m)m.classList.add(\'jhd-card-media--video-fallback\');this.remove();">'
            . '<source src="' . sanitize((string)$resolved['url']) . '" type="video/mp4">'
            . '</video>'
            . '<span class="jhd-card-media__plate jhd-card-media__video-plate" aria-hidden="true">'
            . '<i class="bi bi-camera-video"></i>'
            . '<span class="jhd-card-media__kind-label">ویدیو</span>'
            . '</span>';
        $card['play'] = true;
    } elseif ($resolvedKind === 'audio' && !empty($resolved['url'])) {
        $classes[] = 'jhd-card-media--audio';
        $inner .= '<span class="jhd-card-media__plate jhd-card-media__audio-plate" aria-hidden="true">'
            . '<i class="bi bi-headphones"></i>'
            . '<span class="jhd-card-media__kind-label">فایل صوتی</span>'
            . '</span>';
        $card['play'] = true;
    } elseif ($resolvedKind === 'document' && !empty($resolved['url'])) {
        $classes[] = 'jhd-card-media--document';
        $docTypeLabel = (string)($resolved['doc_type'] ?? 'PDF');
        $docIcon = $docTypeLabel === 'Word' ? 'bi-file-earmark-word' : 'bi-file-earmark-pdf';
        $inner .= '<span class="jhd-card-media__plate jhd-card-media__doc-plate" aria-hidden="true">'
            . '<i class="bi ' . $docIcon . '"></i>'
            . '<span class="jhd-card-media__kind-label">سند ' . sanitize($docTypeLabel) . '</span>'
            . '</span>';
    } elseif ($src !== '' && $resolvedKind !== 'none') {
        if ($fit === 'contain') {
            $inner .= '<span class="jhd-card-media__bg" style="background-image:url(\'' . sanitize($src) . '\')" aria-hidden="true"></span>';
        }
        $inner .= '<img src="' . sanitize($src) . '" alt="' . sanitize($alt) . '"'
            . ($eager ? ' loading="eager" fetchpriority="high"' : ' loading="lazy"')
            . ' decoding="async" width="800" height="500"'
            . ' onerror="var m=this.closest(\'.jhd-card-media\');if(m){m.classList.add(\'jhd-card-media--empty\');var b=m.querySelector(\'.jhd-card-media__bg\');if(b)b.remove();}var p=document.createElement(\'span\');p.className=\'jhd-card-media__plate\';p.setAttribute(\'aria-hidden\',\'true\');p.innerHTML=\'<i class=&quot;bi ' . sanitize($icon) . '&quot;></i><span class=&quot;jhd-card-media__mark&quot;>۞</span>\';this.replaceWith(p);">';
    } else {
        $classes[] = 'jhd-card-media--empty';
        $inner .= '<span class="jhd-card-media__plate" aria-hidden="true">'
            . '<i class="bi ' . sanitize($icon) . '"></i>'
            . '<span class="jhd-card-media__mark">۞</span>'
            . '</span>';
    }
    if ($badge !== '') $inner .= '<span class="jhd-card-badge">' . sanitize($badge) . '</span>';
    if (!empty($card['duration'])) $inner .= '<span class="jhd-media-duration">' . sanitize((string)$card['duration']) . '</span>';

    $flags = '';
    if (!empty($card['has_video'])) $flags .= '<span class="jhd-card-flag" title="دارای ویدیو"><i class="bi bi-play-fill" aria-hidden="true"></i></span>';
    if (!empty($card['has_audio'])) $flags .= '<span class="jhd-card-flag" title="دارای صوت"><i class="bi bi-soundwave" aria-hidden="true"></i></span>';
    if (!empty($card['has_pdf']))   $flags .= '<span class="jhd-card-flag" title="دارای PDF"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i></span>';
    if ($flags !== '') $inner .= '<span class="jhd-card-flags">' . $flags . '</span>';
    if (!empty($card['play'])) $inner .= '<span class="jhd-media-play"><span><i class="bi bi-play-fill" aria-hidden="true"></i></span></span>';

    if ($href === '') return '<span class="' . implode(' ', $classes) . '">' . $inner . '</span>';
    return '<a class="' . implode(' ', $classes) . '" href="' . sanitize($href) . '" aria-label="' . sanitize($title) . '" tabindex="-1">' . $inner . '</a>';
}

/** خط متادیتای کارت (چیپ‌ها، نشانه‌ها و تاریخ) — یک الگو برای همهٔ انواع. */
function jhd_card_meta_line(array $card): string {
    $chips = trim((string)($card['chips'] ?? ''));
    $info = '';

    foreach ((array)($card['meta'] ?? []) as $meta) {
        if (is_string($meta)) {
            $text = trim($meta);
            if ($text !== '') $info .= '<span>' . sanitize($text) . '</span>';
            continue;
        }
        $text = trim((string)($meta['text'] ?? ''));
        if ($text === '') continue;
        $icon = (string)($meta['icon'] ?? '');
        $info .= '<span>' . ($icon !== '' ? '<i class="bi ' . sanitize($icon) . '" aria-hidden="true"></i>' : '') . sanitize($text) . '</span>';
    }

    $date = trim((string)($card['date_label'] ?? ''));
    if ($date !== '') {
        $info .= '<time' . (!empty($card['date_raw']) ? ' datetime="' . sanitize((string)$card['date_raw']) . '"' : '')
            . '><i class="bi bi-calendar3" aria-hidden="true"></i>' . sanitize($date) . '</time>';
    }

    if ($chips === '' && $info === '') return '';
    $html = '<div class="jhd-card-meta">';
    if ($chips !== '') $html .= '<div class="jhd-card-topics">' . $chips . '</div>';
    if ($info !== '') $html .= '<div class="jhd-card-info">' . $info . '</div>';
    return $html . '</div>';
}

/**
 * کارت واحد Design System.
 *
 * $card: url, title, summary, image, image_alt, badge, type, icon, chips,
 *        meta[], date_label, date_raw, author, author_icon, cta, duration,
 *        has_video/has_audio/has_pdf, play, media_fit, index, foot_extra
 * $opts: variant (default|featured|compact|video), col, eager, ratio, media, class, hide_media, hide_summary
 */
function jhd_card(array $card, array $opts = []): string {
    if (!empty($opts['minimal_title'])) {
        $link = '<a href="' . sanitize((string)($card['url'] ?? '')) . '">' . sanitize((string)($card['title'] ?? '')) . '</a>';
        return '<div class="col-12"><article class="jhd-home-minimal">' . $link . '</article></div>';
    }
    $variant = !empty($opts['featured']) ? 'featured' : (!empty($opts['row']) ? 'row' : (string)($opts['variant'] ?? 'default'));
    $type    = (string)($card['type'] ?? 'post');
    $href    = (string)($card['url'] ?? '');
    $title   = (string)($card['title'] ?? '');
    $summary = !empty($opts['hide_summary']) ? '' : trim((string)($card['summary'] ?? ''));
    $cta     = (string)($card['cta'] ?? 'ادامه مطلب');
    $author  = trim((string)($card['author'] ?? ''));
    $authorIcon = (string)($card['author_icon'] ?? 'bi-person');
    $index   = isset($card['index']) ? (int)$card['index'] : null;
    $resolvedKind = (string)($card['featured_media_kind'] ?? ($card['resolved_media']['kind'] ?? ''));

    $classes = ['jhd-card', 'jhd-card--' . jhd_type_class($type)];
    if ($variant === 'featured') $classes[] = 'jhd-card--featured';
    if ($variant === 'compact')  $classes[] = 'jhd-card--compact';
    if ($variant === 'row')      $classes[] = 'jhd-card--row';
    if ($variant === 'video')    $classes[] = 'jhd-card--video';
    if (!empty($opts['hide_media'])) {
        $classes[] = 'jhd-card--noimage';
        $classes[] = 'jhd-card--nomedia';
    } elseif (trim((string)($card['image'] ?? '')) === '' && !in_array($resolvedKind, ['video', 'audio', 'document'], true)) {
        $classes[] = 'jhd-card--noimage';
    }
    if (!empty($opts['class'])) $classes[] = (string)$opts['class'];

    $mediaOpts = $opts;
    if (($variant === 'featured' || $variant === 'video') && empty($opts['ratio'])) $mediaOpts['ratio'] = 'wide';
    if ($variant === 'compact' && empty($opts['ratio'])) $mediaOpts['ratio'] = 'thumb';

    $body  = jhd_card_meta_line($card);
    $body .= '<h3 class="jhd-card-title">'
        . ($href !== '' ? '<a class="stretched-link" href="' . sanitize($href) . '">' . sanitize($title) . '</a>' : sanitize($title))
        . '</h3>';
    if ($summary !== '' && $variant !== 'compact') {
        $body .= '<p class="jhd-card-summary">' . sanitize($summary) . '</p>';
    }
    if (!empty($card['body_extra'])) $body .= (string)$card['body_extra'];

    $footLeft = $author !== ''
        ? '<span class="jhd-card-author"><i class="bi ' . sanitize($authorIcon) . '" aria-hidden="true"></i>' . sanitize($author) . '</span>'
        : (!empty($card['foot_extra']) ? (string)$card['foot_extra'] : '<span></span>');
    $footRight = $href !== ''
        ? '<a class="btn-read-more" href="' . sanitize($href) . '">' . sanitize($cta) . ' <i class="bi bi-arrow-left" aria-hidden="true"></i></a>'
        : '';
    $body .= '<div class="jhd-card-foot">' . $footLeft . $footRight . '</div>';

    $mediaAttr = $resolvedKind !== '' ? ' data-featured-media="' . sanitize($resolvedKind) . '"' : '';
    $article = '<article class="' . implode(' ', $classes) . '"' . $mediaAttr . '>'
        . jhd_card_media($card, $mediaOpts)
        . '<div class="jhd-card-body">' . $body . '</div>'
        . ($index !== null ? '<span class="jhd-card-index" aria-hidden="true">' . str_pad((string)$index, 2, '0', STR_PAD_LEFT) . '</span>' : '')
        . '</article>';

    $col = array_key_exists('col', $opts) ? (string)$opts['col'] : JHD_CARD_COL;
    return $col === '' ? $article : '<div class="' . $col . '">' . $article . '</div>';
}

/** باز/بسته کردن گرید استاندارد کارت‌ها (یک فاصله و یک ریتم در کل سایت). */
function jhd_grid_open(string $extra = ''): string {
    return '<div class="row g-3 jhd-card-grid' . ($extra !== '' ? ' ' . $extra : '') . '">';
}
function jhd_grid_close(): string { return '</div>'; }

/** رندر یک فهرست کامل با کارت استاندارد. */
function jhd_card_list(array $items, callable $mapper, array $opts = []): string {
    if (!$items) return '';
    $html = jhd_grid_open((string)($opts['grid_class'] ?? ''));
    foreach ($items as $i => $item) {
        $html .= $mapper($item, $i);
    }
    return $html . jhd_grid_close();
}

/* ══════════════════════════════════════════════════════════════════════════
 * ۲) سازگاری کامل با API قبلی — همهٔ توابع قدیمی روی همان کارت واحد
 * ══════════════════════════════════════════════════════════════════════════ */

/**
 * کارت محتوایی استاندارد (خبر/مقاله/گزارش/پژوهش/اطلاعیه/پرسش‌وپاسخ/…).
 * opts: featured, compact, col, cta, excerpt, topics, url, badge, index, eager
 */
function renderPostCard(array $post, array $opts = []): string {
    $type = (string)($opts['type'] ?? ($post['post_type'] ?? 'post'));
    $variant = !empty($opts['featured']) ? 'featured' : (!empty($opts['compact']) ? 'compact' : (!empty($opts['row']) ? 'row' : (string)($opts['variant'] ?? 'default')));
    $rawDate = (string)($post['published_at'] ?? $post['created_at'] ?? '');
    $topics = []; // Public topic chips are retired; taxonomy data remains stored.
    $showMedia = !array_key_exists('show_media', $opts) || !empty($opts['show_media']);
    $showExcerpt = !array_key_exists('show_excerpt', $opts) || !empty($opts['show_excerpt']);
    $showDate = !array_key_exists('show_date', $opts) || !empty($opts['show_date']);
    $showMeta = !array_key_exists('show_meta', $opts) || !empty($opts['show_meta']);
    $topics = !empty($opts['show_topics']) ? jhd_card_topics($post, 3) : [];
    $author = $showMeta ? (trim((string)($post['author_name'] ?? '')) ?: trim((string)($post['speaker'] ?? ''))) : '';

    $meta = [];
    if ($showMeta) {
        $location = trim((string)($post['location'] ?? ''));
        if ($location !== '') $meta[] = ['icon' => 'bi-geo-alt', 'text' => $location];
        $eventTime = trim((string)($post['event_time'] ?? ''));
        if ($eventTime !== '') $meta[] = ['icon' => 'bi-clock', 'text' => $eventTime];
        $field = trim((string)($post['research_field'] ?? ''));
        if ($field !== '') $meta[] = ['icon' => 'bi-journal-check', 'text' => $field];
        foreach ((array)($opts['meta'] ?? []) as $extraMeta) {
            if (is_array($extraMeta) && !empty($extraMeta['text'])) $meta[] = $extraMeta;
        }
    }

    $resolved = function_exists('jhd_resolve_featured_media')
        ? jhd_resolve_featured_media($post, 'post')
        : ['kind' => !empty($post['featured_image']) ? 'image' : 'none', 'url' => !empty($post['featured_image']) ? imgUrl((string)$post['featured_image']) : '', 'path' => (string)($post['featured_image'] ?? ''), 'poster' => '', 'doc_type' => '', 'has_image' => !empty($post['featured_image']), 'has_video' => !empty($post['featured_video']), 'has_audio' => false, 'has_document' => false, 'pref_mode' => 'auto'];
    if ($variant === 'video' && $resolved['has_video'] && $resolved['kind'] !== 'none') {
        $vidCandidates = function_exists('getPostFeaturedVideos') ? getPostFeaturedVideos((int)($post['id'] ?? 0)) : [];
        $vPath = trim((string)($post['featured_video'] ?? ($vidCandidates[0]['file_path'] ?? '')));
        if ($vPath === '' && function_exists('getMediaFor') && !empty($post['id'])) {
            $mVideos = getMediaFor('post', (int)$post['id'], 'video');
            $vPath = trim((string)($mVideos[0]['file_path'] ?? ''));
        }
        if ($vPath !== '') {
            $resolved['kind'] = 'video';
            $resolved['path'] = $vPath;
            $resolved['url'] = imgUrl($vPath);
        }
    }

    $summaryText = $showExcerpt
        ? excerpt((string)($post['summary'] ?? $post['content'] ?? ''), (int)($opts['excerpt'] ?? ($variant === 'featured' ? 170 : 118)))
        : '';

    $card = [
        'type'                => $type,
        'url'                 => $opts['url'] ?? postUrl($post),
        'title'               => (string)($post['title'] ?? ''),
        'summary'             => $summaryText,
        'image'               => $resolved['kind'] === 'image' ? (string)$resolved['path'] : '',
        'image_alt'           => (string)($post['featured_image_alt'] ?? $post['title'] ?? ''),
        'badge'               => (string)($opts['badge'] ?? postTypeLabel($type)),
        'chips'               => $showMeta ? jhd_topic_chips($topics) : '',
        'meta'                => $meta,
        'date_label'          => $showDate ? persianDate($rawDate) : '',
        'date_raw'            => $showDate ? $rawDate : '',
        'author'              => $author,
        'author_icon'         => !empty($post['speaker']) ? 'bi-mic' : 'bi-person',
        'cta'                 => (string)($opts['cta'] ?? 'ادامه مطلب'),
        'has_video'           => $resolved['has_video'] || !empty($post['featured_video']) || !empty($post['has_video']) || !empty($opts['has_video']),
        'has_audio'           => $resolved['has_audio'] || !empty($post['has_audio']) || !empty($opts['has_audio']),
        'has_pdf'             => $resolved['has_document'] || !empty($post['pdf_file']) || !empty($opts['has_pdf']),
        'gallery'             => ($resolved['kind'] === 'image' && empty($post['featured_image'])) ? jhd_card_image_set($post) : [],
        'resolved_media'      => $resolved,
        'featured_media_kind' => $resolved['kind'],
    ];
    if (isset($opts['index'])) $card['index'] = (int)$opts['index'];

    return jhd_card($card, [
        'minimal_title' => !empty($opts['minimal_title']),
        'variant'       => $variant,
        'col'           => array_key_exists('col', $opts) ? (string)$opts['col'] : ($variant === 'featured' ? 'col-12' : JHD_CARD_COL),
        'eager'         => !empty($opts['eager']),
        'no_gallery'    => !empty($opts['no_gallery']),
        'hide_media'    => !$showMedia || !empty($opts['hide_media']),
        'hide_summary'  => !$showExcerpt || !empty($opts['hide_summary']),
        'class'         => (string)($opts['class'] ?? ''),
    ]);
}

/** Shared archive rhythm: one lead on page one, then small image/text rows or configured display mode.
 * Input order is preserved so category/search/sort and pagination stay truthful.
 */
function jhd_post_archive(array $posts, array $opts = []): string {
    if (!$posts) return '';
    $mode = (string)($opts['mode'] ?? 'rows');
    $showMedia = !array_key_exists('show_media', $opts) || !empty($opts['show_media']);
    $showExcerpt = !array_key_exists('show_excerpt', $opts) || !empty($opts['show_excerpt']);
    $showDate = !array_key_exists('show_date', $opts) || !empty($opts['show_date']);
    $showMeta = !array_key_exists('show_meta', $opts) || !empty($opts['show_meta']);
    $showTopics = !empty($opts['show_topics']);

    if (!in_array($mode, ['auto', 'rows'], true)) {
        jhd_preload_post_topics($posts);
        return '<div class="jhd-post-archive" data-display-mode="' . sanitize($mode) . '">'
            . jhd_render_section_items($posts, 'post', $mode, [
                'show_media'   => $showMedia,
                'show_excerpt' => $showExcerpt,
                'show_date'    => $showDate,
                'show_meta'    => $showMeta,
                'show_topics'  => $showTopics,
                'cta'          => (string)($opts['cta'] ?? 'ادامه مطلب'),
            ])
            . '</div>';
    }

    $html = '<div class="jhd-post-archive" data-display-mode="rows">';
    if ((int)($opts['page'] ?? 1) === 1 && trim((string)($opts['search'] ?? '')) === '') {
        $resolvedLead = function_exists('jhd_resolve_featured_media') ? jhd_resolve_featured_media($posts[0], 'post') : ['kind' => 'none'];
        $html .= jhd_lead_story($posts[0], [
            'eyebrow'      => jhd_listing_lead_eyebrow((string)($opts['sort'] ?? 'newest'), 'مطلب'),
            'class'        => (!$showMedia || $resolvedLead['kind'] === 'none') ? 'jhd-lead--text-only' : '',
            'hide_media'   => !$showMedia,
            'show_excerpt' => $showExcerpt,
            'show_date'    => $showDate,
            'show_meta'    => $showMeta,
        ]);
        $posts = array_slice($posts, 1);
    }
    if ($posts) {
        jhd_preload_post_topics($posts);
        $html .= jhd_grid_open('jhd-archive-rows');
        foreach ($posts as $post) {
            $rowType = (string)($post['post_type'] ?? '');
            $html .= in_array($rowType, ['article', 'research'], true)
                ? renderEditorialRow($post, [
                    'excerpt'      => 130,
                    'cta'          => (string)($opts['cta'] ?? 'ادامه مطلب'),
                    'show_media'   => $showMedia,
                    'show_excerpt' => $showExcerpt,
                    'show_date'    => $showDate,
                    'show_meta'    => $showMeta,
                    'show_topics'  => $showTopics,
                ])
                : renderPostCard($post, [
                    'row'          => true,
                    'col'          => 'col-12',
                    'excerpt'      => 130,
                    'cta'          => (string)($opts['cta'] ?? 'ادامه مطلب'),
                    'show_media'   => $showMedia,
                    'show_excerpt' => $showExcerpt,
                    'show_date'    => $showDate,
                    'show_meta'    => $showMeta,
                    'show_topics'  => $showTopics,
                ]);
        }
        $html .= jhd_grid_close();
    }
    return $html . '</div>';
}

/**
 * آیتم فشردهٔ کناری — همان کارت با گونهٔ compact، بنابراین رنگ، تایپوگرافی،
 * دکمه و نسبت تصویر دقیقاً با بقیهٔ سایت یکی است.
 */
function renderMiniItem(array $post, array $opts = []): string {
    $opts['compact'] = true;
    $opts['excerpt'] = $opts['excerpt'] ?? 0;
    $opts['cta'] = $opts['cta'] ?? 'مشاهده';
    if (!array_key_exists('col', $opts)) $opts['col'] = '';
    return renderPostCard($post, $opts);
}

/**
 * Full-width article/research archive card. The homepage deliberately uses
 * jhd_news_list() instead; archive media must not leak into that text list.
 */
function renderEditorialRow(array $post, array $opts = []): string {
    $href = (string)($opts['url'] ?? postUrl($post));
    $title = (string)($post['title'] ?? '');
    $showMedia = !array_key_exists('show_media', $opts) || !empty($opts['show_media']);
    $showExcerpt = !array_key_exists('show_excerpt', $opts) || !empty($opts['show_excerpt']);
    $showDate = !array_key_exists('show_date', $opts) || !empty($opts['show_date']);
    $showMeta = !array_key_exists('show_meta', $opts) || !empty($opts['show_meta']);
    $summaryText = trim((string)($post['summary'] ?? '')) ?: (string)($post['content'] ?? '');
    $summary = $showExcerpt ? excerpt($summaryText, (int)($opts['excerpt'] ?? 220)) : '';
    $rawDate = (string)($post['published_at'] ?? $post['created_at'] ?? '');
    $type = (string)($post['post_type'] ?? 'article');
    $badge = (string)($opts['badge'] ?? postTypeLabel($type));
    $images = $showMedia ? jhd_card_image_set($post) : [];
    $image = $images[0] ?? null;
    $src = ($image && (!function_exists('jhd_is_usable_media_path') || jhd_is_usable_media_path((string)$image['path'], 'image')))
        ? imgUrl((string)$image['path'])
        : '';
    $author = $showMeta ? trim((string)($post['author_name'] ?? '')) : '';
    $topics = (!empty($opts['show_topics']) && $showMeta) ? jhd_card_topics($post, 3) : [];
    $meta = jhd_card_meta_line([
        'chips'      => jhd_topic_chips($topics),
        'date_label' => ($showDate && $rawDate !== '') ? persianDate($rawDate) : '',
        'date_raw'   => $showDate ? $rawDate : '',
    ]);

    $thumb = $src !== ''
        ? '<a class="jhd-editorial-thumb" href="' . sanitize($href) . '" tabindex="-1" aria-label="' . sanitize($title) . '">'
            . '<img src="' . sanitize($src) . '" alt="' . sanitize((string)($image['alt'] ?: $title)) . '"'
            . ' loading="' . (!empty($opts['eager']) ? 'eager' : 'lazy') . '" decoding="async" width="640" height="360"></a>'
        : '';
    $cta = (string)($opts['cta'] ?? 'مطالعه مقاله');
    $body = '<div class="jhd-editorial-main">'
        . '<div class="jhd-editorial-meta"><span class="jhd-editorial-badge">' . sanitize($badge) . '</span>' . $meta . '</div>'
        . '<h3 class="jhd-editorial-title"><a href="' . sanitize($href) . '">' . sanitize($title) . '</a></h3>'
        . ($summary !== '' ? '<p class="jhd-card-summary">' . sanitize($summary) . '</p>' : '')
        . '<div class="jhd-editorial-foot">'
        . ($author !== '' ? '<span class="jhd-card-author"><i class="bi bi-person" aria-hidden="true"></i>' . sanitize($author) . '</span>' : '')
        . '<a class="jhd-editorial-cta" href="' . sanitize($href) . '">' . sanitize($cta) . ' <i class="bi bi-arrow-left" aria-hidden="true"></i></a>'
        . '</div></div>';

    return '<div class="col-12"><article class="jhd-editorial-row' . ($thumb === '' ? ' jhd-editorial-row--noimage' : '') . '">'
        . $thumb . $body . '</article></div>';
}

/** رویداد/برنامه/اطلاعیه — همان کارت، با جعبهٔ تاریخ در متادیتا. */
function renderEventRow(array $post, array $opts = []): string {
    $rawDate = (string)($post['published_at'] ?? $post['created_at'] ?? '');
    $parts = persianDateParts($rawDate);
    $opts['cta'] = $opts['cta'] ?? 'جزییات رویداد';
    $opts['badge'] = $opts['badge'] ?? postTypeLabel((string)($post['post_type'] ?? 'program'));
    $html = renderPostCard($post, $opts);
    if (!$parts) return $html;
    // جعبهٔ تاریخ روی قاب تصویرِ همان کارت می‌نشیند (بدون طرح جداگانه).
    $box = '<span class="jhd-event-date"><strong>' . $parts['day'] . '</strong><span>' . sanitize($parts['month']) . '</span></span>';
    return preg_replace('~(<div class="jhd-card-body">)~', $box . '$1', $html, 1) ?? $html;
}

/** کاشی کتاب — همان کارت با قاب «contain» تا جلد کامل و بدون کشیدگی دیده شود. */
function renderBookCard(array $book, array $opts = []): string {
    $showMedia = !array_key_exists('show_media', $opts) || !empty($opts['show_media']);
    $showExcerpt = !array_key_exists('show_excerpt', $opts) || !empty($opts['show_excerpt']);
    $showMeta = !array_key_exists('show_meta', $opts) || !empty($opts['show_meta']);
    $meta = [];
    if ($showMeta) {
        if (!empty($book['publish_year'])) $meta[] = ['icon' => 'bi-calendar3', 'text' => 'سال ' . (string)$book['publish_year']];
        if (!empty($book['pages'])) $meta[] = ['icon' => 'bi-file-earmark-text', 'text' => number_format((int)$book['pages']) . ' صفحه'];
        $fileType = strtoupper(trim((string)($book['file_type'] ?? '')));
        if ($fileType !== '') $meta[] = ['icon' => 'bi-filetype-pdf', 'text' => $fileType];
    }

    $resolved = function_exists('jhd_resolve_featured_media')
        ? jhd_resolve_featured_media($book, 'book')
        : ['kind' => !empty($book['cover_image']) ? 'image' : 'none', 'url' => !empty($book['cover_image']) ? imgUrl((string)$book['cover_image']) : '', 'path' => (string)($book['cover_image'] ?? ''), 'poster' => '', 'doc_type' => '', 'has_image' => !empty($book['cover_image']), 'has_video' => false, 'has_audio' => false, 'has_document' => !empty($book['pdf_file']) || !empty($book['word_file']), 'pref_mode' => 'auto'];

    $card = [
        'type'                => 'book',
        'url'                 => bookUrl($book),
        'title'               => (string)($book['title'] ?? ''),
        'summary'             => $showExcerpt ? excerpt((string)($book['description'] ?? ''), (int)($opts['excerpt'] ?? 96)) : '',
        'image'               => $resolved['kind'] === 'image' ? (string)$resolved['path'] : '',
        'image_alt'           => 'جلد ' . (string)($book['title'] ?? ''),
        'badge'               => 'کتاب',
        'meta'                => $meta,
        'author'              => $showMeta ? trim((string)($book['author'] ?? '')) : '',
        'author_icon'         => 'bi-pen',
        'cta'                 => (string)($opts['cta'] ?? 'مشاهده کتاب'),
        'media_fit'           => 'contain',
        'has_pdf'             => $resolved['has_document'] || !empty($book['pdf_file']) || !empty($book['file_path']),
        'resolved_media'      => $resolved,
        'featured_media_kind' => $resolved['kind'],
    ];
    return jhd_card($card, [
        'minimal_title' => !empty($opts['minimal_title']), 'row' => !empty($opts['row']), 'featured' => !empty($opts['featured']),
        'variant'       => !empty($opts['compact']) ? 'compact' : (string)($opts['variant'] ?? 'default'),
        'col'           => array_key_exists('col', $opts) ? (string)$opts['col'] : JHD_CARD_COL,
        'media'         => 'contain',
        'eager'         => !empty($opts['eager']),
        'hide_media'    => !$showMedia || !empty($opts['hide_media']),
        'hide_summary'  => !$showExcerpt || !empty($opts['hide_summary']),
        'class'         => (string)($opts['class'] ?? ''),
    ]);
}

/** کارت درس — همان کارت استاندارد. */
function renderLessonCard(array $lesson, array $opts = []): string {
    $showMedia = !array_key_exists('show_media', $opts) || !empty($opts['show_media']);
    $showExcerpt = !array_key_exists('show_excerpt', $opts) || !empty($opts['show_excerpt']);
    $showMeta = !array_key_exists('show_meta', $opts) || !empty($opts['show_meta']);
    $lessonNo = (int)($lesson['lesson_number'] ?? 0);
    $collection = trim((string)($lesson['collection_title'] ?? $lesson['subject'] ?? ''));
    $meta = [];
    if ($showMeta) {
        if ($collection !== '') $meta[] = ['icon' => 'bi-collection', 'text' => $collection];
        $level = trim((string)($lesson['level'] ?? ''));
        if ($level !== '') $meta[] = ['icon' => 'bi-bar-chart', 'text' => $level];
        $sessions = (int)($lesson['session_count'] ?? 0);
        if ($sessions > 0) $meta[] = ['icon' => 'bi-list-ol', 'text' => number_format($sessions) . ' جلسه'];
    }

    $resolved = function_exists('jhd_resolve_featured_media')
        ? jhd_resolve_featured_media($lesson, 'lesson')
        : ['kind' => !empty($lesson['featured_image']) ? 'image' : 'none', 'url' => !empty($lesson['featured_image']) ? imgUrl((string)$lesson['featured_image']) : '', 'path' => (string)($lesson['featured_image'] ?? ''), 'poster' => '', 'doc_type' => '', 'has_image' => !empty($lesson['featured_image']), 'has_video' => !empty($lesson['video_file']), 'has_audio' => !empty($lesson['audio_file']), 'has_document' => !empty($lesson['pdf_file']), 'pref_mode' => 'auto'];

    $card = [
        'type'                => 'lesson',
        'url'                 => $opts['url'] ?? lessonUrl($lesson),
        'title'               => (string)($lesson['title'] ?? ''),
        'summary'             => $showExcerpt ? excerpt((string)($lesson['summary'] ?? $lesson['content'] ?? ''), (int)($opts['excerpt'] ?? 96)) : '',
        'image'               => $resolved['kind'] === 'image' ? (string)$resolved['path'] : '',
        'badge'               => $lessonNo > 0 ? 'جلسه ' . number_format($lessonNo) : 'درس',
        'meta'                => $meta,
        'author'              => ($showMeta && trim((string)($lesson['teacher'] ?? '')) !== '') ? 'استاد: ' . trim((string)$lesson['teacher']) : '',
        'author_icon'         => 'bi-person-video3',
        'cta'                 => (string)($opts['cta'] ?? 'مشاهده درس'),
        'has_audio'           => $resolved['has_audio'] || !empty($lesson['has_audio']) || !empty($lesson['audio_file']) || !empty($lesson['audio_path']),
        'has_video'           => $resolved['has_video'] || !empty($lesson['has_video']) || !empty($lesson['video_file']) || !empty($lesson['video_path']),
        'has_pdf'             => $resolved['has_document'] || !empty($lesson['pdf_file']) || !empty($lesson['pdf_path']) || !empty($lesson['attachment']),
        'resolved_media'      => $resolved,
        'featured_media_kind' => $resolved['kind'],
    ];
    return jhd_card($card, [
        'minimal_title' => !empty($opts['minimal_title']), 'row' => !empty($opts['row']), 'featured' => !empty($opts['featured']),
        'variant'       => !empty($opts['compact']) ? 'compact' : (string)($opts['variant'] ?? 'default'),
        'col'           => array_key_exists('col', $opts) ? (string)$opts['col'] : 'col-12 col-sm-6 col-lg-3',
        'class'         => trim((string)($opts['class'] ?? '')),
        'eager'         => !empty($opts['eager']),
        'hide_media'    => !$showMedia || !empty($opts['hide_media']),
        'hide_summary'  => !$showExcerpt || !empty($opts['hide_summary']),
    ]);
}

/** ردیف درس داخل گروه دوره — همان کارت (گونهٔ فشرده در گرید یکسان). */
function renderLessonRow(array $lesson, array $opts = []): string {
    return renderLessonCard($lesson, $opts);
}

/** کاشی موضوع (اطلس) — همان کارت با نشان موضوع و شمارش محتوا. */
function renderTopicCard(array $topic, array $opts = []): string {
    $showMedia = !array_key_exists('show_media', $opts) || !empty($opts['show_media']);
    $showExcerpt = !array_key_exists('show_excerpt', $opts) || !empty($opts['show_excerpt']);
    $showCounts = !array_key_exists('show_counts', $opts) || !empty($opts['show_counts']);
    $counts = $showCounts ? (array)($opts['counts'] ?? []) : [];
    $meta = [];
    foreach ($counts as $c) {
        if (empty($c['label'])) continue;
        $meta[] = ['icon' => (string)($c['icon'] ?? 'bi-dot'), 'text' => number_format((int)($c['value'] ?? 0)) . ' ' . (string)$c['label']];
    }
    $minimal = !empty($opts['minimal']);
    $children = (array)($topic['children'] ?? []);
    $kids = '';
    if (!$minimal) {
        foreach (array_slice($children, 0, 4) as $ch) {
            if (empty($ch['name'])) continue;
            $kids .= '<a class="jhd-chip jhd-chip--soft" href="' . sanitize(topicUrl($ch)) . '">' . sanitize((string)$ch['name']) . '</a>';
        }
    }
    $summary = ($minimal || !$showExcerpt)
        ? ''
        : excerpt((string)($topic['intro'] ?? $topic['description'] ?? ''), (int)($opts['excerpt'] ?? 90));
    $resolved = function_exists('jhd_resolve_featured_media')
        ? jhd_resolve_featured_media($topic, 'topic')
        : ['kind' => !empty($topic['cover_image']) ? 'image' : 'none', 'url' => !empty($topic['cover_image']) ? imgUrl((string)$topic['cover_image']) : '', 'path' => (string)($topic['cover_image'] ?? ''), 'poster' => '', 'doc_type' => '', 'has_image' => !empty($topic['cover_image']), 'has_video' => false, 'has_audio' => false, 'has_document' => false, 'pref_mode' => 'auto'];
    $card = [
        'type'                => 'topic',
        'url'                 => topicUrl($topic),
        'title'               => (string)($topic['name'] ?? ''),
        'summary'             => $summary,
        'image'               => $resolved['kind'] === 'image' ? (string)$resolved['path'] : '',
        'badge'               => 'موضوع',
        'meta'                => $meta,
        'cta'                 => (string)($opts['cta'] ?? ($minimal ? 'مشاهده موضوع' : 'ورود به موضوع')),
        'body_extra'          => $kids !== '' ? '<div class="jhd-card-kids">' . $kids . '</div>' : '',
        'resolved_media'      => $resolved,
        'featured_media_kind' => $resolved['kind'],
    ];
    return jhd_card($card, [
        'minimal_title' => !empty($opts['minimal_title']), 'row' => !empty($opts['row']), 'featured' => !empty($opts['featured']),
        'variant'       => !empty($opts['compact']) ? 'compact' : (string)($opts['variant'] ?? 'default'),
        'col'           => array_key_exists('col', $opts) ? (string)$opts['col'] : 'col-12 col-sm-6 col-lg-3',
        'class'         => 'jhd-card--topic'
            . ($minimal ? ' jhd-card--topic-home' : '')
            . (!empty($opts['class']) ? ' ' . trim((string)$opts['class']) : ''),
        'eager'         => !empty($opts['eager']),
        'hide_media'    => !$showMedia || !empty($opts['hide_media']),
        'hide_summary'  => !$showExcerpt || !empty($opts['hide_summary']),
    ]);
}

/** کارت ویدیو/صوت — همان کارت با دکمهٔ پخش روی قاب رسانه. */
/**
 * نشانی هر آیتم رسانه: پیوند به والد (مطلب/درس) یا صفحهٔ خود رسانه.
 * از همین یک تابع در کارت رسانه و کارت ریلز استفاده می‌شود تا هرگز از هم
 * جدا نشوند (درسِ ثبت‌شده به‌صورت «صوت» نباید به /post/… بشکند).
 */
function jhd_media_item_href(array $media, array $opts = []): string {
    if (!empty($opts['url'])) return (string)$opts['url'];
    $kind = (string)($media['kind'] ?? ($media['media_kind'] ?? 'video'));
    $id = (int)($media['id'] ?? ($media['media_id'] ?? 0));
    $target = (string)($media['target'] ?? '');
    $slug = (string)($media['slug'] ?? $media['post_slug'] ?? '');
    if ($target === 'lesson') return lessonUrl($slug);
    if ($target === 'post') {
        return postUrl(['slug' => $slug, 'post_type' => (string)($media['post_type'] ?? '')]);
    }
    if (!empty($media['post_slug'])) {
        return postUrl(['slug' => (string)$media['post_slug'], 'post_type' => (string)($media['post_type'] ?? '')]);
    }
    return mediaUrl($kind === 'audio' ? 'audio' : 'video', $id);
}

function renderMediaCard(array $media, array $opts = []): string {
    $showMedia = !array_key_exists('show_media', $opts) || !empty($opts['show_media']);
    $showDate = !array_key_exists('show_date', $opts) || !empty($opts['show_date']);
    $kind = (string)($media['kind'] ?? ($media['media_kind'] ?? 'video'));
    $id = (int)($media['id'] ?? ($media['media_id'] ?? 0));
    $title = (string)($media['title'] ?? ($media['post_title'] ?? ($kind === 'audio' ? 'صوت' : 'ویدیو')));
    // A media file can hang from a post, from a lesson or from nothing at all.
    // The link must follow the owner: a lesson that was filed as "audio" has
    // no post route, so linking it to /post/<slug> produced a 404.
    $target = (string)($media['target'] ?? '');
    $href = jhd_media_item_href($media, $opts);
    $parent = trim((string)($media['post_title'] ?? $media['parent_title'] ?? ''));
    $meta = [];
    if ($parent !== '' && $parent !== $title) $meta[] = ['icon' => 'bi-link-45deg', 'text' => $parent];
    $raw = (string)($media['published_at'] ?? $media['created_at'] ?? '');
    $resolved = function_exists('jhd_resolve_featured_media')
        ? jhd_resolve_featured_media($media, 'media')
        : ['kind' => !empty($media['thumbnail']) ? 'image' : $kind, 'url' => !empty($media['thumbnail']) ? imgUrl((string)$media['thumbnail']) : '', 'path' => (string)($media['thumbnail'] ?? ($media['file_path'] ?? '')), 'poster' => '', 'doc_type' => '', 'has_image' => !empty($media['thumbnail']), 'has_video' => $kind === 'video', 'has_audio' => $kind === 'audio', 'has_document' => false, 'pref_mode' => 'auto'];

    $card = [
        'type'                => $kind === 'audio' ? 'audio' : 'video',
        'url'                 => $href,
        'title'               => $title,
        'summary'             => excerpt((string)($media['description'] ?? ''), 90),
        'image'               => $resolved['kind'] === 'image' ? (string)$resolved['path'] : '',
        'badge'               => $kind === 'audio' ? 'صوت' : 'ویدیو',
        'meta'                => $meta,
        'date_label'          => ($showDate && $raw !== '') ? persianDate($raw) : '',
        'date_raw'            => $showDate ? $raw : '',
        'author'              => trim((string)($media['speaker'] ?? '')),
        'author_icon'         => $kind === 'audio' ? 'bi-mic' : 'bi-camera-reels',
        'cta'                 => (string)($opts['cta'] ?? 'پخش و دریافت'),
        'duration'            => trim((string)($media['duration'] ?? '')),
        'play'                => true,
        'body_extra'          => (string)($media['body_extra'] ?? ''),
        'resolved_media'      => $resolved,
        'featured_media_kind' => $resolved['kind'],
    ];
    return jhd_card($card, [
        'minimal_title' => !empty($opts['minimal_title']), 'row' => !empty($opts['row']), 'featured' => !empty($opts['featured']),
        'variant'       => !empty($opts['compact']) ? 'compact' : (string)($opts['variant'] ?? 'default'),
        'col'           => array_key_exists('col', $opts) ? (string)$opts['col'] : JHD_CARD_COL,
        'eager'         => !empty($opts['eager']),
        'hide_media'    => !$showMedia || !empty($opts['hide_media']),
    ]);
}

/** ردیف صوت — همان کارت رسانه‌ای (یک زبان بصری واحد). */
function renderAudioRow(array $media, array $opts = []): string {
    $media['kind'] = 'audio';
    $opts['cta'] = $opts['cta'] ?? 'گوش دادن';
    return renderMediaCard($media, $opts);
}

/**
 * کارت ریلز — قاب عمودی (۹:۱۶) با پیش‌نمایش ویدیویی بی‌صدای درون‌خط،
 * الهام‌گرفته از ریلز شبکه‌های اجتماعی؛ برای ویدیوهای کوتاه صفحهٔ اصلی.
 *
 * نکات:
 *  - ویدیو preload="none" است؛ هیچ بایتی پیش از تعامل یا دیده‌شدن قاب
 *    دانلود نمی‌شود (اینترنت کم‌سرعت افغانستان).
 *  - عنوان زیر قاب یک <a> واقعی می‌ماند تا موتور جستجو کارت را لینک‌دار
 *    ببیند و صفحهٔ جزئیات رسانه از صفحهٔ اصلی لینک داخلی بگیرد.
 *  - دکمهٔ پخش، پیش‌نمایش را در همان قاب روشن/خاموش می‌کند (بی‌صدا،
 *    مطابق قواعد autoplay مرورگرها).
 */
function renderReelCard(array $media, array $opts = []): string {
    $kind = (string)($media['kind'] ?? ($media['media_kind'] ?? 'video'));
    if ($kind !== 'video') return '';
    $src = trim((string)($media['path'] ?? ($media['file_path'] ?? ($media['featured_video'] ?? ($media['video_file'] ?? '')))));
    if ($src === '') return '';
    $title = trim((string)($media['title'] ?? ($media['post_title'] ?? '')));
    if ($title === '') $title = 'ویدیو';
    $href = jhd_media_item_href($media, $opts);
    $poster = trim((string)($media['thumbnail'] ?? ($media['featured_image'] ?? '')));
    $posterUrl = $poster !== '' ? imgUrl($poster) : '';
    $fileUrl = imgUrl($src);
    if ($fileUrl === '') return '';
    $dateRaw = trim((string)($media['published_at'] ?? $media['created_at'] ?? ''));
    $dateLabel = $dateRaw !== '' ? persianDate($dateRaw) : '';
    $speaker = trim((string)($media['speaker'] ?? ($media['parent_title'] ?? '')));
    $metaBits = array_filter([$speaker, $dateLabel], static fn($v): bool => $v !== '');
    $meta = implode(' · ', $metaBits);
    $duration = trim((string)($media['duration'] ?? ''));
    $titleAttr = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');

    $html = '<article class="jhd-reel-card">';
    $html .= '<div class="jhd-reel-card__frame">';
    $html .= '<video class="jhd-reel-card__video" muted playsinline loop preload="none"'
        . ($posterUrl !== '' ? ' poster="' . htmlspecialchars($posterUrl, ENT_QUOTES, 'UTF-8') . '"' : '')
        . ' data-jhd-reel-video aria-label="پیش‌نمایش ویدیو: ' . $titleAttr . '">'
        . '<source src="' . htmlspecialchars($fileUrl, ENT_QUOTES, 'UTF-8') . '" type="video/mp4">'
        . '</video>';
    $html .= '<button type="button" class="jhd-reel-card__toggle" data-jhd-reel-toggle'
        . ' aria-pressed="false" aria-label="پخش یا توقف پیش‌نمایش ویدیو: ' . $titleAttr . '">'
        . '<i class="bi bi-play-fill" aria-hidden="true"></i></button>';
    $html .= '<span class="jhd-reel-card__badge"><i class="bi bi-camera-reels" aria-hidden="true"></i> ریلز</span>';
    if ($duration !== '') {
        $html .= '<span class="jhd-media-duration">' . htmlspecialchars($duration, ENT_QUOTES, 'UTF-8') . '</span>';
    }
    $html .= '</div>'; // frame
    $html .= '<h3 class="jhd-reel-card__title"><a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">' . $titleAttr . '</a></h3>';
    if ($meta !== '') {
        $html .= '<p class="jhd-reel-card__meta">' . htmlspecialchars($meta, ENT_QUOTES, 'UTF-8') . '</p>';
    }
    $html .= '</article>';
    return $html;
}

/**
 * نوار ریلز — ردیف افقیِ قابل پیمایش از کارت‌های ریلز، با دکمه‌های جابه‌جایی
 * (دسکتاپ) و اسکرول-اسنپ (موبایل). فقط ویدیوها را نشان می‌دهد؛ اگر هیچ
 * ویدیویی در ردیف‌ها نباشد رشتهٔ خالی برمی‌گردد تا بخش رندر نشود.
 */
function jhd_render_reels(array $rows, array $sectionCfg = []): string {
    $items = '';
    $count = 0;
    foreach ($rows as $row) {
        $rowKind = (string)($row['media_kind'] ?? ($row['kind'] ?? ''));
        // آیتم‌های غیر ویدیویی (صوت/تصویر) در نوار ریلز جایی ندارند؛
        // مطالب دارای featured_video هم پذیرفته می‌شوند.
        if ($rowKind !== 'video' && $rowKind !== '' ) continue;
        $card = renderReelCard($row, ['eager' => $count < 2]);
        if ($card === '') continue;
        $items .= '<li class="jhd-reels__item">' . $card . '</li>';
        $count++;
        if ($count >= 12) break;
    }
    if ($items === '') return '';
    $GLOBALS['JHD_NEEDS_REELS'] = true;
    $label = trim((string)($sectionCfg['title'] ?? '')) !== '' ? (string)$sectionCfg['title'] : 'ویدیوهای کوتاه';
    return '<div class="jhd-reels" data-jhd-reels>'
        . '<div class="jhd-reels__controls">'
        . '<button type="button" class="jhd-reels__nav" data-jhd-reels-prev aria-label="ویدیوهای قبلی"><i class="bi bi-chevron-right" aria-hidden="true"></i></button>'
        . '<button type="button" class="jhd-reels__nav" data-jhd-reels-next aria-label="ویدیوهای بعدی"><i class="bi bi-chevron-left" aria-hidden="true"></i></button>'
        . '</div>'
        . '<ul class="jhd-reels__track" data-jhd-reels-track tabindex="0" aria-label="' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '">'
        . $items
        . '</ul>'
        . '</div>';
}

/** کارت سند/PDF با پیوند مطالعهٔ آنلاین. */
function renderDocumentCard(array $doc, array $opts = []): string {
    $title = (string)($doc['title'] ?? 'سند');
    $card = [
        'type'        => 'document',
        'url'         => (string)($doc['url'] ?? ''),
        'title'       => $title,
        'summary'     => excerpt((string)($doc['description'] ?? ''), 90),
        'image'       => (string)($doc['thumbnail'] ?? ''),
        'badge'       => strtoupper((string)($doc['ext'] ?? 'PDF')),
        'meta'        => (array)($doc['meta'] ?? []),
        'cta'         => (string)($opts['cta'] ?? 'مطالعه سند'),
        'has_pdf'     => true,
    ];
    return jhd_card($card, ['col' => array_key_exists('col', $opts) ? (string)$opts['col'] : JHD_CARD_COL]);
}

/** حالت خالی: کوچک، آرام و صادق — هرگز تمام‌صفحه نیست. */
function renderEmptyState(string $icon, string $title, string $ctaUrl = '', string $cta = ''): string {
    $btn = ($ctaUrl !== '' && $cta !== '')
        ? '<a class="btn btn-outline-primary btn-sm" href="' . sanitize($ctaUrl) . '">' . sanitize($cta) . '</a>'
        : '';
    return '<div class="jhd-empty-state"><i class="bi ' . sanitize($icon) . '" aria-hidden="true"></i><p>' . sanitize($title) . '</p>' . $btn . '</div>';
}

/* ══════════════════════════════════════════════════════════════════════════
 * خوانندهٔ PDF داخل سایت
 * ──────────────────────────────────────────────────────────────────────────
 * همهٔ PDFها (کتاب، جزوهٔ درس، پیوست مطلب) با همین یک جزء نمایش داده می‌شوند،
 * پس تجربهٔ مطالعه در کل سایت یکسان است: نوار ابزار، اسکرول پیوسته،
 * بزرگ‌نمایی، تمام‌صفحه و — در صورت مجاز بودن — دکمهٔ دانلود در کنار آن.
 * ══════════════════════════════════════════════════════════════════════════ */
function jhd_pdf_reader(string $url, array $opts = []): string {
    $url = trim($url);
    if ($url === '') return '';
    $GLOBALS['JHD_NEEDS_PDF_READER'] = true;

    $title        = (string)($opts['title'] ?? 'مطالعهٔ آنلاین سند');
    $downloadUrl  = (string)($opts['download'] ?? $url);
    $allowDownload = array_key_exists('allow_download', $opts) ? (bool)$opts['allow_download'] : true;
    $note         = (string)($opts['note'] ?? 'برای مطالعه، همین‌جا اسکرول کنید؛ در موبایل هم بدون خروج از سایت خوانا است.');
    $id           = 'jhdpdf' . substr(hash('sha1', $url . $title), 0, 10);

    $lib    = asset('vendor/pdfjs/pdf.min.js');
    $worker = asset('vendor/pdfjs/pdf.worker.min.js');

    $buttons = '<button type="button" class="jhd-pdf__btn" data-pdf-prev title="صفحهٔ قبل" aria-label="صفحهٔ قبل"><i class="bi bi-chevron-up" aria-hidden="true"></i></button>'
        . '<button type="button" class="jhd-pdf__btn" data-pdf-next title="صفحهٔ بعد" aria-label="صفحهٔ بعد"><i class="bi bi-chevron-down" aria-hidden="true"></i></button>'
        . '<span class="jhd-pdf__counter">صفحهٔ <span data-pdf-page>۱</span> از <span data-pdf-total>—</span></span>'
        . '<button type="button" class="jhd-pdf__btn" data-pdf-zoom-out title="کوچک‌نمایی" aria-label="کوچک‌نمایی"><i class="bi bi-zoom-out" aria-hidden="true"></i></button>'
        . '<button type="button" class="jhd-pdf__btn" data-pdf-fit title="اندازهٔ صفحه" aria-label="اندازهٔ صفحه"><i class="bi bi-aspect-ratio" aria-hidden="true"></i></button>'
        . '<button type="button" class="jhd-pdf__btn" data-pdf-zoom-in title="بزرگ‌نمایی" aria-label="بزرگ‌نمایی"><i class="bi bi-zoom-in" aria-hidden="true"></i></button>'
        . '<button type="button" class="jhd-pdf__btn" data-pdf-full aria-pressed="false" title="تمام‌صفحه" aria-label="تمام‌صفحه"><i class="bi bi-arrows-fullscreen" aria-hidden="true"></i></button>';
    if ($allowDownload) {
        $buttons .= '<a class="jhd-pdf__btn jhd-pdf__btn--accent" href="' . sanitize($downloadUrl) . '" download><i class="bi bi-download" aria-hidden="true"></i><span>دانلود</span></a>';
    }

    return '<div class="jhd-pdf" id="' . $id . '" data-jhd-pdf="' . sanitize($url) . '"'
        . ' data-pdf-lib="' . sanitize($lib) . '" data-pdf-worker="' . sanitize($worker) . '">'
        . '<div class="jhd-pdf__bar">'
        . '<span class="jhd-pdf__title"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i>' . sanitize($title) . '</span>'
        . $buttons
        . '</div>'
        . '<div class="jhd-pdf__viewport" data-pdf-viewport tabindex="0">'
        . '<p class="jhd-pdf__status" data-pdf-status>در حال آماده‌سازی خوانندهٔ PDF…</p>'
        . '</div>'
        . ($note !== '' ? '<p class="jhd-pdf__note mb-0">' . sanitize($note) . '</p>' : '')
        . '</div>';
}

/** ردیف فایل/دانلود. */
function jhd_file_row(string $label, string $url, string $size = '', string $icon = 'bi-file-earmark', array $opts = []): string {
    $path = (string)(parse_url($url, PHP_URL_PATH) ?? $url);
    $ext = strtolower((string)pathinfo($path, PATHINFO_EXTENSION));
    $isPdf = (bool)($opts['pdf'] ?? ($ext === 'pdf'));
    $readerTarget = trim((string)($opts['reader_target'] ?? ''));
    $type = match ($ext) {
        'pdf' => 'PDF',
        'doc', 'docx' => 'Word',
        default => $ext !== '' ? strtoupper($ext) : 'فایل',
    };
    $typeIcon = match ($ext) {
        'pdf' => 'bi-file-earmark-pdf',
        'doc', 'docx' => 'bi-file-earmark-word',
        default => $icon,
    };
    $actions = '';
    if ($isPdf && $readerTarget !== '') {
        $actions .= '<a class="btn btn-sm btn-outline-primary" href="' . sanitize($readerTarget) . '"><i class="bi bi-book ms-1" aria-hidden="true"></i>مطالعه</a>';
    }
    $actions .= '<a class="btn btn-sm btn-outline-secondary" href="' . sanitize($url) . '" download><i class="bi bi-download ms-1" aria-hidden="true"></i>دانلود</a>';
    return '<article class="jhd-file-row">'
        . '<span class="jhd-file-row__icon" aria-hidden="true"><i class="bi ' . sanitize($typeIcon) . '"></i></span>'
        . '<span class="jhd-file-row__body"><span class="jhd-file-row__title file-name">' . sanitize($label) . '</span>'
        . '<span class="jhd-file-row__meta"><span class="jhd-file-row__type">' . sanitize($type) . '</span>'
        . ($size !== '' ? '<span class="jhd-file-row__size file-size">' . sanitize($size) . '</span>' : '')
        . '</span></span><span class="jhd-file-row__actions">' . $actions . '</span></article>';
}

/**
 * نگارخانه تصاویر مطلب — گرید حرفه‌ای + لایت‌باکس (بدون کتابخانهٔ بیرونی).
 *
 * ورودی می‌تواند فهرست رشته‌های مسیر باشد یا آرایه‌هایی با کلیدهای
 * path/alt (جدول post_images). خروجی شامل نشانگر `data-jhd-gallery` است و
 * assets/js/gallery.js رفتار لایت‌باکس را به آن متصل می‌کند: نمایش بزرگ،
 * شمارهٔ تصویر، قبلی/بعدی، کیبورد (Esc و کلیدهای جهت)، سوایپ موبایل،
 * بندانگشتی‌ها و دانلود. اگر تصویری نباشد هیچ فضای خالی تولید نمی‌شود.
 */
function jhd_gallery(array $images, array $opts = []): string {
    $GLOBALS['JHD_NEEDS_GALLERY'] = true;
    $items = [];
    foreach ($images as $image) {
        if (is_array($image)) {
            $path = (string)($image['path'] ?? $image['image_path'] ?? '');
            $alt = (string)($image['alt'] ?? $image['alt_text'] ?? '');
        } else {
            $path = (string)$image;
            $alt = '';
        }
        $src = imgUrl($path);
        if ($src === '') continue;
        $items[] = ['src' => $src, 'alt' => $alt];
    }
    if (!$items) return '';

    $title = (string)($opts['title'] ?? 'گالری تصاویر');
    $uid = 'jhdgal-' . substr(bin2hex(random_bytes(4)), 0, 8);
    $count = count($items);
    $shown = array_slice($items, 0, 4);
    $extra = max(0, $count - count($shown));

    $html = '<section class="jhd-gallery jhd-gallery--' . count($shown) . '" data-jhd-gallery="' . $uid . '" aria-label="' . sanitize($title) . '">';
    $html .= '<div class="jhd-gallery__head">'
        . '<h2 class="jhd-gallery__title"><i class="bi bi-images ms-1" aria-hidden="true"></i>' . sanitize($title) . '</h2>'
        . '<span class="jhd-gallery__count">' . jhd_persian_digits($count) . ' تصویر</span>'
        . '</div><div class="jhd-gallery__grid">';
    foreach ($shown as $index => $item) {
        $overlay = ($extra > 0 && $index === count($shown) - 1)
            ? '<span class="jhd-gallery__more" aria-hidden="true"><strong>+' . jhd_persian_digits($extra) . '</strong><span>تصویر دیگر</span></span>'
            : '';
        $html .= '<a class="jhd-gallery__cell" href="' . sanitize($item['src']) . '"'
            . ' data-jhd-lightbox-open data-index="' . $index . '"'
            . ' aria-label="نمایش تصویر ' . jhd_persian_digits($index + 1) . ' از ' . jhd_persian_digits($count) . '">'
            . '<img src="' . sanitize($item['src']) . '" alt="' . sanitize($item['alt']) . '" loading="lazy" decoding="async" width="800" height="600">'
            . $overlay . '<span class="jhd-gallery__zoom" aria-hidden="true"><i class="bi bi-arrows-angle-expand"></i></span></a>';
    }
    $html .= '</div>';
    $html .= '<div class="jhd-lightbox" data-jhd-lightbox="' . $uid . '" role="dialog" aria-modal="true" aria-label="' . sanitize($title) . '" tabindex="-1" hidden>'
        . '<div class="jhd-lightbox__backdrop" data-jhd-lightbox-close></div><div class="jhd-lightbox__frame">'
        . '<div class="jhd-lightbox__top"><span class="jhd-lightbox__counter" data-jhd-lightbox-counter></span><div class="jhd-lightbox__tools">'
        . '<a class="jhd-lightbox__tool" data-jhd-lightbox-download href="' . sanitize($items[0]['src']) . '" download title="دانلود تصویر" aria-label="دانلود تصویر"><i class="bi bi-download" aria-hidden="true"></i></a>'
        . '<button type="button" class="jhd-lightbox__tool" data-jhd-lightbox-close title="بستن" aria-label="بستن"><i class="bi bi-x-lg" aria-hidden="true"></i></button></div></div>'
        . '<button type="button" class="jhd-lightbox__nav jhd-lightbox__nav--prev" data-jhd-lightbox-prev title="تصویر قبلی" aria-label="تصویر قبلی"><i class="bi bi-chevron-right" aria-hidden="true"></i></button>'
        . '<figure class="jhd-lightbox__figure"><img data-jhd-lightbox-image src="" alt=""><figcaption data-jhd-lightbox-caption></figcaption></figure>'
        . '<button type="button" class="jhd-lightbox__nav jhd-lightbox__nav--next" data-jhd-lightbox-next title="تصویر بعدی" aria-label="تصویر بعدی"><i class="bi bi-chevron-left" aria-hidden="true"></i></button>'
        . '<div class="jhd-lightbox__thumbs" data-jhd-lightbox-thumbs></div></div></div>';
    $html .= '<script type="application/json" data-jhd-lightbox-data="' . $uid . '">'
        . json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP)
        . '</script>';
    return $html;
}

/**
 * قاب تصویر responsive برای تصویر ثابتِ بسته‌بندی‌شده در مخزن (هیرو و بنرها).
 *
 * فایل‌های آپلودی در مرورگر کوچک می‌شوند (assets/js/upload-optimize.js) و
 * ابعادشان برای سرور نامعلوم است؛ اما تصویر هیرو از پیش با
 * `tools/build-hero.mjs` تولید شده، پس این تابع می‌تواند `<picture>` با WebP
 * و JPEG در سه عرض واقعی بسازد. `$base` بدون پسوند و نسبت به `assets/` است
 * (همان قراردادی که `asset()` دارد)، مثلاً `img/hero/hero-hawza`.
 */
function jhd_picture(string $base, array $widths, string $alt, array $opts = []): string
{
    $widths = array_values(array_filter(array_map('intval', $widths), static fn(int $w): bool => $w > 0));
    if (!$widths) return '';
    sort($widths);
    $eager  = !empty($opts['eager']);
    $ratio  = (float)($opts['ratio'] ?? 1.6);          // 16:10 — همان نسبت قاب
    $sizes  = (string)($opts['sizes'] ?? '(min-width: 992px) 46vw, 100vw');
    $class  = trim((string)($opts['class'] ?? ''));
    $max    = (int)max($widths);
    $srcset = static function (string $ext) use ($base, $widths): string {
        $parts = [];
        foreach ($widths as $width) {
            $parts[] = asset(sprintf('%s-%d.%s', $base, $width, $ext)) . ' ' . $width . 'w';
        }
        return implode(', ', $parts);
    };
    $webp = $srcset('webp');
    $jpeg = $srcset('jpg');

    $html = '<picture>';
    $html .= '<source type="image/webp" srcset="' . sanitize($webp) . '" sizes="' . sanitize($sizes) . '">';
    $html .= '<source type="image/jpeg" srcset="' . sanitize($jpeg) . '" sizes="' . sanitize($sizes) . '">';
    $html .= '<img src="' . sanitize(asset(sprintf('%s-%d.jpg', $base, $max))) . '"'
        . ' width="' . $max . '" height="' . (int)round($max / $ratio) . '"'
        . ' alt="' . sanitize($alt) . '"'
        . ' loading="' . ($eager ? 'eager' : 'lazy') . '"'
        . ' fetchpriority="' . ($eager ? 'high' : 'auto') . '"'
        . ' decoding="async"'
        . ($class !== '' ? ' class="' . sanitize($class) . '"' : '')
        . '>';
    return $html . '</picture>';
}

/**
 * کاشی هاب — درِ ورود به یک مجموعهٔ کامل (دروس، کتابخانه، رسانه، نوشتارها).
 * یک تابع هم ریل بالای صفحهٔ اصلی و هم شبکهٔ «محورهای اصلی» را می‌سازد؛ پس
 * شکل، فاصله و تایپوگرافی همهٔ هاب‌ها یکی است و در یک‌جا مدرن می‌شود.
 */
function jhd_hub_tile(string $href, string $title, string $meta, string $icon, array $opts = []): string
{
    $wide = !empty($opts['wide']);
    $body = '<span class="jhd-hub-tile__body"><strong>' . sanitize($title) . '</strong>'
        . ($meta !== '' ? '<small>' . sanitize($meta) . '</small>' : '')
        . '</span>';
    $iconHtml = $wide ? '' : '<span class="jhd-hub-tile__icon" aria-hidden="true"><i class="bi ' . sanitize($icon) . '"></i></span>';
    return '<a class="jhd-hub-tile' . ($wide ? ' jhd-hub-tile--wide' : '') . '" href="' . sanitize($href) . '">'
        . $iconHtml . $body
        . '<i class="bi bi-arrow-left jhd-hub-tile__arrow" aria-hidden="true"></i>'
        . '</a>';
}

/**
 * فهرست فشردهٔ خبری: یک ردیف = یک مطلب، تاریخ شمسی در ستون نخست.
 * برای بخش‌هایی که «تاریخ» مهم‌تر از تصویر است (اخبار و اطلاعیه‌ها)؛ کارت
 * تصویردار آنجا شلوغی است و ارتفاع بی‌دلیل می‌گیرد.
 */
function jhd_news_list(array $items, array $opts = []): string
{
    if (!$items) return '';
    $showType = empty($opts['hide_type']);
    $html = '<div class="jhd-news-list">';
    foreach ($items as $item) {
        $type = (string)($item['post_type'] ?? 'post');
        $href = (string)($item['url'] ?? postUrl($item, $type));
        $title = trim((string)($item['title'] ?? ''));
        if ($title === '') continue;
        $rawDate = (string)($item['published_at'] ?? $item['created_at'] ?? '');
        $parts = $rawDate !== '' ? persianDateParts($rawDate) : null;
        $meta = trim((string)($item['cat_name'] ?? ''));
        $html .= '<article class="jhd-news-row' . ($showType ? '' : ' jhd-news-row--plain') . '">';
        $html .= $parts
            ? '<time datetime="' . sanitize($rawDate) . '">'
                . '<strong>' . jhd_persian_digits((int)$parts['day']) . '</strong>'
                . '<span>' . sanitize((string)$parts['month']) . '</span></time>'
            : '<span class="jhd-news-row__meta" aria-hidden="true">•</span>';
        $html .= '<span class="jhd-news-row__body">'
            . '<a class="jhd-news-row__title" href="' . sanitize($href) . '">' . sanitize($title) . '</a>'
            . ($meta !== '' ? '<span class="jhd-news-row__meta">' . sanitize($meta) . '</span>' : '')
            . '</span>';
        $html .= $showType ? '<span class="jhd-news-row__type">' . sanitize(postTypeLabel($type)) . '</span>' : '';
        $html .= '</article>';
    }
    return $html . '</div>';
}

/* ══════════════════════════════════════════════════════════════════════════
 * صفحهٔ نخست تحریریه — اجزای اختصاصی
 *
 * چیدمان «خبر اصلی در یک طرف، تیتر و خلاصه در طرف دیگر» با الهام از
 * چیدمان روزنامه‌های بزرگ — بدون بازتولید مستقیم هیک طرحی. همهٔ اجزا
 * راست‌چین‌اند، تصویر کوچک در سمت راست (ابتدای خط در RTL) می‌نشیند و
 * رنگ‌ها از توکن‌های سبز/طلایی طرح می‌آیند.
 * ══════════════════════════════════════════════════════════════════════════ */

/**
 * خبر اصلی صفحهٔ نخست.
 *
 * تصویر در یک ستون و تیتر، خلاصه، فراداده و دکمهٔ ادامه در ستون دیگر.
 * روی موبایل دو ستون روی هم می‌افتند و تصویر بالای متن می‌ماند.
 */
function jhd_lead_story(array $post, array $opts = []): string {
    $href    = (string)($post['url'] ?? postUrl($post, (string)($post['post_type'] ?? 'news')));
    $title   = trim((string)($post['title'] ?? ''));
    if ($title === '') return '';
    $type    = (string)($post['post_type'] ?? 'news');
    $entityType = in_array($type, ['book', 'lesson'], true) ? $type : 'post';
    $showMedia   = empty($opts['hide_media']) && (!array_key_exists('show_media', $opts) || !empty($opts['show_media']));
    $showExcerpt = !array_key_exists('show_excerpt', $opts) || !empty($opts['show_excerpt']);
    $showDate    = !array_key_exists('show_date', $opts) || !empty($opts['show_date']);
    $showMeta    = !array_key_exists('show_meta', $opts) || !empty($opts['show_meta']);

    $resolved = function_exists('jhd_resolve_featured_media')
        ? jhd_resolve_featured_media($post, $entityType)
        : ['kind' => !empty($post['featured_image']) ? 'image' : 'none', 'url' => !empty($post['featured_image']) ? imgUrl((string)$post['featured_image']) : '', 'path' => (string)($post['featured_image'] ?? ''), 'poster' => '', 'doc_type' => '', 'has_image' => !empty($post['featured_image']), 'has_video' => !empty($post['featured_video']), 'has_audio' => false, 'has_document' => false, 'pref_mode' => 'auto'];

    $summary = '';
    if ($showExcerpt) {
        $summary = trim((string)($post['summary'] ?? ''));
        if ($summary === '') $summary = excerpt((string)($post['content'] ?? ''), 220);
    }
    $date    = $showDate ? trim((string)($post['published_at'] ?? $post['created_at'] ?? '')) : '';
    $parts   = $date !== '' ? persianDateParts($date) : null;
    $author  = $showMeta ? trim((string)($post['author_name'] ?? $post['speaker'] ?? '')) : '';
    $cat     = $showMeta ? trim((string)($post['cat_name'] ?? '')) : '';
    $eyebrow = trim((string)($opts['eyebrow'] ?? 'مطلب شاخص'));

    $media = '';
    if ($showMedia) {
        if ($resolved['kind'] === 'video' && $resolved['url'] !== '') {
            $posterAttr = !empty($resolved['poster']) ? ' poster="' . sanitize((string)$resolved['poster']) . '"' : '';
            $media = '<div class="jhd-lead__media jhd-lead__media--video" data-featured-media="video">'
                . '<video class="jhd-lead__video" controls playsinline preload="metadata"' . $posterAttr
                . ' onerror="var p=this.closest(\'.jhd-lead__media\');if(p)p.classList.add(\'jhd-lead__media--fallback\');this.remove();">'
                . '<source src="' . sanitize((string)$resolved['url']) . '" type="video/mp4">'
                . '</video>'
                . '<a class="jhd-lead__video-fallback" href="' . sanitize($href) . '" tabindex="-1">'
                . '<i class="bi bi-camera-video" aria-hidden="true"></i><span>مشاهده ویدیو شاخص</span></a>'
                . '<span class="jhd-lead__tag">' . sanitize(postTypeLabel($type)) . ' · ویدیو</span>'
                . '</div>';
        } elseif ($resolved['kind'] === 'audio' && $resolved['url'] !== '') {
            $media = '<div class="jhd-lead__media jhd-lead__media--audio" data-featured-media="audio">'
                . '<div class="jhd-lead__audio-box">'
                . '<i class="bi bi-headphones" aria-hidden="true"></i>'
                . '<strong>فایل صوتی شاخص</strong>'
                . '<audio controls preload="none" class="w-100 mt-2"><source src="' . sanitize((string)$resolved['url']) . '"></audio>'
                . '</div>'
                . '<span class="jhd-lead__tag">' . sanitize(postTypeLabel($type)) . ' · صوت</span>'
                . '</div>';
        } elseif ($resolved['kind'] === 'document' && $resolved['url'] !== '') {
            $docTypeLabel = (string)($resolved['doc_type'] ?: 'PDF');
            $docIcon = $docTypeLabel === 'Word' ? 'bi-file-earmark-word' : 'bi-file-earmark-pdf';
            $media = '<a class="jhd-lead__media jhd-lead__media--document" data-featured-media="document" href="' . sanitize($href) . '" tabindex="-1" aria-hidden="true">'
                . '<div class="jhd-lead__doc-box">'
                . '<i class="bi ' . $docIcon . '" aria-hidden="true"></i>'
                . '<strong>سند ' . sanitize($docTypeLabel) . '</strong>'
                . '<span>مطالعه و دریافت فایل</span>'
                . '</div>'
                . '<span class="jhd-lead__tag">' . sanitize(postTypeLabel($type)) . ' · ' . sanitize($docTypeLabel) . '</span>'
                . '</a>';
        } elseif ($resolved['kind'] === 'image' && $resolved['url'] !== '') {
            $media = '<a class="jhd-lead__media" data-featured-media="image" href="' . sanitize($href) . '" tabindex="-1" aria-hidden="true">'
                . '<img src="' . sanitize((string)$resolved['url']) . '" alt="" loading="eager" fetchpriority="high"'
                . ' decoding="async" width="880" height="550"'
                . ' onerror="var p=this.closest(\'.jhd-lead__media\');if(p)p.remove();">'
                . '<span class="jhd-lead__tag">' . sanitize(postTypeLabel($type)) . '</span>'
                . '</a>';
        }
    }

    $meta = '<div class="jhd-lead__meta">';
    if ($parts) {
        $meta .= '<time datetime="' . sanitize($date) . '"><i class="bi bi-calendar3" aria-hidden="true"></i>'
            . sanitize(jhd_persian_digits((int)$parts['day']) . ' ' . (string)$parts['month']) . '</time>';
    }
    if ($author !== '') {
        $meta .= '<span><i class="bi bi-person" aria-hidden="true"></i>' . sanitize($author) . '</span>';
    }
    if ($cat !== '') {
        $meta .= '<span class="jhd-lead__cat"><i class="bi bi-folder2-open" aria-hidden="true"></i>' . sanitize($cat) . '</span>';
    }
    $meta .= '</div>';

    $body = '<div class="jhd-lead__body" data-featured-media="' . sanitize((string)$resolved['kind']) . '">';
    $body .= '<span class="jhd-chip">' . sanitize(postTypeLabel($type)) . '</span>';
    if ($eyebrow !== '') $body .= '<span class="jhd-eyebrow">' . sanitize($eyebrow) . '</span>';
    $body .= '<h2 class="jhd-lead__title"><a href="' . sanitize($href) . '">' . sanitize($title) . '</a></h2>';
    if ($summary !== '') $body .= '<p class="jhd-lead__summary">' . sanitize(excerpt($summary, 260)) . '</p>';
    $body .= $meta;
    $body .= '<a class="btn btn-primary jhd-lead__cta" href="' . sanitize($href) . '">ادامه مطلب'
        . ' <i class="bi bi-arrow-left" aria-hidden="true"></i></a>';
    $body .= '</div>';

    $classes = 'jhd-lead' . (!empty($opts['class']) ? ' ' . (string)$opts['class'] : '');
    return '<article class="' . sanitize($classes) . '">' . $media . $body . '</article>';
}

/**
 * رندر یکپارچهٔ آیتم‌های یک بخش در همهٔ حالت‌های نمایش (auto, rows, grid, list,
 * horizontal, featured, video, slider, minimal, combined) برای صفحهٔ اصلی،
 * صفحهٔ موضوعات علمی و صفحات داخلی.
 */
function jhd_render_section_items(array $rows, string $kind, string $mode = 'auto', array $sectionCfg = []): string {
    if (!$rows) return '';
    $allowedModes = ['auto', 'rows', 'grid', 'list', 'horizontal', 'featured', 'video', 'slider', 'reels', 'minimal', 'combined'];
    $mode = in_array($mode, $allowedModes, true) ? $mode : 'auto';
    $showMedia   = !array_key_exists('show_media', $sectionCfg) || !empty($sectionCfg['show_media']);
    $showExcerpt = !array_key_exists('show_excerpt', $sectionCfg) || !empty($sectionCfg['show_excerpt']);
    $showDate    = !array_key_exists('show_date', $sectionCfg) || !empty($sectionCfg['show_date']);
    $showMeta    = !array_key_exists('show_meta', $sectionCfg) || !empty($sectionCfg['show_meta']);
    $showTopics  = !empty($sectionCfg['show_topics']);
    $showCounts  = !array_key_exists('show_counts', $sectionCfg) || !empty($sectionCfg['show_counts']);

    $baseCardOpts = [
        'show_media'   => $showMedia,
        'show_excerpt' => $showExcerpt,
        'show_date'    => $showDate,
        'show_meta'    => $showMeta,
        'show_topics'  => $showTopics,
        'show_counts'  => $showCounts,
    ];
    if (!empty($sectionCfg['cta'])) {
        $baseCardOpts['cta'] = (string)$sectionCfg['cta'];
    }

    // حالت ریلز: نوار افقی ویدیوهای کوتاه. اگر هیچ ویدیویی در میان ردیف‌ها
    // نباشد، به نمایش عادی برمی‌گردیم تا بخش بی‌دلیل خالی نماند.
    if ($mode === 'reels') {
        $reelsHtml = jhd_render_reels($rows, $sectionCfg);
        if ($reelsHtml !== '') return $reelsHtml;
        $mode = 'grid';
    }

    $renderSingle = static function (array $row, array $cardOpts) use ($kind): string {
        return match ($kind) {
            'book', 'books'     => renderBookCard($row, $cardOpts),
            'lesson', 'lessons' => renderLessonCard($row, $cardOpts),
            'topic', 'topics'   => renderTopicCard($row, $cardOpts + ['minimal' => $cardOpts['minimal'] ?? true]),
            'media'             => renderMediaCard([
                'kind'         => $row['media_kind'] ?? ($row['kind'] ?? 'video'),
                'id'           => $row['media_id'] ?? ($row['id'] ?? 0),
                'title'        => $row['title'] ?? '',
                'slug'         => $row['slug'] ?? ($row['post_slug'] ?? ''),
                'target'       => $row['target'] ?? '',
                'post_type'    => $row['post_type'] ?? '',
                'published_at' => $row['published_at'] ?? ($row['created_at'] ?? ''),
                'thumbnail'    => $row['featured_image'] ?? ($row['thumbnail'] ?? ''),
                'file_path'    => $row['path'] ?? ($row['file_path'] ?? ''),
                'speaker'      => $row['speaker'] ?? '',
            ], $cardOpts),
            default             => renderPostCard($row, $cardOpts),
        };
    };

    if ($mode === 'combined') {
        $leadRow = $rows[0];
        $subRows = array_slice($rows, 1);
        $html = '<div class="row g-3 jhd-home-combined">';
        $html .= '<div class="col-12 ' . ($subRows ? 'col-lg-7' : 'col-lg-12') . ' jhd-home-combined__lead">';
        $html .= $renderSingle($leadRow, $baseCardOpts + ['featured' => true, 'col' => '', 'minimal' => false]);
        $html .= '</div>';
        if ($subRows) {
            $html .= '<div class="col-12 col-lg-5 jhd-home-combined__side"><div class="row g-2">';
            foreach ($subRows as $subRow) {
                $html .= $renderSingle($subRow, $baseCardOpts + ['compact' => true, 'col' => 'col-12']);
            }
            $html .= '</div></div>';
        }
        $html .= '</div>';
        return $html;
    }

    $rowClass = match ($mode) {
        'slider' => 'jhd-home-slider',
        'grid'   => 'g-3',
        'video'  => 'g-3 jhd-home-video',
        'list'   => 'g-2 jhd-home-list',
        default  => 'g-2',
    };
    $sliderAttrs = $mode === 'slider' ? ' tabindex="0" aria-label="فهرست قابل پیمایش"' : '';
    $html = '<div class="row ' . $rowClass . '"' . $sliderAttrs . '>';

    foreach ($rows as $rowIndex => $row) {
        $cardOpts = $baseCardOpts;
        if (in_array($mode, ['auto', 'rows', 'minimal', 'slider'], true)) {
            $cardOpts['compact'] = true;
        }
        if ($mode === 'auto') {
            $cardOpts['col'] = 'col-12 col-md-6';
        } elseif (in_array($mode, ['rows', 'list', 'horizontal', 'minimal'], true)) {
            $cardOpts['col'] = 'col-12';
        } elseif ($mode === 'grid') {
            $cardOpts['col'] = JHD_CARD_COL;
            $cardOpts['minimal'] = false;
        } elseif ($mode === 'video') {
            $cardOpts['variant'] = 'video';
            $cardOpts['col'] = 'col-12 col-md-6 col-lg-4';
            $cardOpts['minimal'] = false;
        }
        if ($mode === 'horizontal') {
            $cardOpts['row'] = true;
        }
        if ($mode === 'minimal') {
            $cardOpts['minimal_title'] = true;
        }
        if ($mode === 'slider') {
            $cardOpts['col'] = 'jhd-home-slide';
        }
        if ($mode === 'featured') {
            $cardOpts['featured'] = ($rowIndex === 0);
            $cardOpts['col'] = $rowIndex === 0 ? 'col-12 col-lg-6' : 'col-12 col-md-6 col-lg-3';
            $cardOpts['minimal'] = false;
        }
        if (!empty($row['_counts']) && $kind === 'topic') {
            $cardOpts['counts'] = [
                ['icon' => 'bi-file-text', 'label' => 'مطلب', 'value' => (int)($row['_counts']['posts'] ?? 0)],
                ['icon' => 'bi-book', 'label' => 'کتاب', 'value' => (int)($row['_counts']['books'] ?? 0)],
                ['icon' => 'bi-mortarboard', 'label' => 'درس', 'value' => (int)($row['_counts']['lessons'] ?? 0)],
            ];
        }
        $html .= $renderSingle($row, $cardOpts);
    }
    $html .= '</div>';
    return $html;
}

/**
 * نوار موضوعات علمی مرتبط برای نمایش در بالای صفحات داخلی (در صورتی که موضوع برای آن صفحه فعال شده باشد).
 */
function jhd_render_placement_topics_bar(string $placement, ?int $activeTopicId = null, string $filterRoute = '', array $routeParams = []): string {
    if (!function_exists('getTopicsForPlacement')) return '';
    $topics = getTopicsForPlacement($placement, 12, false);
    if (!$topics) return '';
    $html = '<nav class="jhd-cat-strip jhd-placement-topics mb-3" aria-label="موضوعات علمی مرتبط">';
    $html .= '<span class="jhd-chip jhd-chip--label"><i class="bi bi-diagram-3 ms-1" aria-hidden="true"></i>موضوعات علمی:</span>';
    if ($filterRoute !== '' && $activeTopicId !== null && $activeTopicId > 0) {
        $clearParams = $routeParams;
        unset($clearParams['topic']);
        $html .= '<a class="jhd-chip" href="' . sanitize(url($filterRoute, $clearParams)) . '">همه</a>';
    }
    foreach ($topics as $t) {
        $tid = (int)($t['id'] ?? 0);
        $isActive = ($activeTopicId !== null && $activeTopicId === $tid);
        $href = $filterRoute !== ''
            ? url($filterRoute, array_merge($routeParams, ['topic' => (string)$t['slug']]))
            : topicUrl($t);
        $html .= '<a class="jhd-chip' . ($isActive ? ' active' : '') . '" href="' . sanitize($href) . '">'
            . sanitize((string)$t['name']) . '</a>';
    }
    $html .= '</nav>';
    return $html;
}

/**
 * مطالب فرعی: شبکه‌ای از خبرهای کوتاه با تصویر کوچک.
 */
function jhd_secondary_stories(array $items, array $opts = []): string {
    if (!$items) return '';
    $html = '<div class="jhd-secondary">';
    foreach ($items as $item) {
        $href  = (string)($item['url'] ?? postUrl($item, (string)($item['post_type'] ?? 'news')));
        $title = trim((string)($item['title'] ?? ''));
        if ($title === '') continue;
        $type  = (string)($item['post_type'] ?? 'news');
        $image = trim((string)($item['featured_image'] ?? ''));
        if ($image !== '' && function_exists('jhd_is_usable_media_path') && !jhd_is_usable_media_path($image, 'image')) {
            $image = '';
        }
        $imageUrl = $image !== '' ? imgUrl($image) : '';
        $date  = trim((string)($item['published_at'] ?? $item['created_at'] ?? ''));
        $parts = $date !== '' ? persianDateParts($date) : null;

        $media = $imageUrl !== ''
            ? '<a class="jhd-secondary__media" href="' . sanitize($href) . '" tabindex="-1" aria-hidden="true">'
                . '<img src="' . sanitize($imageUrl) . '" alt="" loading="lazy" decoding="async" width="320" height="200">'
                . '</a>'
            : '<span class="jhd-secondary__media jhd-secondary__media--empty" aria-hidden="true">'
                . '<i class="bi ' . sanitize(jhd_type_icon($type)) . '"></i></span>';

        $meta = $parts
            ? '<time datetime="' . sanitize($date) . '">' . sanitize(jhd_persian_digits((int)$parts['day']) . ' ' . (string)$parts['month']) . '</time>'
            : '';

        $html .= '<article class="jhd-secondary__item">'
            . $media
            . '<div class="jhd-secondary__body">'
            . '<h3 class="jhd-secondary__title"><a href="' . sanitize($href) . '">' . sanitize($title) . '</a></h3>'
            . $meta
            . '</div>'
            . '</article>';
    }
    return $html === '<div class="jhd-secondary">' ? '' : $html . '</div>';
}

/**
 * فهرست ستونی با تصویر کوچک در سمت راست (ابتدای خط در راست‌چین).
 *
 * برای «تازه‌ترین‌ها» و «پربازدیدترین‌ها» در صفحه‌های محتوا استفاده می‌شود.
 */
function jhd_rail_list(array $items, array $opts = []): string {
    if (!$items) return '';
    $title = trim((string)($opts['title'] ?? ''));
    $icon  = trim((string)($opts['icon'] ?? ''));
    $more  = trim((string)($opts['more'] ?? ''));
    $moreUrl = trim((string)($opts['more_url'] ?? ''));
    $counter = trim((string)($opts['counter'] ?? ''));

    $html = '<section class="jhd-rail" aria-labelledby="' . sanitize((string)($opts['id'] ?? 'jhd-rail-' . substr(md5($title . ($counter !== '' ? $counter : '')), 0, 8))) . '">';
    if ($title !== '') {
        $html .= '<h2 class="jhd-rail__title" id="'
            . sanitize((string)($opts['id'] ?? 'jhd-rail-' . substr(md5($title . ($counter !== '' ? $counter : '')), 0, 8)))
            . '">'
            . ($icon !== '' ? '<i class="bi ' . sanitize($icon) . '" aria-hidden="true"></i>' : '')
            . sanitize($title)
            . ($counter !== '' ? '<span class="jhd-rail__count">' . sanitize($counter) . '</span>' : '')
            . '</h2>';
    }
    $html .= '<ul class="jhd-rail__list">';
    foreach ($items as $item) {
        $href  = (string)($item['url'] ?? postUrl($item, (string)($item['post_type'] ?? 'news')));
        $title = trim((string)($item['title'] ?? ''));
        if ($title === '') continue;
        $type  = (string)($item['post_type'] ?? 'news');
        $image = trim((string)($item['featured_image'] ?? ''));
        if ($image !== '' && function_exists('jhd_is_usable_media_path') && !jhd_is_usable_media_path($image, 'image')) {
            $image = '';
        }
        $imageUrl = $image !== '' ? imgUrl($image) : '';
        $views = isset($item['view_count']) ? (int)$item['view_count'] : 0;
        $date  = trim((string)($item['published_at'] ?? $item['created_at'] ?? ''));
        $parts = $date !== '' ? persianDateParts($date) : null;

        $media = $imageUrl !== ''
            ? '<a class="jhd-rail__media" href="' . sanitize($href) . '" tabindex="-1" aria-hidden="true">'
                . '<img src="' . sanitize($imageUrl) . '" alt="" loading="lazy" decoding="async" width="96" height="72">'
                . '</a>'
            : '<span class="jhd-rail__media jhd-rail__media--empty" aria-hidden="true">'
                . '<i class="bi ' . sanitize(jhd_type_icon($type)) . '"></i></span>';

        $meta = [];
        if ($parts) $meta[] = sanitize(jhd_persian_digits((int)$parts['day']) . ' ' . (string)$parts['month']);
        if ($views > 0) $meta[] = '<i class="bi bi-eye" aria-hidden="true"></i>' . sanitize(jhd_persian_digits($views));

        $html .= '<li class="jhd-rail__item">' . $media
            . '<div class="jhd-rail__body">'
            . '<a class="jhd-rail__link" href="' . sanitize($href) . '">' . sanitize($title) . '</a>'
            . ($meta ? '<span class="jhd-rail__meta">' . implode(' · ', $meta) . '</span>' : '')
            . '</div></li>';
    }
    $html .= '</ul>';
    if ($more !== '' && $moreUrl !== '') {
        $html .= '<a class="jhd-rail__more" href="' . sanitize($moreUrl) . '">' . sanitize($more)
            . ' <i class="bi bi-arrow-left" aria-hidden="true"></i></a>';
    }
    return $html . '</section>';
}

/**
 * دو ریل کوچک و افقی «تازه‌ترین‌ها» و «پربازدیدترین‌ها» در انتهای مطلب —
 * بعد از متن اصلی و پیش از فوتر. داده‌ها هم‌نوعِ خودِ مطلب‌اند و از
 * jhd_post_end_rail_items() می‌آیند (تاریخ واقعی انتشار و شمارندهٔ واقعی
 * بازدید). هر دو فهرست خالی باشند، هیچ چیزی رندر نمی‌شود؛ پس متن اصلی هرگز
 * بی‌دلیل سنگین‌تر نمی‌شود و محتوای ساختگی هم در کار نیست.
 */
function jhd_post_end_rails(array $post): string {
    $items = jhd_post_end_rail_items($post);
    $latest = $items['latest'];
    $popular = $items['popular'];
    if (!$latest && !$popular) return '';

    $type = (string)($post['post_type'] ?? '');
    $plural = match ($type) {
        'news'         => 'اخبار',
        'article'      => 'مقالات',
        'research'     => 'پژوهش‌ها',
        'report'       => 'گزارش‌ها',
        'announcement' => 'اطلاعیه‌ها',
        'program'      => 'برنامه‌های آموزشی',
        'religious'    => 'فعالیت‌های مذهبی',
        'event'        => 'رویدادها',
        'speech'       => 'سخنرانی‌ها',
        'qa'           => 'پرسش و پاسخ‌ها',
        default        => 'مطالب',
    };
    $archive = match ($type) {
        'news'         => url('news'),
        'article'      => url('articles'),
        'research'     => url('articles', ['type' => 'research']),
        'report'       => url('reports'),
        'announcement' => url('announcements'),
        'program'      => url('programs'),
        'religious'    => url('religious-activities'),
        'event'        => url('events'),
        'speech'       => url('speeches'),
        'qa'           => url('qa'),
        default        => url('articles'),
    };

    $columns = '';
    if ($latest) {
        $columns .= '<div class="col-12 col-md-6">' . jhd_rail_list($latest, [
            'title' => 'تازه‌ترین ' . $plural,
            'icon'  => 'bi-clock-history',
            'id'    => 'jhd-end-latest',
            'more'  => 'مشاهدهٔ همه',
            'more_url' => $archive,
        ]) . '</div>';
    }
    if ($popular) {
        $columns .= '<div class="col-12 col-md-6">' . jhd_rail_list($popular, [
            'title' => 'پربازدیدترین ' . $plural,
            'icon'  => 'bi-eye',
            'id'    => 'jhd-end-popular',
            'more'  => 'مشاهدهٔ همه',
            'more_url' => $archive,
        ]) . '</div>';
    }
    return '<section class="jhd-end-rails" aria-label="تازه‌ترین‌ها و پربازدیدترین‌های هم‌نوع">'
        . '<div class="row g-3">' . $columns . '</div></section>';
}

/**
 * نوار معرفی برجستهٔ جامعه‌الهدی.
 *
 * متن معرفی از تنظیمات سایت خوانده می‌شود؛ اگر مدیر چیزی ننوشته باشد،
 * معرفی پیش‌فرضِ کد استفاده می‌شود تا این بخش هرگز خالی و ناکارآمد دیده نشود.
 */
function jhd_about_band(array $opts = []): string {
    $title = trim((string)($opts['title'] ?? 'مدرسه جامعه‌الهدی'));
    $text  = trim((string)($opts['text'] ?? ''));
    if ($text === '') {
        $text = 'مدرسه علمیه جامعه‌الهدی، مرکزی علمی، آموزشی و پژوهشی در کابل است که '
            . 'با تکیه بر قرآن کریم و اهل‌بیت (ع)، طلاب و دانش‌پژوهان را در مسیر فهم و '
            . 'عمل دانش دینی یاری می‌رساند.';
    }
    $image  = trim((string)($opts['image'] ?? ''));
    $imageUrl = $image !== '' ? imgUrl($image) : '';
    $stats  = array_values(array_filter((array)($opts['stats'] ?? []), static fn($s) => is_array($s) && trim((string)($s['label'] ?? '')) !== ''));

    $html = '<section class="jhd-about" aria-labelledby="jhd-about-title"><div class="container">'
        . '<div class="jhd-about__grid">';

    if ($imageUrl !== '') {
        $html .= '<div class="jhd-about__media">'
            . '<img src="' . sanitize($imageUrl) . '" alt="' . sanitize((string)($opts['image_alt'] ?? $title)) . '"'
            . ' loading="lazy" decoding="async" width="360" height="360">'
            . '</div>';
    }

    $html .= '<div class="jhd-about__body">'
        . '<span class="jhd-eyebrow">' . sanitize((string)($opts['eyebrow'] ?? 'دربارهٔ ما')) . '</span>'
        . '<h2 class="jhd-about__title" id="jhd-about-title">' . sanitize($title) . '</h2>'
        . '<p class="jhd-about__text">' . sanitize($text) . '</p>';

    if ($stats !== []) {
        $html .= '<dl class="jhd-about__stats">';
        foreach ($stats as $stat) {
            $html .= '<div class="jhd-about__stat">'
                . '<dt>' . sanitize((string)($stat['label'] ?? '')) . '</dt>'
                . '<dd>' . sanitize((string)($stat['value'] ?? '')) . '</dd>'
                . '</div>';
        }
        $html .= '</dl>';
    }

    $cta = trim((string)($opts['cta'] ?? ''));
    $ctaUrl = trim((string)($opts['cta_url'] ?? ''));
    if ($cta !== '' && $ctaUrl !== '') {
        $html .= '<a class="btn btn-outline-primary jhd-about__cta" href="' . sanitize($ctaUrl) . '">' . sanitize($cta)
            . ' <i class="bi bi-arrow-left" aria-hidden="true"></i></a>';
    }

    $html .= '</div></div></div></section>';
    return $html;
}

/**
 * برچسب مطلب بزرگ ابتدای فهرست، بر اساس مرتب‌سازی فعلی صفحه.
 * مثال: «آخرین خبر»، «قدیمی‌ترین خبر»، «پربازدیدترین مقاله».
 */
function jhd_listing_lead_eyebrow(string $sort, string $noun): string {
    return match ($sort) {
        'oldest'  => 'قدیمی‌ترین ' . $noun,
        'popular' => 'پربازدیدترین ' . $noun,
        default   => 'آخرین ' . $noun,
    };
}

/**
 * ریل‌های «تازه‌ترین‌ها» و «پربازدیدترین‌ها» برای صفحه‌ای که خودش فهرست را
 * نشان می‌دهد. مطلب‌هایی که همان صفحه نشان داده، دوباره در ریل نمی‌آیند.
 */
function jhd_listing_rails(array $shownPosts, array $baseOpts = []): array {
    $exclude = array_values(array_filter(array_map(static fn($p): int => (int)($p['id'] ?? 0), $shownPosts)));
    // Callers may narrow the rails (e.g. article pages: latest articles only).
    // sort/min_views/exclude_ids stay authoritative so the band contract holds.
    $types = array_values(array_filter(array_map('strval', (array)($baseOpts['types'] ?? [])), static fn($t) => $t !== ''));
    $narrow = $types ? ['types' => $types] : [];
    return [
        'latest'  => getPosts($narrow + ['sort' => 'newest', 'limit' => 3, 'exclude_ids' => $exclude]),
        'popular' => getPosts($narrow + ['sort' => 'popular', 'min_views' => jhd_popular_min_views(), 'limit' => 3, 'exclude_ids' => $exclude]),
    ];
}

/**
 * نوار کشف — «تازه‌ترین‌ها» و «پربازدیدترین‌ها» در کنار هم.
 *
 * روی صفحه‌های فهرست استفاده می‌شود تا خواننده هم مسیر تازه‌ها را ببیند و
 * هم محتوای پربازدید را. هر دو ریل تصویر کوچک در سمت راست دارند.
 */
function jhd_discovery_band(array $opts = []): string {
    $latest  = (array)($opts['latest'] ?? []);
    $popular = (array)($opts['popular'] ?? []);
    if (!$latest && !$popular) return '';

    $columns = '';
    if ($latest) {
        $columns .= '<div class="col-12 col-lg-6">'
            . jhd_rail_list($latest, [
                'title' => (string)($opts['latest_title'] ?? 'تازه‌ترین‌ها'),
                'icon'  => (string)($opts['latest_icon'] ?? 'bi-clock-history'),
                'id'    => (string)($opts['latest_id'] ?? 'jhd-rail-latest'),
                'more'  => (string)($opts['latest_more'] ?? ''),
                'more_url' => (string)($opts['latest_more_url'] ?? ''),
            ]) . '</div>';
    }
    if ($popular) {
        $columns .= '<div class="col-12 col-lg-6">'
            . jhd_rail_list($popular, [
                'title' => (string)($opts['popular_title'] ?? 'پربازدیدترین‌ها'),
                'icon'  => 'bi-eye',
                'id'    => (string)($opts['popular_id'] ?? 'jhd-rail-popular'),
                'more'  => (string)($opts['popular_more'] ?? ''),
                'more_url' => (string)($opts['popular_more_url'] ?? ''),
            ]) . '</div>';
    }
    if ($columns === '') return '';

    return '<section class="jhd-section jhd-section--tight jhd-discovery" aria-label="مطالب پیشنهادی">'
        . '<div class="container"><div class="row g-3">' . $columns . '</div></div>'
        . '</section>';
}

/**
 * نوار پایانی صفحهٔ اصلی: یک دعوت کوتاه و دو پیوند. تنها «تبلیغ» مجاز این
 * صفحه است؛ پس هیچ کارت ساختگی یا محتوای نمونه‌ای در آن نیست.
 */
function jhd_cta_band(array $opts): string
{
    $actions = '';
    foreach ((array)($opts['actions'] ?? []) as $action) {
        $label = trim((string)($action['label'] ?? ''));
        $href  = (string)($action['url'] ?? '');
        if ($label === '' || $href === '') continue;
        $style = (string)($action['style'] ?? 'primary');
        $actions .= '<a class="btn btn-' . sanitize($style) . '" href="' . sanitize($href) . '"'
            . (!empty($action['external']) ? ' target="_blank" rel="noopener noreferrer"' : '') . '>'
            . sanitize($label) . '</a>';
    }
    if ($actions === '') return '';
    $title = trim((string)($opts['title'] ?? ''));
    $text  = trim((string)($opts['text'] ?? ''));
    return '<section class="jhd-section jhd-section--tight" aria-label="' . sanitize($title !== '' ? $title : 'دعوت') . '">'
        . '<div class="container"><div class="jhd-cta-band"><div>'
        . ($title !== '' ? '<h2>' . sanitize($title) . '</h2>' : '')
        . ($text !== '' ? '<p>' . sanitize($text) . '</p>' : '')
        . '</div><div class="jhd-cta-band__actions">' . $actions . '</div>'
        . '</div></div></section>';
}

/** ارقام فارسی برای شماره‌گذاری گالری. */
function jhd_persian_digits(int $number): string {
    return str_replace(['0','1','2','3','4','5','6','7','8','9'], ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'], (string)$number);
}

/** ردیف اشتراک‌گذاری مطلب. */
function jhd_share_row(string $url, string $title): string {
    $shareUrl = jhd_absolute_url($url);
    $enc = rawurlencode($shareUrl);
    $encTitle = rawurlencode($title);
    return '<div class="jhd-share">'
        . '<span class="text-muted"><i class="bi bi-share ms-1"></i>اشتراک‌گذاری:</span>'
        . '<a class="jhd-icon-btn" href="https://t.me/share/url?url=' . $enc . '&text=' . $encTitle . '" target="_blank" rel="noopener noreferrer" aria-label="اشتراک در تلگرام"><i class="bi bi-telegram"></i></a>'
        . '<a class="jhd-icon-btn" href="https://wa.me/?text=' . $enc . '%20' . $encTitle . '" target="_blank" rel="noopener noreferrer" aria-label="اشتراک در واتس‌اپ"><i class="bi bi-whatsapp"></i></a>'
        . '<button type="button" class="jhd-icon-btn" data-copy-link="' . sanitize($shareUrl) . '" data-share-title="' . sanitize($title) . '" aria-label="اشتراک‌گذاری"><i class="bi bi-link-45deg"></i></button>'
        . '</div>';
}

/** ناوبری مطلب قبلی/بعدی. */
function jhd_post_nav(?array $prev, ?array $next): string {
    if (!$prev && !$next) return '';
    $html = '<nav class="jhd-post-nav" aria-label="مطالب پیوسته">';
    $html .= $next
        ? '<a href="' . sanitize(postUrl($next)) . '"><small>مطلب بعدی</small>' . sanitize((string)$next['title']) . '</a>'
        : '<span></span>';
    $html .= $prev
        ? '<a href="' . sanitize(postUrl($prev)) . '" style="text-align:left"><small>مطلب قبلی</small>' . sanitize((string)$prev['title']) . '</a>'
        : '<span></span>';
    return $html . '</nav>';
}

/**
 * ناوبری اصلی سایت — تنها مرجع هدر، کشوی موبایل و ستون «پیوندهای اصلی» فوتر.
 *
 * قانون: در نوار بالا حداکثر شش مقصد دیده می‌شود («خانه» + پنج هاب). بقیهٔ
 * بخش‌ها به گروه «بیشتر» و فوتر رفته‌اند؛ نه لینکی می‌شکند، نه ناوبری به
 * فهرست دوازده‌تایی تبدیل می‌شود. هر آیتم می‌تواند `extra_active` داشته باشد
 * تا زیربخش‌هایش (مثلاً `/videos` زیر «رسانه») همان آیتم را روشن نگه دارند.
 */
function jhd_nav_sections(): array {
    return [
        'primary' => [
            ['route' => 'topics',   'label' => 'موضوعات علمی', 'icon' => 'bi-diagram-3',     'types' => [],                  'extra_active' => ['topic']],
            ['route' => 'lessons',  'label' => 'دروس',          'icon' => 'bi-mortarboard',   'types' => [],                  'extra_active' => ['lesson']],
            ['route' => 'books',    'label' => 'کتابخانه',      'icon' => 'bi-book',          'types' => [],                  'extra_active' => ['book']],
            ['route' => 'articles', 'label' => 'مقالات',      'icon' => 'bi-pencil-square', 'types' => ['article','research'], 'extra_active' => ['research', 'reports', 'qa', 'post', 'article']],
            ['route' => 'media',    'label' => 'صوت و تصویر',   'icon' => 'bi-play-btn',      'types' => [],                  'extra_active' => ['videos', 'audios', 'speeches', 'video', 'audio']],
            ['route' => 'news',     'label' => 'اخبار',         'icon' => 'bi-newspaper',     'types' => ['news'],            'extra_active' => ['announcements', 'events', 'programs', 'religious-activities']],
        ],
        'more' => [
            ['route' => 'speeches',              'label' => 'سخنرانی‌ها',             'icon' => 'bi-mic',              'types' => ['speech']],
            ['route' => 'events',                'label' => 'رویدادها و برنامه‌ها',    'icon' => 'bi-calendar-event',   'types' => ['event', 'program']],
            ['route' => 'religious-activities',  'label' => 'فعالیت‌های مذهبی',        'icon' => 'bi-moon-stars',       'types' => ['religious']],
            ['route' => 'announcements',         'label' => 'اطلاعیه‌ها',              'icon' => 'bi-megaphone',        'types' => ['announcement']],
            ['route' => 'qa',                    'label' => 'پرسش و پاسخ',            'icon' => 'bi-patch-question',   'types' => ['qa']],
            ['route' => 'reports',               'label' => 'گزارش‌های مدرسه',        'icon' => 'bi-card-text',        'types' => ['report']],
            ['route' => 'about',                 'label' => 'دربارهٔ مدرسه',           'icon' => 'bi-info-circle',      'types' => []],
            ['route' => 'contact',               'label' => 'تماس با ما',              'icon' => 'bi-envelope',         'types' => []],
        ],
    ];
}

function getCategoriesForTypes(array $types): array {
    if (!$types) return [];
    $out = [];
    foreach (getCategories() as $c) {
        $pt = (string)($c['post_type'] ?? 'all');
        if (in_array($pt, $types, true)) $out[] = $c;
    }
    return $out;
}

function jhd_section_children(array $section): array {
    // Public Vercel can intentionally run without the shared-host MySQL database.
    // Navigation must still render; DB-backed submenu data is optional there.
    if (array_key_exists('JHD_PUBLIC_DB_READY', $GLOBALS) && !$GLOBALS['JHD_PUBLIC_DB_READY']) {
        return jhd_static_section_children($section);
    }
    // The very same submenu is built twice on every page — once for the
    // desktop navigation and once for the mobile drawer. Build it once.
    static $memo = [];
    $memoKey = (string)($section['route'] ?? '') . '|' . implode(',', (array)($section['types'] ?? []));
    if (array_key_exists($memoKey, $memo)) return $memo[$memoKey];
    $route = (string)($section['route'] ?? '');
    $children = [];
    foreach (getCategoriesForTypes($section['types'] ?? []) as $c) {
        $children[] = ['label' => (string)$c['name'], 'url' => categoryUrl($c)];
    }
    if ($route === 'media') {
        $children[] = ['label' => 'ویدیو', 'url' => url('videos')];
        $children[] = ['label' => 'صوت', 'url' => url('audios')];
    }
    if ($route === 'events') {
        $children[] = ['label' => 'برنامه‌ها', 'url' => url('programs')];
        $children[] = ['label' => 'فعالیت‌های مذهبی', 'url' => url('religious-activities')];
        $children[] = ['label' => 'اطلاعیه‌ها', 'url' => url('announcements')];
    }
    if ($route === 'lessons') {
        foreach (getLessonCollections(['active' => 1]) as $col) {
            $children[] = ['label' => (string)$col['title'], 'url' => collectionUrl($col)];
        }
    }
    return $memo[$memoKey] = $children;
}

/** Static submenu fallback used when the public shell has no database. */
function jhd_static_section_children(array $section): array {
    $route = (string)($section['route'] ?? '');
    $children = [];
    if ($route === 'media') {
        $children[] = ['label' => 'ویدیو', 'url' => url('videos')];
        $children[] = ['label' => 'صوت', 'url' => url('audios')];
    }
    if ($route === 'events') {
        $children[] = ['label' => 'برنامه‌ها', 'url' => url('programs')];
        $children[] = ['label' => 'فعالیت‌های مذهبی', 'url' => url('religious-activities')];
        $children[] = ['label' => 'اطلاعیه‌ها', 'url' => url('announcements')];
    }
    return $children;
}

/** آیتم ناوبری دسکتاپ (بدون آیکون: ناوبری آرام و حرفه‌ای). */
function jhd_render_desktop_nav_item(array $section, callable $isActiveNav, array $extraActive = []): string {
    $route = (string)$section['route'];
    $label = (string)$section['label'];
    $children = $section['children'] ?? jhd_section_children($section);
    // «فعال بودن» یک هاب می‌تواند از چند مسیر فرعی بیاید؛ registry خودش
    // آن‌ها را می‌گوید تا هدرِ هر صفحه این جدول را دوباره تکرار نکند.
    $extraActive = array_values(array_unique(array_merge($extraActive, (array)($section['extra_active'] ?? []))));
    $active = $isActiveNav($route);
    foreach ($extraActive as $r) {
        if ($isActiveNav($r)) $active = true;
    }
    $has = $children ? ' class="jhd-has-sub"' : '';
    $html = '<li' . $has . '>';
    $html .= '<a href="' . sanitize(url($route)) . '" class="jhd-nav-link' . ($active ? ' active' : '') . '"'
        . ($active ? ' aria-current="page"' : '')
        . ($children ? ' aria-haspopup="true"' : '') . '>'
        . sanitize($label) . '</a>';
    if ($children) {
        $html .= '<ul class="jhd-subnav" role="menu">';
        $html .= '<li class="jhd-subnav-all"><a href="' . sanitize(url($route)) . '">همه ' . sanitize($label) . '</a></li>';
        foreach ($children as $ch) {
            $html .= '<li><a href="' . sanitize((string)$ch['url']) . '">' . sanitize((string)$ch['label']) . '</a></li>';
        }
        $html .= '</ul>';
    }
    return $html . '</li>';
}

/** آیتم ناوبری کشوی موبایل. */
function jhd_render_drawer_nav_item(array $section, callable $isActiveNav): string {
    $route = (string)$section['route'];
    $label = (string)$section['label'];
    $icon = (string)($section['icon'] ?? 'bi-dot');
    $children = $section['children'] ?? jhd_section_children($section);
    $active = $isActiveNav($route) ? ' active' : '';
    foreach ((array)($section['extra_active'] ?? []) as $extra) {
        if ($isActiveNav($extra)) { $active = ' active'; break; }
    }
    $href = sanitize(url($route));
    if (!$children) {
        return '<a href="' . $href . '" class="drawer-link' . $active . '"><i class="bi ' . sanitize($icon) . '"></i> ' . sanitize($label) . '</a>';
    }
    $html = '<details class="jhd-acc"' . ($active ? ' open' : '') . '>';
    $html .= '<summary><i class="bi ' . sanitize($icon) . '"></i> ' . sanitize($label) . '</summary>';
    $html .= '<div class="jhd-acc-body">';
    $html .= '<a class="drawer-link' . $active . '" href="' . $href . '">همه ' . sanitize($label) . '</a>';
    foreach ($children as $ch) {
        $html .= '<a class="drawer-link" href="' . sanitize((string)$ch['url']) . '">' . sanitize((string)$ch['label']) . '</a>';
    }
    $html .= '</div></details>';
    return $html;
}

function renderCategoryChips(array $types, string $allUrl, string $allLabel = 'همه'): string {
    $cats = getCategoriesForTypes($types);
    if (!$cats) return '';
    $html = '<nav class="jhd-cat-strip" aria-label="زیربخش‌ها">';
    $html .= '<a class="jhd-chip jhd-chip--all" href="' . sanitize($allUrl) . '">' . sanitize($allLabel) . '</a>';
    foreach ($cats as $c) {
        $html .= '<a class="jhd-chip" href="' . sanitize(categoryUrl($c)) . '">' . sanitize((string)$c['name']) . '</a>';
    }
    return $html . '</nav>';
}

/**
 * درخت موضوع را برای دو مقصد می‌سازد: زیرمنوی دسکتاپ (عناصر <li>) و کشوی
 * موبایل (لینک/جزئیات). `$depth` فقط برای کشو معنا دارد و فاصلهٔ تورفتگی را
 * کنترل می‌کند (`.drawer-topic.depth-1…2`).
 */
function jhd_render_topic_tree_nav(array $nodes, string $mode = 'desktop', int $depth = 0): string {
    $html = '';
    foreach ($nodes as $node) {
        $children = $node['children'] ?? [];
        $name = sanitize((string)$node['name']);
        $href = sanitize(topicUrl($node));
        if ($children) {
            if ($mode === 'drawer') {
                $html .= '<details class="jhd-acc"><summary>' . $name . '</summary><div class="jhd-acc-body">';
                $html .= '<a class="drawer-link" href="' . $href . '">نمای کلی «' . $name . '»</a>';
                $html .= jhd_render_topic_tree_nav($children, 'drawer', $depth + 1);
                $html .= '</div></details>';
            } else {
                $html .= '<li class="jhd-has-sub"><a href="' . $href . '">' . $name . '</a><ul class="jhd-subnav jhd-subnav-nested">';
                foreach ($children as $ch) {
                    $html .= '<li><a href="' . sanitize(topicUrl($ch)) . '">' . sanitize((string)$ch['name']) . '</a></li>';
                }
                $html .= '</ul></li>';
            }
        } else {
            $html .= $mode === 'drawer'
                ? '<a class="drawer-link drawer-topic depth-' . $depth . '" href="' . $href . '">' . $name . '</a>'
                : '<li><a href="' . $href . '">' . $name . '</a></li>';
        }
    }
    return $html;
}

/** سرفصل بخش‌ها — یک الگوی واحد برای همهٔ فهرست‌ها و صفحهٔ اصلی. */
function jhd_section_head(array $opts): string {
    $eyebrow = (string)($opts['eyebrow'] ?? '');
    $title   = (string)($opts['title'] ?? '');
    $titleId = (string)($opts['title_id'] ?? '');
    $icon    = (string)($opts['icon'] ?? '');
    $url     = (string)($opts['url'] ?? '');
    $link    = (string)($opts['link'] ?? '');
    $html = '<div class="jhd-section-head">';
    $html .= '<div>';
    if ($eyebrow !== '') $html .= '<span class="jhd-eyebrow">' . sanitize($eyebrow) . '</span>';
    $html .= '<h2' . ($titleId !== '' ? ' id="' . sanitize($titleId) . '"' : '') . '>';
    if ($icon !== '') $html .= '<i class="bi ' . sanitize($icon) . '" aria-hidden="true"></i>';
    $html .= sanitize($title) . '</h2>'
        . '<div class="jhd-rule" aria-hidden="true"></div>'
        . '</div>';
    if ($url !== '' && $link !== '') {
        $html .= '<a class="jhd-section-link" href="' . sanitize($url) . '">' . sanitize($link)
              . ' <i class="bi bi-arrow-left" aria-hidden="true"></i></a>';
    }
    return $html . '</div>';
}

/** سرصفحهٔ صفحه‌های داخلی: برچسب، عنوان، توضیح کوتاه و در صورت نیاز دکمه‌ها. */
function jhd_page_head(array $opts): string {
    $eyebrow = (string)($opts['eyebrow'] ?? '');
    $title   = (string)($opts['title'] ?? '');
    $icon    = (string)($opts['icon'] ?? '');
    $lead    = (string)($opts['lead'] ?? '');
    $actions = (string)($opts['actions'] ?? '');
    $html = '<div class="jhd-page-head">';
    if ($eyebrow !== '') $html .= '<span class="jhd-eyebrow">' . sanitize($eyebrow) . '</span>';
    $html .= '<h1 class="jhd-page-title">';
    if ($icon !== '') $html .= '<i class="bi ' . sanitize($icon) . '" aria-hidden="true"></i>';
    $html .= sanitize($title) . '</h1>'
        . '<div class="jhd-rule" aria-hidden="true"></div>';
    if ($lead !== '') $html .= '<p class="jhd-page-lead">' . sanitize($lead) . '</p>';
    if ($actions !== '') $html .= '<div class="d-flex flex-wrap gap-2 mt-3">' . $actions . '</div>';
    return $html . '</div>';
}

/** نوار ابزار فهرست: جستجو + چیپ‌های فیلتر در یک ردیف فشرده. */
function jhd_listing_toolbar(array $opts): string {
    $searchAction = (string)($opts['search_action'] ?? '');
    $placeholder = (string)($opts['placeholder'] ?? 'جستجو...');
    $value = (string)($opts['value'] ?? '');
    $chips = (string)($opts['chips'] ?? '');
    $extra = (string)($opts['extra'] ?? '');
    $html = '<div class="jhd-toolbar">';
    if ($searchAction !== '') {
        $html .= '<form method="get" class="jhd-search-inline" role="search" action="' . sanitize($searchAction) . '">'
            . formRouteFields((string)($opts['route'] ?? ''))
            . '<label class="visually-hidden" for="jhd-list-search">جستجو</label>'
            . '<input id="jhd-list-search" type="search" name="q" maxlength="200" placeholder="' . sanitize($placeholder) . '" value="' . sanitize($value) . '">'
            . '<button type="submit" aria-label="جستجو"><i class="bi bi-search"></i></button>'
            . '</form>';
    }
    if ($chips !== '') $html .= '<nav class="jhd-cat-strip mb-0" aria-label="فیلترها">' . $chips . '</nav>';
    if ($extra !== '') $html .= $extra;
    return $html . '</div>';
}
