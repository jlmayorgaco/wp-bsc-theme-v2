(function () {
  'use strict';

  // Enqueued only for a verified account. Never read contact fields from the form.
  var timer = null;
  function queueCapture() {
    window.clearTimeout(timer);
    timer = window.setTimeout(function () {
      if (!window.bsc_ajax?.ajax_url || !document.querySelector('form[name="checkout"]')) return;

      var body = new URLSearchParams({
        action: 'bsc_capture_abandoned_cart',
        nonce: window.bsc_ajax.nonce || '',
      });
      window.fetch(window.bsc_ajax.ajax_url, {
        method: 'POST',
        credentials: 'same-origin',
        body: body,
      }).catch(function () {
        // Checkout does not depend on the optional reminder.
      });
    }, 900);
  }

  document.addEventListener('DOMContentLoaded', queueCapture);
  window.bscCaptureAbandonedCart = queueCapture;
}());
