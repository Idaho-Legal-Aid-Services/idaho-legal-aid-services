/**
 * @file
 * Sends a GA4 `phone_click` event when a visitor clicks a tel: link.
 *
 * One delegated listener on the document covers links rendered by Twig,
 * by editors in body text, and by JavaScript (donation inquiry). It never
 * changes how the link behaves.
 *
 * Two kinds of click are never reported, so that no third party learns a
 * visitor reached for crisis help:
 *  - any tel: link inside the site assistant (floating widget or the
 *    /assistant page), whatever the number;
 *  - any crisis or emergency number, wherever it appears on the site.
 *
 * `gtag` is defined by an inline script at the end of <body> in
 * templates/page/html.html.twig, after this file runs, and only on the live
 * environment. It is therefore looked up at click time; where it is absent
 * the click is simply not reported.
 */

(function () {
  'use strict';

  // Roots owned by ilas_site_assistant: the floating widget container
  // (assistant-widget.js, createWidget) and the /assistant page
  // (assistant-page.html.twig).
  var ASSISTANT_ROOTS = '#ilas-assistant-widget-container, #ilas-assistant-page';

  // Digits only, without a leading country code: 988 Suicide & Crisis
  // Lifeline, 911, National Domestic Violence Hotline, Idaho child protection
  // line. Keep in step with the tel: links in the assistant's
  // SafetyResponseTemplates.php.
  var CRISIS_NUMBERS = ['988', '911', '8007997233', '8555525437'];

  function isCrisisNumber(href) {
    var digits = String(href || '').replace(/\D/g, '');
    if (digits.length === 11 && digits.charAt(0) === '1') {
      digits = digits.slice(1);
    }
    return CRISIS_NUMBERS.indexOf(digits) !== -1;
  }

  // Capture phase, so a handler that stops propagation cannot hide the click.
  document.addEventListener('click', function (event) {
    var target = event.target;
    if (!target || typeof target.closest !== 'function') {
      return;
    }

    var link = target.closest('a[href^="tel:"]');
    if (!link) {
      return;
    }

    var href = link.getAttribute('href');
    if (isCrisisNumber(href) || link.closest(ASSISTANT_ROOTS)) {
      return;
    }

    if (typeof window.gtag !== 'function') {
      return;
    }

    window.gtag('event', 'phone_click', {
      link_url: href
    });
  }, true);

})();
