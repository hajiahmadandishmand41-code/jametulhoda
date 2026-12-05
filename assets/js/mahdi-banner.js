/**
 * mahdi-banner.js — کنترل‌گر کوچک اسلایدر مهدوی (بدون وابستگی).
 * تعویض خودکار + فلش/نقطه + کشیدن انگشت؛ مکث روی هاور/فوکوس، تب پنهان و
 * وقتی بنر بیرون دید است. با prefers-reduced-motion تعویض خودکار خاموش می‌شود.
 */
(() => {
  'use strict';
  const root = document.getElementById('mahdi-banner');
  if (!root) return;

  const slides = Array.from(root.querySelectorAll('.jhd-mahdi__slide'));
  const dots = Array.from(root.querySelectorAll('[data-mahdi-dot]'));
  const current = root.querySelector('[data-mahdi-current]');
  if (slides.length < 2) return;

  const interval = Math.max(4, Number(root.dataset.interval) || 7) * 1000;
  const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
  const fa = n => String(n).replace(/\d/g, d => '۰۱۲۳۴۵۶۷۸۹'[d]);
  let index = 0;
  let timer = null;
  let hovered = false;
  let inView = true;

  const show = next => {
    index = (next + slides.length) % slides.length;
    slides.forEach((slide, i) => {
      const active = i === index;
      slide.classList.toggle('is-active', active);
      if (active) slide.removeAttribute('aria-hidden');
      else slide.setAttribute('aria-hidden', 'true');
    });
    dots.forEach((dot, i) => {
      const active = i === index;
      dot.classList.toggle('is-active', active);
      dot.setAttribute('aria-selected', active ? 'true' : 'false');
      // راه‌اندازی دوبارهٔ انیمیشن پیشرفتِ نقطهٔ فعال.
      const fill = dot.querySelector('.jhd-mahdi__dot-fill');
      if (active && fill) { fill.style.animation = 'none'; void fill.offsetWidth; fill.style.animation = ''; }
    });
    if (current) current.textContent = fa(index + 1);
  };

  const stop = () => { if (timer) { clearTimeout(timer); timer = null; } root.classList.add('is-paused'); };
  const play = () => {
    // مکث واقعی (هاور/فوکوس، تب پنهان، بیرون دید، کاهش حرکت) همیشه برنده است؛
    // فراخوانی‌های دیرهنگام (مثلاً IntersectionObserver) نباید نشان مکث را پاک کنند.
    if (reduceMotion.matches || hovered || document.hidden || !inView) { stop(); return; }
    root.classList.remove('is-paused');
    if (timer) return;
    timer = setTimeout(() => { timer = null; show(index + 1); play(); }, interval);
  };
  const restart = () => { if (timer) { clearTimeout(timer); timer = null; } play(); };
  const go = next => { show(next); restart(); };

  root.querySelector('[data-mahdi-prev]')?.addEventListener('click', () => go(index - 1));
  root.querySelector('[data-mahdi-next]')?.addEventListener('click', () => go(index + 1));
  dots.forEach(dot => dot.addEventListener('click', () => go(Number(dot.dataset.mahdiDot) || 0)));

  // مکث روی هاور و فوکوس کیبورد.
  root.addEventListener('pointerenter', () => { hovered = true; stop(); });
  root.addEventListener('pointerleave', () => { hovered = false; play(); });
  root.addEventListener('focusin', () => { hovered = true; stop(); });
  root.addEventListener('focusout', event => {
    if (!root.contains(event.relatedTarget)) { hovered = false; play(); }
  });
  root.addEventListener('keydown', event => {
    if (event.key === 'ArrowLeft') { event.preventDefault(); go(index + 1); }
    if (event.key === 'ArrowRight') { event.preventDefault(); go(index - 1); }
  });

  // کشیدن انگشت (swipe) — راست‌چین: کشیدن به چپ = اسلاید بعدی.
  let startX = null;
  root.addEventListener('pointerdown', event => { startX = event.clientX; }, { passive: true });
  root.addEventListener('pointerup', event => {
    if (startX === null) return;
    const delta = event.clientX - startX;
    startX = null;
    if (Math.abs(delta) > 48) go(index + (delta < 0 ? 1 : -1));
  }, { passive: true });

  document.addEventListener('visibilitychange', () => { document.hidden ? stop() : play(); });
  if ('IntersectionObserver' in window) {
    new IntersectionObserver(entries => {
      inView = entries[0].isIntersecting;
      inView ? play() : stop();
    }, { threshold: 0.25 }).observe(root);
  }
  reduceMotion.addEventListener?.('change', () => { stop(); play(); });

  play();
})();
