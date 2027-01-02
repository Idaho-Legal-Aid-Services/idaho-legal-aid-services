/**
 * @file
 * Makes the site's exit links leave without a trace in this tab.
 *
 * Any link with the `data-quick-exit` attribute is an exit link: the one in
 * the site header (templates/page/page.html.twig) and the one in Aila's chat
 * window (assistant-widget.js). Without JavaScript each is a plain link to
 * the same address.
 *
 * A click:
 *  1. tells the rest of the page with an `ilas:quick-exit` event, so the chat
 *     can drop its conversation and stop saving it;
 *  2. empties this tab's session storage, where the chat keeps its messages;
 *  3. blanks the page at once, because the next page can take seconds to
 *     arrive on a slow connection;
 *  4. replaces this page in the tab's history, so Back does not return to it.
 *
 * It cannot remove the pages visited before this one from the browser's
 * history, and nothing on the site may say that it does. Local storage is
 * left alone: unfinished job applications are kept there.
 */

(function () {
  'use strict';

  // Fixed here and not read from the link, so a changed link cannot send
  // someone elsewhere.
  var EXIT_URL = 'https://www.google.com/';

  function setPageHidden(hidden) {
    document.documentElement.style.visibility = hidden ? 'hidden' : '';
  }

  function leave() {
    // Nothing that goes wrong on the way may keep the visitor on the page.
    try {
      document.dispatchEvent(new CustomEvent('ilas:quick-exit'));
    } catch (e) {
      // Leave anyway.
    }

    try {
      window.sessionStorage.clear();
    } catch (e) {
      // Storage is blocked, so the chat saved nothing in it.
    }

    setPageHidden(true);
    window.location.replace(EXIT_URL);
  }

  // Capture phase, so a handler that stops propagation cannot block the exit.
  document.addEventListener('click', function (event) {
    var target = event.target;
    if (!target || typeof target.closest !== 'function' || !target.closest('[data-quick-exit]')) {
      return;
    }

    // Also for a click that would open a new tab: that would leave this page
    // open behind it.
    event.preventDefault();
    leave();
  }, true);

  // A page the browser kept in memory comes back as it was left: hidden.
  window.addEventListener('pageshow', function (event) {
    if (event.persisted) {
      setPageHidden(false);
    }
  });

})();
