/**
 * reels.js — نوار ویدیوهای کوتاه (ریلز) صفحهٔ اصلی.
 *
 * رفتار، الهام‌گرفته از ریلز شبکه‌های اجتماعی و سازگار با قواعد مرورگرها:
 *  - پیش‌نمایش بی‌صدا فقط برای کارتی که در دید است (IntersectionObserver).
 *  - دکمهٔ پخش روی هر قاب، پخش/توقف را در همان‌جا کنترل می‌کند؛ پخشِ با
 *    صدا فقط با کلیک کاربر (user gesture) انجام می‌شود.
 *  - با prefers-reduced-motion یا Data Saver مرورگر، هیچ پخش خودکاری
 *    انجام نمی‌شود.
 *  - دکمه‌های قبلی/بعدی و کلیدهای جهت‌دار برای پیمایش نوار (RTL-aware).
 */
(function () {
  'use strict';

  var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var saveData = !!(navigator.connection && navigator.connection.saveData);
  var autoplayAllowed = !reduceMotion && !saveData;

  function initReels(root) {
    var track = root.querySelector('[data-jhd-reels-track]');
    if (!track) return;
    var items = Array.prototype.slice.call(track.querySelectorAll('.jhd-reels__item'));
    if (!items.length) return;
    var prevBtn = root.querySelector('[data-jhd-reels-prev]');
    var nextBtn = root.querySelector('[data-jhd-reels-next]');
    var isRtl = getComputedStyle(track).direction === 'rtl';

    function cards() {
      return items.map(function (item) { return item.querySelector('.jhd-reel-card'); }).filter(Boolean);
    }

    function videoOf(card) { return card ? card.querySelector('[data-jhd-reel-video]') : null; }

    function pauseAll(except) {
      cards().forEach(function (card) {
        if (card === except) return;
        var video = videoOf(card);
        if (video && !video.paused) video.pause();
        card.classList.remove('is-playing');
        var toggle = card.querySelector('[data-jhd-reel-toggle]');
        if (toggle) toggle.setAttribute('aria-pressed', 'false');
      });
    }

    // ── پیش‌نمایش خودکارِ بی‌صدای کارت دیده‌شده ─────────────────────────────
    if (autoplayAllowed && 'IntersectionObserver' in window) {
      var observer = new IntersectionObserver(function (entries) {
        entries.forEach(function (entry) {
          var card = entry.target.querySelector('.jhd-reel-card');
          var video = videoOf(card);
          if (!video) return;
          if (entry.isIntersecting && entry.intersectionRatio >= 0.6) {
            pauseAll(card);
            if (video.paused) {
              video.muted = true;
              var playPromise = video.play();
              if (playPromise && playPromise.catch) playPromise.catch(function () {});
            }
            card.classList.add('is-playing');
          } else if (!video.paused && video.muted) {
            video.pause();
            card.classList.remove('is-playing');
          }
        });
      }, { threshold: [0, 0.6, 1] });
      items.forEach(function (item) { observer.observe(item); });
    }

    // ── دکمهٔ پخش/توقف روی قاب (پخشِ با صدا فقط با کلیک کاربر) ──────────────
    track.addEventListener('click', function (event) {
      var toggle = event.target.closest ? event.target.closest('[data-jhd-reel-toggle]') : null;
      if (!toggle) return;
      event.preventDefault();
      var card = toggle.closest('.jhd-reel-card');
      var video = videoOf(card);
      if (!video) return;
      if (video.paused) {
        pauseAll(card);
        video.muted = false;
        var playPromise = video.play();
        if (playPromise && playPromise.catch) playPromise.catch(function () {
          video.muted = true; // مرورگر اجازهٔ صدا نداد — بی‌صدا ادامه بده
          video.play().catch(function () {});
        });
        card.classList.add('is-playing');
        toggle.setAttribute('aria-pressed', 'true');
      } else {
        video.pause();
        card.classList.remove('is-playing');
        toggle.setAttribute('aria-pressed', 'false');
      }
    });

    // ── پیمایش نوار (RTL-aware) ─────────────────────────────────────────────
    function scrollStep() {
      var first = items[0];
      var width = first ? first.getBoundingClientRect().width : 240;
      return Math.max(width * 2, track.clientWidth * 0.8);
    }

    function atStart() { return Math.abs(track.scrollLeft) < 4; }
    function atEnd() {
      return Math.abs(track.scrollLeft) + track.clientWidth >= track.scrollWidth - 4;
    }

    function updateNav() {
      if (prevBtn) prevBtn.disabled = atStart();
      if (nextBtn) nextBtn.disabled = atEnd();
    }

    function nudge(direction) {
      // direction: +1 به سمت انتهای نوار («بعدی»)، -1 به سمت ابتدا («قبلی»).
      // در RTL انتهای نوار سمت چپ است؛ مدرن‌ترین مرورگرها scrollLeft را در RTL
      // منفی می‌دهند، پس علامت جهتِ نوشتن را در ضریب لحاظ می‌کنیم.
      var delta = scrollStep() * direction * (isRtl ? -1 : 1);
      track.scrollBy({ left: delta, behavior: reduceMotion ? 'auto' : 'smooth' });
    }

    if (prevBtn) prevBtn.addEventListener('click', function () { nudge(-1); });
    if (nextBtn) nextBtn.addEventListener('click', function () { nudge(1); });
    track.addEventListener('scroll', updateNav, { passive: true });
    window.addEventListener('resize', updateNav);
    updateNav();

    // ── کلیدهای جهت‌دار روی نوار ───────────────────────────────────────────
    track.addEventListener('keydown', function (event) {
      if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
      event.preventDefault();
      // فلش چپ/راست دقیقاً به همان سمتی می‌رود که کاربر می‌بیند.
      nudge((event.key === 'ArrowLeft') === isRtl ? 1 : -1);
    });

    // ── هنگام پنهان‌شدن صفحه، همه چیز متوقف می‌شود ────────────────────────
    document.addEventListener('visibilitychange', function () {
      if (document.hidden) pauseAll(null);
    });
  }

  function boot() {
    Array.prototype.forEach.call(document.querySelectorAll('[data-jhd-reels]'), initReels);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
})();
