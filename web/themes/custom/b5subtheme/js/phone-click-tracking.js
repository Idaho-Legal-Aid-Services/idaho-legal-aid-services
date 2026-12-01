/**
 * @file
 * Sends a GA4 `phone_click` event when a visitor clicks any tel: link.
 *
 * One delegated listener on the document covers links rendered by Twig,
 * by editors in body text, and by JavaScript (assistant widget, donation
 * inquiry). It never changes how the link behaves.
 *
 * `gtag` is defined by an inline script at the end of <body> in
 * templates/page/html.html.twig, after this file runs, and only on the live
 * environment. It is therefore looked up at click time; where it is absent
 * the click is simply not reported.
 */

(function () {
  'use strict';

  // Capture phase, so a handler that stops propagation cannot hide the click.
  document.addEventListener('click', function (event) {
    var target = event.target;
    if (!target || typeof target.closest !== 'function') {
      return;
    }

    var link = target.closest('a[href^="tel:"]');
    if (!link || typeof window.gtag !== 'function') {
      return;
    }

    window.gtag('event', 'phone_click', {
      link_url: link.getAttribute('href')
    });
  }, true);

})();
