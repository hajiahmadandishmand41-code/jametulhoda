/* Same-origin, one-request-per-page anonymous/registered browser tracking. */
(function () {
  'use strict';
  var script = document.querySelector('script[data-jhd-visitor-tracking]');
  var endpoint = script && script.getAttribute('data-endpoint');
  if (!endpoint || typeof window.fetch !== 'function') return;

  var path = window.location.pathname || '/';
  if (path.length > 255) path = path.slice(0, 255);
  var body = new URLSearchParams();
  body.set('path', path);

  window.fetch(endpoint, {
    method: 'POST',
    credentials: 'same-origin',
    cache: 'no-store',
    keepalive: true,
    referrerPolicy: 'same-origin',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
    body: body.toString()
  }).then(function (response) {
    // Consume the response body: an unread body on a no-store response keeps
    // the request in a "loading" state forever (it cannot be spooled to the
    // cache), stalling anything that waits for network idle. It is a few bytes.
    return response && response.text ? response.text() : null;
  }).catch(function () {
    // Analytics must never interrupt reading, authentication or navigation.
  });
})();
