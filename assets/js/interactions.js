/**
 * interactions.js — لایک و نظرات صفحات عمومی (بدون هیچ کتابخانهٔ خارجی)
 *
 * اصول:
 *   • پیشرفت تدریجی (progressive enhancement): اگر JS اجرا نشود، دکمهٔ لایک
 *     مهمان به صفحهٔ ورود می‌رود، نظرات قابل خواندن‌اند و فرم واقعی وجود دارد.
 *   • هیچ محتوایی از کاربر با innerHTML درج نمی‌شود؛ مارک‌آپ نظر همیشه از سرور
 *     (escape‌شده) می‌آید و همین‌جا insertAdjacentHTML می‌شود.
 *   • شمارنده‌ها فقط از پاسخ سرور به‌روز می‌شوند؛ هیچ افزایش خوش‌بینانه‌ای که با
 *     دیتابیس اختلاف پیدا کند ذخیره نمی‌گردد (لایک ابتدا تغییر ظاهری می‌گیرد،
 *     ولی با پاسخ سرور تثبیت یا برگشت داده می‌شود).
 */
(function () {
  'use strict';

  var FA = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];

  function faDigits(value) {
    return String(value).replace(/[0-9]/g, function (d) { return FA[Number(d)]; });
  }

  function countLabel(number) {
    var n = Math.max(0, Number(number) || 0);
    var grouped = n.toLocaleString('en-US').replace(/,/g, '٬');
    return faDigits(grouped);
  }

  function initRoot(root) {
    if (!root || root.dataset.jhdReady === '1') return;
    root.dataset.jhdReady = '1';

    var likeBtn = root.querySelector('[data-like-button]');
    var likeCountEls = root.querySelectorAll('[data-like-count]');
    var commentCountEls = root.querySelectorAll('[data-comment-count], [data-comment-count-head]');
    var commentsBtn = root.querySelector('[data-comments-toggle]');
    var panel = root.querySelector('[data-comments-panel]');
    var form = root.querySelector('[data-comment-form]');
    var statusEl = root.querySelector('[data-engage-status]');
    var list = root.querySelector('[data-comment-list]');
    var emptyEl = root.querySelector('[data-comments-empty]');
    var moreBtn = root.querySelector('[data-load-more]');
    var summary = root.querySelector('[data-engage-summary]');
    var shareBtn = root.querySelector('[data-share-button]');
    var shareStatus = root.querySelector('[data-share-status]');
    var page = 1;
    var loadingMore = false;

    var csrf = root.dataset.csrf || '';
    var likeUrl = root.dataset.likeUrl || '';
    var commentsUrl = root.dataset.commentsUrl || '';
    var refType = root.dataset.refType || '';
    var refId = root.dataset.refId || '';
    var loginUrl = root.dataset.loginUrl || '';
    var allowReplies = root.dataset.allowReplies === '1';
    var perPage = parseInt(root.dataset.perPage || '5', 10) || 5;

    function setStatus(message, kind) {
      if (!statusEl) return;
      statusEl.textContent = message || '';
      statusEl.classList.toggle('is-error', kind === 'error');
      statusEl.classList.toggle('is-ok', kind === 'ok');
    }

    function setCounts(data) {
      if (!data) return;
      if (typeof data.like_count !== 'undefined') {
        likeCountEls.forEach(function (el) { el.textContent = countLabel(data.like_count); });
        var summaryLikes = summary ? summary.querySelector('[data-summary-likes]') : null;
        if (summaryLikes) {
          summaryLikes.innerHTML = '<i class="bi bi-hand-thumbs-up-fill" aria-hidden="true"></i> ' + countLabel(data.like_count) + ' نفر پسندیدند';
          summaryLikes.hidden = Number(data.like_count) < 1;
        }
      }
      if (typeof data.comment_count !== 'undefined') {
        commentCountEls.forEach(function (el) { el.textContent = countLabel(data.comment_count); });
        var summaryComments = summary ? summary.querySelector('[data-summary-comments]') : null;
        if (summaryComments) {
          summaryComments.textContent = countLabel(data.comment_count) + ' نظر';
          summaryComments.hidden = Number(data.comment_count) < 1;
        }
      }
    }

    async function request(url, options) {
      options = options || {};
      var headers = {
        'Accept': 'application/json',
        'X-Requested-With': 'fetch'
      };
      var encoded = null;
      if (options.body) {
        // فرم‌کدگذاری، نه JSON: با میزبان‌های ساده و پروکسی‌ها سازگارتر است و
        // همان بدنهٔ $_POST را می‌سازد. فیلدهای خالی/null فرستاده نمی‌شوند.
        encoded = new URLSearchParams();
        Object.keys(options.body).forEach(function (key) {
          var value = options.body[key];
          if (value === null || typeof value === 'undefined') return;
          encoded.append(key, String(value));
        });
        headers['Content-Type'] = 'application/x-www-form-urlencoded;charset=UTF-8';
      }
      if (csrf) headers['X-CSRF-Token'] = csrf;
      var response;
      try {
        response = await fetch(url, {
          method: options.method || 'GET',
          credentials: 'same-origin',
          headers: headers,
          body: encoded ? encoded.toString() : undefined
        });
      } catch (networkError) {
        var offline = new Error('اتصال برقرار نشد. اینترنت خود را بررسی کنید.');
        offline.code = 'network';
        throw offline;
      }
      var data = null;
      try { data = await response.json(); } catch (parseError) { data = null; }
      if (!response.ok || !data || data.ok !== true) {
        var error = new Error((data && data.error) || 'درخواست انجام نشد. دوباره تلاش کنید.');
        error.status = response.status;
        error.code = data && data.code ? data.code : '';
        throw error;
      }
      return data.data || {};
    }

    function handleError(error) {
      if (error && error.code === 'invalid_csrf') {
        setStatus('نشست شما منقضی شده است. صفحه را تازه کنید.', 'error');
        return;
      }
      if (error && error.status === 401) {
        setStatus('برای این کار باید وارد حساب کاربری شوید.', 'error');
        return;
      }
      setStatus((error && error.message) || 'خطایی رخ داد. دوباره تلاش کنید.', 'error');
    }

    // ── لایک ──────────────────────────────────────────────────────────────
    if (likeBtn && likeUrl) {
      likeBtn.addEventListener('click', async function () {
        if (likeBtn.dataset.busy === '1') return;
        if (!root.dataset.loggedIn || root.dataset.loggedIn === '0') {
          window.location.href = loginUrl;
          return;
        }
        likeBtn.dataset.busy = '1';
        likeBtn.classList.add('is-busy');
        var wasLiked = likeBtn.classList.contains('is-liked');
        var label = likeBtn.querySelector('[data-like-label]');
        var icon = likeBtn.querySelector('.jhd-reaction__icon i');

        // تغییر ظاهری فوری (با پاسخ سرور تأیید/برگشت می‌شود).
        likeBtn.classList.toggle('is-liked', !wasLiked);
        likeBtn.setAttribute('aria-pressed', wasLiked ? 'false' : 'true');
        if (label) label.textContent = wasLiked ? 'پسندیدن' : 'پسندیدید';
        if (icon) icon.className = 'bi ' + (wasLiked ? 'bi-hand-thumbs-up' : 'bi-hand-thumbs-up-fill');
        setStatus('', '');

        try {
          var data = await request(likeUrl, {
            method: 'POST',
            body: { ref_type: refType, ref_id: refId, action: wasLiked ? 'unlike' : 'like' }
          });
          setCounts(data);
        } catch (error) {
          // برگشت به وضعیت واقعی دیتابیس
          likeBtn.classList.toggle('is-liked', wasLiked);
          likeBtn.setAttribute('aria-pressed', wasLiked ? 'true' : 'false');
          if (label) label.textContent = wasLiked ? 'پسندیدید' : 'پسندیدن';
          if (icon) icon.className = 'bi ' + (wasLiked ? 'bi-hand-thumbs-up-fill' : 'bi-hand-thumbs-up');
          handleError(error);
        } finally {
          likeBtn.dataset.busy = '0';
          likeBtn.classList.remove('is-busy');
        }
      });
    }

    // ── باز/بستن بخش نظرات ────────────────────────────────────────────────
    if (commentsBtn && panel) {
      commentsBtn.addEventListener('click', function () {
        var open = commentsBtn.getAttribute('aria-expanded') === 'true';
        if (open) {
          panel.hidden = true;
          commentsBtn.setAttribute('aria-expanded', 'false');
        } else {
          panel.hidden = false;
          commentsBtn.setAttribute('aria-expanded', 'true');
        }
      });
    }

    // ── فرم نظر ───────────────────────────────────────────────────────────
    var input = form ? form.querySelector('[data-comment-input]') : null;
    var submit = form ? form.querySelector('[data-comment-submit]') : null;
    var hint = form ? form.querySelector('[data-comment-hint]') : null;
    var parentInput = form ? form.querySelector('[data-comment-parent]') : null;
    var replyChip = form ? form.querySelector('[data-reply-chip]') : null;
    var replyNameEl = form ? form.querySelector('[data-reply-name]') : null;
    var maxLength = input ? parseInt(input.getAttribute('maxlength') || '1500', 10) : 1500;

    function refreshSubmitState() {
      if (!input || !submit) return;
      var value = input.value.trim();
      submit.disabled = value.length < 2 || value.length > maxLength;
      if (hint) {
        var remaining = maxLength - value.length;
        hint.textContent = remaining < 200 ? 'باقی‌مانده: ' + countLabel(Math.max(0, remaining)) + ' نویسه' : 'حداکثر ' + countLabel(maxLength) + ' نویسه';
        hint.classList.toggle('is-warn', remaining < 0);
      }
    }

    function autoGrow() {
      if (!input) return;
      input.style.height = 'auto';
      input.style.height = Math.min(200, Math.max(44, input.scrollHeight)) + 'px';
    }

    function clearReply() {
      if (parentInput) parentInput.value = '';
      if (replyChip) replyChip.hidden = true;
    }

    if (input) {
      input.addEventListener('input', function () { refreshSubmitState(); autoGrow(); });
      refreshSubmitState();
    }

    // The cancel control is inside the form, not inside the comment list.
    if (replyChip) {
      replyChip.addEventListener('click', function (event) {
        if (event.target.closest('[data-cancel-reply]')) clearReply();
      });
    }

    if (form) {
      form.addEventListener('submit', async function (event) {
        event.preventDefault();
        if (!input || !submit) return;
        var body = input.value.trim();
        if (body.length < 2) {
          setStatus('متن نظر خیلی کوتاه است.', 'error');
          input.focus();
          return;
        }
        if (body.length > maxLength) {
          setStatus('متن نظر بیش از حد طولانی است.', 'error');
          return;
        }
        submit.disabled = true;
        submit.classList.add('is-busy');
        var original = submit.innerHTML;
        submit.innerHTML = '<span class="jhd-spinner" aria-hidden="true"></span> ارسال…';
        setStatus('', '');

        try {
          var data = await request(commentsUrl, {
            method: 'POST',
            body: {
              ref_type: refType,
              ref_id: refId,
              body: body,
              parent_id: parentInput && parentInput.value ? parentInput.value : null,
              website: (form.querySelector('input[name="website"]') || {}).value || ''
            }
          });

          var parentId = data.parent_id ? String(data.parent_id) : '';
          var html = data.html || '';
          if (parentId && list) {
            var replies = list.querySelector('[data-replies-for="' + parentId + '"]');
            if (replies && html) {
              replies.insertAdjacentHTML('beforeend', html);
            } else if (html) {
              // والد در صفحهٔ جاری نیست: صفحهٔ اول را از نو می‌گیریم.
              await reloadFirstPage();
            }
          } else if (list && html) {
            list.insertAdjacentHTML('afterbegin', html);
          }
          if (emptyEl) emptyEl.hidden = true;
          setCounts(data);
          setStatus(data.message || 'نظر شما ثبت شد.', 'ok');
          input.value = '';
          clearReply();
          autoGrow();
          refreshSubmitState();
        } catch (error) {
          handleError(error);
        } finally {
          submit.classList.remove('is-busy');
          submit.innerHTML = original;
          refreshSubmitState();
        }
      });
    }

    // ── پاسخ به نظر ───────────────────────────────────────────────────────
    if (list && allowReplies) {
      list.addEventListener('click', function (event) {
        var replyButton = event.target.closest('[data-reply-to]');
        if (replyButton) {
          if (!form) { window.location.href = loginUrl; return; }
          if (parentInput) parentInput.value = replyButton.getAttribute('data-reply-to') || '';
          if (replyNameEl) replyNameEl.textContent = replyButton.getAttribute('data-reply-name') || '';
          if (replyChip) replyChip.hidden = false;
          if (panel) panel.hidden = false;
          if (commentsBtn) commentsBtn.setAttribute('aria-expanded', 'true');
          if (input) { input.focus(); }
          return;
        }

        var del = event.target.closest('[data-delete-comment]');
        if (del) { deleteComment(del.getAttribute('data-delete-comment'), del); }
      });
    }

    async function deleteComment(id, trigger) {
      if (!id) return;
      if (!window.confirm('این نظر حذف شود؟')) return;
      if (trigger) trigger.disabled = true;
      try {
        var data = await request(commentsUrl, {
          method: 'POST',
          body: { action: 'delete', comment_id: id, ref_type: refType, ref_id: refId }
        });
        var node = document.getElementById('comment-' + id);
        if (node) node.remove();
        setCounts(data);
        setStatus('نظر حذف شد.', 'ok');
        if (list && !list.querySelector('.jhd-comment') && emptyEl) emptyEl.hidden = false;
      } catch (error) {
        handleError(error);
      } finally {
        if (trigger) trigger.disabled = false;
      }
    }

    async function loadPage(targetPage, replace) {
      var data = await request(commentsUrl + (commentsUrl.indexOf('?') === -1 ? '?' : '&') +
        'ref_type=' + encodeURIComponent(refType) +
        '&ref_id=' + encodeURIComponent(refId) +
        '&page=' + targetPage +
        '&per_page=' + perPage);
      if (list) {
        if (replace) {
          list.innerHTML = data.items_html || '';
        } else {
          list.insertAdjacentHTML('beforeend', data.items_html || '');
        }
      }
      page = targetPage;
      if (moreBtn) moreBtn.hidden = !data.has_more;
      if (emptyEl) emptyEl.hidden = !!(list && list.querySelector('.jhd-comment'));
      setCounts(data);
      return data;
    }

    async function reloadFirstPage() {
      try { await loadPage(1, true); } catch (error) { handleError(error); }
    }

    if (moreBtn) {
      moreBtn.addEventListener('click', async function () {
        if (loadingMore) return;
        loadingMore = true;
        moreBtn.disabled = true;
        var original = moreBtn.textContent;
        moreBtn.textContent = 'در حال بارگذاری…';
        try {
          await loadPage(page + 1, false);
        } catch (error) {
          handleError(error);
        } finally {
          loadingMore = false;
          moreBtn.disabled = false;
          moreBtn.textContent = original;
        }
      });
    }

    // ── اشتراک‌گذاری ──────────────────────────────────────────────────────
    if (shareBtn) {
      shareBtn.addEventListener('click', async function () {
        var shareUrl = root.dataset.shareUrl || window.location.href;
        var shareTitle = root.dataset.shareTitle || document.title;
        try {
          if (navigator.share) {
            await navigator.share({ title: shareTitle, url: shareUrl });
            return;
          }
          if (navigator.clipboard && navigator.clipboard.writeText) {
            await navigator.clipboard.writeText(shareUrl);
            if (shareStatus) { shareStatus.textContent = 'نشانی مطلب کپی شد.'; shareStatus.hidden = false; }
            return;
          }
          throw new Error('clipboard');
        } catch (error) {
          if (error && error.name === 'AbortError') return;
          if (shareStatus) { shareStatus.textContent = 'کپی نشانی ممکن نشد؛ آن را از نوار نشانی مرورگر بردارید.'; shareStatus.hidden = false; }
        }
      });
    }
  }

  function boot() {
    document.querySelectorAll('[data-jhd-engage]').forEach(initRoot);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
})();
