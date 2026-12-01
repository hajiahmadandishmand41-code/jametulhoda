(function () {
  'use strict';

  const prose = document.querySelector('.jhd-public-site .jhd-article > .jhd-prose');
  if (!prose || !document.body) return;

  const progress = document.createElement('div');
  progress.className = 'jhd-reading-progress';
  progress.setAttribute('role', 'progressbar');
  progress.setAttribute('aria-label', 'پیشرفت مطالعه');
  progress.setAttribute('aria-valuemin', '0');
  progress.setAttribute('aria-valuemax', '100');
  progress.setAttribute('aria-valuenow', '0');

  const fill = document.createElement('span');
  fill.className = 'jhd-reading-progress__fill';
  progress.appendChild(fill);
  document.body.appendChild(progress);

  let framePending = false;
  const update = function () {
    framePending = false;
    const articleTop = prose.getBoundingClientRect().top + window.scrollY;
    const travel = Math.max(1, prose.offsetHeight - window.innerHeight);
    const current = window.scrollY - articleTop;
    const percent = Math.max(0, Math.min(100, Math.round((current / travel) * 100)));
    fill.style.transform = 'scaleX(' + (percent / 100) + ')';
    progress.setAttribute('aria-valuenow', String(percent));
  };

  const scheduleUpdate = function () {
    if (framePending) return;
    framePending = true;
    window.requestAnimationFrame(update);
  };

  window.addEventListener('scroll', scheduleUpdate, { passive: true });
  window.addEventListener('resize', scheduleUpdate, { passive: true });
  update();
})();
