(function () {
  'use strict';

  var analyticsConfig = window.bsc_analytics || {};

  var analyticsCookie = 'bsc_analytics_consent';
  var metaCookie = 'bsc_meta_consent';
  var purchaseConsentCookie = 'bsc_meta_purchase_consent';
  var analyticsOrderCookie = 'bsc_ga4_order_consent';
  var preferenceChange = 'bsc_cookie_preferences_changed';
  var preferenceMaxAge = 180 * 24 * 60 * 60;
  var measurementId = String(analyticsConfig.measurement_id || '');
  var sentEvents = new Set();

  function cookieValue(name) {
    var prefix = name + '=';
    var cookie = document.cookie.split(';').map(function (entry) { return entry.trim(); })
      .find(function (entry) { return entry.startsWith(prefix); });
    return cookie ? cookie.slice(prefix.length) : '';
  }

  function consentState(name) {
    var value = cookieValue(name);
    return value === 'granted' || value === 'denied' ? value : 'unknown';
  }

  function hasAnalyticsConsent() {
    return !analyticsConfig.consent_required || consentState(analyticsCookie) === 'granted';
  }

  function hasMetaConsent() {
    return consentState(metaCookie) === 'granted';
  }

  function analyticsPageUrl(value) {
    if (!value) return '';
    var url = new URL(value);
    // Keep campaign attribution while excluding recovery links, checkout credentials and form data.
    const privateLink = /\/(order-received|order-pay|reset-password|lost-password)\//.test(url.pathname)
      || ['key', 'bsc_recover_cart', 'bsc_wompi_transaction_id', 'transaction_id'].some(name => url.searchParams.has(name));
    for (const name of Array.from(url.searchParams.keys())) {
      if (privateLink || /^(?:_wpnonce|nonce|password|pass|email|billing_.+|shipping_.+|token|login|user_login|reset_key)$/i.test(name)) {
        url.searchParams.delete(name);
      }
    }
    if (privateLink) url.hash = '';
    return url.href;
  }

  function startAnalytics() {
    if (!/^G-[A-Z0-9]+$/.test(measurementId) || document.querySelector('script[data-bsc-ga4]')) return;

    window.dataLayer = window.dataLayer || [];
    window.gtag = window.gtag || function () { window.dataLayer.push(arguments); };
    window.gtag('js', new Date());
    window.gtag('config', measurementId, {
      page_location: analyticsPageUrl(window.location.href),
      page_referrer: analyticsPageUrl(document.referrer),
    });

    var script = document.createElement('script');
    script.async = true;
    script.src = 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(measurementId);
    script.setAttribute('data-bsc-ga4', '');
    document.head.appendChild(script);
  }

  function pushEcommerceEvent(eventName, ecommerce, key) {
    if (!hasAnalyticsConsent()) return;

    if (key) {
      if (sentEvents.has(key)) return;
      try { if (window.sessionStorage.getItem(key)) return; } catch (_error) { /* Storage may be blocked. */ }
    }

    try {
      if (measurementId) {
        startAnalytics();
        if (typeof window.gtag !== 'function') return;
        window.gtag('event', eventName, Object.assign({ send_to: measurementId }, ecommerce));
      } else {
        window.dataLayer = window.dataLayer || [];
        window.dataLayer.push({ ecommerce: null });
        window.dataLayer.push({ event: eventName, ecommerce: ecommerce || {} });
      }
    } catch (_error) {
      // An unavailable analytics tag must never interrupt checkout.
      return;
    }
    if (key) {
      sentEvents.add(key);
      try { window.sessionStorage.setItem(key, '1'); } catch (_error) { /* Storage may be blocked. */ }
    }
  }

  function readEventData(id) {
    var node = document.getElementById(id);
    if (!node) return null;
    try { return JSON.parse(node.textContent); } catch (_error) { return null; }
  }

  function trackCheckout(paymentType) {
    if (!hasAnalyticsConsent()) return;
    var data = readEventData('bsc-ga4-checkout');
    if (!data?.ecommerce?.items?.length) return;

    pushEcommerceEvent('begin_checkout', data.ecommerce, 'bsc_ga4_begin_' + data.cart);
    if (data.shipping_tier) {
      pushEcommerceEvent('add_shipping_info', Object.assign({ shipping_tier: data.shipping_tier }, data.ecommerce), 'bsc_ga4_shipping_' + data.cart);
    }
    if (paymentType) {
      pushEcommerceEvent('add_payment_info', Object.assign({ payment_type: paymentType }, data.ecommerce), 'bsc_ga4_payment_' + data.cart);
    }
  }

  function captureGaCheckoutContext() {
    var form = document.querySelector('form[name="checkout"]');
    if (!form || !measurementId || typeof window.gtag !== 'function') return;
    ['client_id', 'session_id'].forEach(function (field) {
      window.gtag('get', measurementId, field, function (value) {
        if (!value || !hasAnalyticsConsent()) return;
        var name = 'bsc_ga4_' + field;
        var input = form.elements.namedItem(name);
        if (!input) {
          input = document.createElement('input');
          input.type = 'hidden';
          input.name = name;
          form.appendChild(input);
        }
        input.value = String(value);
      });
    });
  }

  function buttonItem($button, quantity) {
    var rawPrice = parseFloat($button.data('product_price'));
    return {
      item_id: String($button.attr('data-product_sku') || $button.data('product_id') || ''),
      item_name: String($button.data('product_name') || ''),
      item_brand: String($button.data('product_brand') || ''),
      price: Number.isFinite(rawPrice) ? rawPrice : 0,
      quantity: quantity || 1,
    };
  }

  function writeCookie(name, value, maxAge, domain) {
    var secure = window.location.protocol === 'https:' ? '; Secure' : '';
    document.cookie = name + '=' + value + '; Max-Age=' + maxAge + '; Path=/; SameSite=Lax' + secure + (domain ? '; Domain=' + domain : '');
  }

  function clearCookie(name) {
    writeCookie(name, '', 0);
    writeCookie(name, '', 0, window.location.hostname);
  }

  function renewOrderConsent(cookie, newGrant) {
    var receipt = cookieValue(cookie);
    if (newGrant || !receipt) {
      if (!window.crypto?.getRandomValues) return;
      receipt = Array.from(window.crypto.getRandomValues(new Uint8Array(16)), function (byte) {
        return byte.toString(16).padStart(2, '0');
      }).join('');
    }
    writeCookie(cookie, receipt, preferenceMaxAge);
  }

  function revokeOrderConsent(cookie, action, hasConsent) {
    var receipt = cookieValue(cookie);
    var ajaxUrl = window.bsc_ajax?.ajax_url;
    if (!receipt || !ajaxUrl) return;
    fetch(ajaxUrl, {
      method: 'POST',
      body: new URLSearchParams({action: action}),
      keepalive: true,
    }).then(function (response) {
      if (response.ok && !hasConsent() && cookieValue(cookie) === receipt) {
        clearCookie(cookie);
      }
    }).catch(function () { /* Retry when the shopper next opens the store. */ });
  }

  function revokeMeta() {
    if (typeof window.fbq === 'function') window.fbq('consent', 'revoke');
    ['_fbp', '_fbc', 'wc_facebook_signals_state'].forEach(clearCookie);
    try { window.sessionStorage.removeItem('wc_facebook_signals_seen_event_ids'); } catch (_error) { /* Storage may be blocked. */ }
    revokeOrderConsent(purchaseConsentCookie, 'bsc_meta_revoke_purchase_consent', hasMetaConsent);
  }

  function trackMetaPurchase() {
    var purchase = document.getElementById('bsc-meta-purchase');
    if (!purchase || !hasMetaConsent() || typeof window.fbq !== 'function') return;
    var payload = JSON.parse(purchase.textContent);
    var key = 'bsc_meta_purchase_' + payload.event_id;
    try { if (window.sessionStorage.getItem(key)) return; } catch (_error) { /* Storage may be blocked. */ }
    window.fbq('trackSingle', payload.pixel, 'Purchase', payload.data, {eventID: payload.event_id});
    try { window.sessionStorage.setItem(key, '1'); } catch (_error) { /* Meta still deduplicates by event ID. */ }
  }

  function refreshMetaView(metaAllowed, privateView) {
    if (!privateView) return false;
    var url = new URL(window.location.href);
    var isPrivate = url.searchParams.has(privateView);

    if (metaAllowed && !isPrivate && !analyticsConfig.meta_tracking) {
      url.searchParams.set(privateView, '1');
    } else if (!metaAllowed && (isPrivate || analyticsConfig.meta_tracking)) {
      url.searchParams.delete(privateView);
    } else {
      return false;
    }

    // WooCommerce may have already applied a cart action from the original URL.
    ['add-to-cart', 'remove_item', 'undo_item'].forEach(function (key) { url.searchParams.delete(key); });
    window.location.replace(url.href);
    return true;
  }

  function updateTracking() {
    var allowAnalytics = hasAnalyticsConsent();
    if (measurementId) window['ga-disable-' + measurementId] = !allowAnalytics;
    if (!allowAnalytics) {
      revokeOrderConsent(analyticsOrderCookie, 'bsc_ga4_revoke_order_consent', hasAnalyticsConsent);
      return;
    }
    if (measurementId && !cookieValue(analyticsOrderCookie)) renewOrderConsent(analyticsOrderCookie, false);
    startAnalytics();
    var page = readEventData('bsc-ga4-page');
    if (page) pushEcommerceEvent(page.event, page.ecommerce, page.key || 'bsc_ga4_page_' + page.event + '_' + window.location.pathname);
    trackCheckout();
    captureGaCheckoutContext();
  }

  function initPreferences() {
    var panel = document.querySelector('[data-bsc-cookie-panel]');
    if (!panel) {
      updateTracking();
      return;
    }

    var form = panel.querySelector('form');
    var fields = Array.from(form.querySelectorAll('input[type="checkbox"]'));
    var open = document.querySelector('[data-bsc-cookie-open]');
    var metaField = form.elements.namedItem(metaCookie);
    var privateView = panel.dataset.metaPrivateView;
    var close = panel.querySelector('[data-bsc-cookie-close]');
    var title = panel.querySelector('#bsc-cookie-title');

    // Cached HTML may still include the introductory notice and separate details.
    var summary = panel.querySelector('[data-bsc-cookie-summary]');
    var details = panel.querySelector('[data-bsc-cookie-details]');
    if (summary && details) {
      summary.hidden = true;
      details.hidden = false;
      panel.setAttribute('aria-labelledby', 'bsc-cookie-title');
    }

    function showPanel(visible, moveFocus) {
      panel.hidden = !visible;
      if (open) {
        open.setAttribute('aria-expanded', String(visible));
      }
      if (moveFocus === false) return;
      var focus = visible ? title : open;
      if (focus) focus.focus({ preventScroll: true });
    }

    function syncFields() {
      fields.forEach(function (field) { field.checked = consentState(field.name) === 'granted'; });
    }

    function syncPreferences() {
      var metaAllowed = !!metaField && hasMetaConsent();
      if (metaAllowed && !cookieValue(purchaseConsentCookie)) renewOrderConsent(purchaseConsentCookie, false);
      if (metaField && !metaAllowed && (analyticsConfig.meta_tracking || cookieValue(purchaseConsentCookie))) revokeMeta();
      if (metaField && refreshMetaView(metaAllowed, privateView)) return;
      updateTracking();
      syncFields();
    }

    function savePreferences(reject) {
      var hadMetaConsent = hasMetaConsent();
      var hadAnalyticsConsent = hasAnalyticsConsent();
      fields.forEach(function (field) {
        writeCookie(field.name, !reject && field.checked ? 'granted' : 'denied', preferenceMaxAge);
      });

      var metaAllowed = !!metaField && hasMetaConsent();
      if (metaField && !metaAllowed) revokeMeta();
      if (metaAllowed && !hadMetaConsent) clearCookie('wc_facebook_signals_state');
      if (metaAllowed) renewOrderConsent(purchaseConsentCookie, !hadMetaConsent);
      if (measurementId && hasAnalyticsConsent()) {
        renewOrderConsent(analyticsOrderCookie, !hadAnalyticsConsent);
      }
      showPanel(false);

      try { window.localStorage.setItem(preferenceChange, String(Date.now())); } catch (_error) { /* Cookies still apply. */ }
      if (metaField && refreshMetaView(metaAllowed, privateView)) {
        if (!hasAnalyticsConsent()) updateTracking();
        return;
      }
      updateTracking();
    }

    if (open) {
      open.hidden = false;
      open.addEventListener('click', function () {
        syncFields();
        showPanel(true);
      });
    }
    if (close) close.addEventListener('click', function () { showPanel(false); });

    form.addEventListener('submit', function (event) {
      event.preventDefault();
      savePreferences(false);
    });
    panel.querySelectorAll('[data-bsc-cookie-reject]').forEach(function (button) {
      button.addEventListener('click', function () { savePreferences(true); });
    });
    panel.addEventListener('keydown', function (event) {
      if (event.key === 'Escape') showPanel(false);
    });
    window.addEventListener('storage', function (event) {
      if (event.key === preferenceChange) syncPreferences();
    });
    window.addEventListener('pageshow', function (event) {
      if (event.persisted) syncPreferences();
    });
    document.addEventListener('visibilitychange', function () {
      if (!document.hidden && metaField && analyticsConfig.meta_tracking && !hasMetaConsent()) {
        syncPreferences();
      }
    });
    syncPreferences();
    if (window.matchMedia('(min-width: 768px)').matches && fields.some(function (field) { return consentState(field.name) === 'unknown'; })) {
      showPanel(true, false);
    }
  }

  if (window.jQuery) {
    window.jQuery(function ($) {
      $(document.body).on('added_to_cart', function (_event, _fragments, _hash, $button, metaFragment) {
        if (metaFragment && analyticsConfig.meta_tracking && hasMetaConsent()) {
          // Only regular cart fragments go through WooCommerce's fragment cache.
          $('div.wc-facebook-pixel-event-placeholder').first().replaceWith(metaFragment);
        }
        if (!$button || !$button.length) return;

        var quantity = parseInt($button.data('quantity'), 10);
        if (!Number.isFinite(quantity) || quantity < 1) quantity = 1;

        pushEcommerceEvent('add_to_cart', {
          currency: window.bsc_analytics?.currency || 'COP',
          value: buttonItem($button, quantity).price * quantity,
          items: [buttonItem($button, quantity)],
        });
      });

      $(document.body).on('updated_checkout', function (_event, response) {
        if (response?.result === 'success') trackCheckout();
      });
      $('form[name="checkout"]').on('checkout_place_order_success', function () {
        var method = $(this).find('input[name="payment_method"]:checked, input[type="hidden"][name="payment_method"]').first().val();
        trackCheckout(method);
      });
    });
  }

  initPreferences();
  trackMetaPurchase();
  window.bscPushEcommerceEvent = pushEcommerceEvent;
}());
