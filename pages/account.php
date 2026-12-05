<?php
/**
 * account.php — حساب کاربری عضو سایت (نمای پروفایل)
 *
 * مدیران و مدیر ارشد همان حساب را دارند؛ برای آن‌ها میان‌بر پنل هم نمایش
 * داده می‌شود. این صفحه فقط اطلاعات خودِ کاربر را نشان می‌دهد و هیچ داده
 * حساسی (هش رمز، نسخهٔ احراز هویت) را بیرون نمی‌دهد.
 *
 * چیدمان: سربرگ هویت (آواتار + نام + نشان نقش)، شبکهٔ مشخصات با آیکن،
 * و کارت‌های دسترسی سریع — همه از توکن‌های سامانهٔ طراحی.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/member-auth.php';
startSecureSession();
requireMember();

$user = currentUser();
$isStaff = jhd_role_is_staff($user['role']);

$pageTitle = 'حساب کاربری';
$pageDesc = 'مدیریت حساب کاربری در مدرسه جامعه‌الهدی.';
$canonicalOverride = accountUrl();
$noindexSeo = true;

$displayName = $user['full_name'] !== '' ? $user['full_name'] : ($user['username'] !== '' ? $user['username'] : 'کاربر سایت');
// آواتار نوشتاری: حرف نخستِ دو واژهٔ اول نام (برای نام فارسی هم درست کار می‌کند).
$initials = '';
foreach (preg_split('/\s+/u', trim($displayName)) ?: [] as $word) {
    if ($word === '') continue;
    $initials .= mb_substr($word, 0, 1, 'UTF-8');
    if (mb_strlen($initials, 'UTF-8') >= 2) break;
}
if ($initials === '') $initials = 'ک';
$avatarUrl = $user['avatar'] !== '' ? imgUrl($user['avatar']) : '';
$memberSince = $user['created_at'] !== '' ? persianDate($user['created_at']) : '—';
$lastLogin = $user['last_login'] !== '' ? persianDate($user['last_login']) : '—';

require_once __DIR__ . '/../includes/header.php';
?>
<section class="jhd-account-page">
    <div class="container">
        <div class="jhd-account-card">
            <header class="jhd-account-hero">
                <span class="jhd-account-hero__pattern" aria-hidden="true"></span>
                <div class="jhd-account-hero__row">
                    <div class="jhd-account-avatar<?= $avatarUrl !== '' ? ' jhd-account-avatar--img' : '' ?>" aria-hidden="true">
                        <?php if ($avatarUrl !== ''): ?>
                        <img src="<?= sanitize($avatarUrl) ?>" alt="" width="96" height="96" loading="lazy" decoding="async">
                        <?php else: ?>
                        <span><?= sanitize($initials) ?></span>
                        <?php endif; ?>
                    </div>
                    <div class="jhd-account-id">
                        <span class="jhd-account-kicker"><i class="bi bi-person-badge" aria-hidden="true"></i> حساب کاربری</span>
                        <h1><?= sanitize($displayName) ?></h1>
                        <div class="jhd-account-badges">
                            <span class="jhd-account-role<?= $isStaff ? ' jhd-account-role--staff' : '' ?>">
                                <i class="bi <?= $isStaff ? 'bi-patch-check-fill' : 'bi-person-check' ?>" aria-hidden="true"></i>
                                <?= sanitize(jhd_role_label($user['role'])) ?>
                            </span>
                            <?php if ($user['username'] !== ''): ?>
                            <span class="jhd-account-handle" dir="ltr">@<?= sanitize($user['username']) ?></span>
                            <?php endif; ?>
                            <span class="jhd-account-since"><i class="bi bi-calendar3" aria-hidden="true"></i> عضویت از <?= sanitize($memberSince) ?></span>
                        </div>
                    </div>
                </div>
            </header>

            <div class="jhd-account-body">
                <p class="jhd-account-lead">
                    <?php if ($isStaff): ?>
                    این حساب دسترسی مدیریتی دارد؛ برای مدیریت محتوا و تنظیمات سایت وارد پنل شوید.
                    <?php else: ?>
                    این حساب مخصوص اعضای سایت است و به پنل مدیریت دسترسی ندارد.
                    <?php endif; ?>
                </p>

                <h2 class="jhd-account-heading"><i class="bi bi-person-lines-fill" aria-hidden="true"></i> مشخصات حساب</h2>
                <dl class="jhd-account-grid">
                    <div class="jhd-account-tile">
                        <span class="jhd-account-tile__icon"><i class="bi bi-person" aria-hidden="true"></i></span>
                        <dt>نام کامل</dt>
                        <dd><?= sanitize($user['full_name'] !== '' ? $user['full_name'] : '—') ?></dd>
                    </div>
                    <div class="jhd-account-tile">
                        <span class="jhd-account-tile__icon"><i class="bi bi-at" aria-hidden="true"></i></span>
                        <dt>نام کاربری</dt>
                        <dd<?= $user['username'] !== '' ? ' dir="ltr"' : '' ?>><?= sanitize($user['username'] !== '' ? $user['username'] : '—') ?></dd>
                    </div>
                    <div class="jhd-account-tile">
                        <span class="jhd-account-tile__icon"><i class="bi bi-patch-check" aria-hidden="true"></i></span>
                        <dt>نقش</dt>
                        <dd><?= sanitize(jhd_role_label($user['role'])) ?></dd>
                    </div>
                    <div class="jhd-account-tile">
                        <span class="jhd-account-tile__icon"><i class="bi bi-globe2" aria-hidden="true"></i></span>
                        <dt>کشور</dt>
                        <dd><?= sanitize($user['country'] !== '' ? $user['country'] : '—') ?></dd>
                    </div>
                    <div class="jhd-account-tile">
                        <span class="jhd-account-tile__icon"><i class="bi bi-telephone" aria-hidden="true"></i></span>
                        <dt>تلفن</dt>
                        <dd<?= $user['phone'] !== '' ? ' dir="ltr"' : '' ?>><?= sanitize($user['phone'] !== '' ? $user['phone'] : '—') ?></dd>
                    </div>
                    <div class="jhd-account-tile">
                        <span class="jhd-account-tile__icon"><i class="bi bi-envelope" aria-hidden="true"></i></span>
                        <dt>ایمیل</dt>
                        <dd<?= $user['email'] !== '' ? ' dir="ltr"' : '' ?>><?= sanitize($user['email'] !== '' ? $user['email'] : '—') ?></dd>
                    </div>
                    <div class="jhd-account-tile">
                        <span class="jhd-account-tile__icon"><i class="bi bi-calendar-plus" aria-hidden="true"></i></span>
                        <dt>تاریخ عضویت</dt>
                        <dd><?= sanitize($memberSince) ?></dd>
                    </div>
                    <div class="jhd-account-tile">
                        <span class="jhd-account-tile__icon"><i class="bi bi-clock-history" aria-hidden="true"></i></span>
                        <dt>آخرین ورود</dt>
                        <dd><?= sanitize($lastLogin) ?></dd>
                    </div>
                </dl>

                <h2 class="jhd-account-heading"><i class="bi bi-lightning-charge" aria-hidden="true"></i> دسترسی سریع</h2>
                <div class="jhd-account-actions">
                    <?php if ($isStaff): ?>
                    <a class="jhd-account-action jhd-account-action--primary" href="<?= adminDashboardUrl() ?>">
                        <span class="jhd-account-action__icon"><i class="bi bi-speedometer2" aria-hidden="true"></i></span>
                        <span class="jhd-account-action__copy"><strong>پنل مدیریت</strong><small>مدیریت محتوا، رسانه و تنظیمات سایت</small></span>
                        <i class="bi bi-chevron-left jhd-account-action__go" aria-hidden="true"></i>
                    </a>
                    <a class="jhd-account-action" href="<?= adminProfileUrl() ?>">
                        <span class="jhd-account-action__icon"><i class="bi bi-person-gear" aria-hidden="true"></i></span>
                        <span class="jhd-account-action__copy"><strong>ویرایش پروفایل</strong><small>نام، ایمیل و تصویر حساب</small></span>
                        <i class="bi bi-chevron-left jhd-account-action__go" aria-hidden="true"></i>
                    </a>
                    <?php endif; ?>
                    <a class="jhd-account-action" href="<?= url('password-change') ?>">
                        <span class="jhd-account-action__icon"><i class="bi bi-shield-lock" aria-hidden="true"></i></span>
                        <span class="jhd-account-action__copy"><strong>تغییر رمز عبور</strong><small>توصیه می‌شود رمز را دوره‌ای تازه کنید</small></span>
                        <i class="bi bi-chevron-left jhd-account-action__go" aria-hidden="true"></i>
                    </a>
                    <a class="jhd-account-action jhd-account-action--danger" href="<?= logoutUrl() ?>">
                        <span class="jhd-account-action__icon"><i class="bi bi-box-arrow-right" aria-hidden="true"></i></span>
                        <span class="jhd-account-action__copy"><strong>خروج از حساب</strong><small>پایان نشست روی این دستگاه</small></span>
                        <i class="bi bi-chevron-left jhd-account-action__go" aria-hidden="true"></i>
                    </a>
                </div>

                <p class="jhd-account-privacy"><i class="bi bi-shield-check" aria-hidden="true"></i> این اطلاعات فقط برای شما نمایش داده می‌شود و در هیچ صفحهٔ عمومی قابل مشاهده نیست.</p>
            </div>
        </div>
    </div>
</section>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
