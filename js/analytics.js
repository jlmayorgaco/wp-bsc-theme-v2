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
  var checkoutActivity = new Map();
  var checkoutSignalAt = new Map();
  var checkoutEdited = false;
  var consentRefresh = false;
  var refreshKey = 'bsc_ga4_meta_refresh';
  var orderTracker;
  var upstreamAllowsOrders = false;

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
    var preference = consentState(analyticsCookie);
    return preference === 'granted' || (!analyticsConfig.consent_required && preference === 'unknown');
  }

  function hasMetaConsent() {
    return consentState(metaCookie) === 'granted';
  }

  function privateLink(url) {
    return /\/(order-received|order-pay|reset-password|lost-password|view-order)(\/|$)/i.test(url.pathname)
      || Array.from(url.searchParams.keys()).some(name => /^(key|bsc_recover_cart|bsc_wompi_transaction_id|transaction_id|reset_key|pay_for_order)$/i.test(name));
  }

  function contactDetails(value) {
    return /@|(?:\d[\s().+-]*){7,}/.test(value);
  }

  function sensitiveCampaignValue(key, value) {
    try { value = decodeURIComponent(value); } catch (_error) { return true; }
    if (/^(gclid|gbraid|wbraid|dclid|fbclid|msclkid)$/i.test(key)
      && /^(?=.*[a-z])[a-z0-9._~-]{8,512}$/i.test(value)) return false;
    if (/^utm_(campaign|id)$/i.test(key) && /^\d{13,22}$/.test(value)) return false;
    return contactDetails(value) || /[\x00-\x1f]/.test(value);
  }

  // Sourcebuster reads the full URL and referrer, unlike our GA4 event payloads.
  function safeAttributionUrl(value) {
    if (!value) return true;
    try {
      var url = new URL(value);
      if (url.username || url.password || privateLink(url) || !/^https?:$/.test(url.protocol)
        || contactDetails(decodeURIComponent(url.pathname + url.hash))
        || /(?:key|token|password|email|phone)=/i.test(url.hash)) return false;
      for (const [key, param] of url.searchParams) {
        if (/^(email|phone|tel|pass|password|token|login|user_login|nonce|_wpnonce|billing_.+|shipping_.+)$/i.test(key)
          || sensitiveCampaignValue(key, param)) return false;
      }
      return true;
    } catch (_error) { return false; }
  }

  function allowOrderTracking() {
    return upstreamAllowsOrders && consentState(analyticsCookie) === 'granted'
      && !analyticsConfig.sensitive_page && safeAttributionUrl(window.location.href)
      && safeAttributionUrl(document.referrer);
  }

  window.bscPrepareOrderAttribution = function (tracker, permitted) {
    if (!tracker?.params) return;
    upstreamAllowsOrders = permitted === true;
    tracker.params.allowTracking = allowOrderTracking();
  };

  // Some WooCommerce versions set .values before the custom element upgrades.
  // Its later setter may be shadowed, leaving the original hidden fields in place.
  function syncOrderInputs(tracker, enabled) {
    var values = {};
    try { if (enabled) values = tracker.getAttributionData() || {}; } catch (_error) { /* Clear stale values. */ }
    var prefix = tracker.params.prefix || 'wc_order_attribution_';
    document.querySelectorAll('wc-order-attribution-inputs input[type=hidden]').forEach(function (input) {
      if (!input.name.startsWith(prefix)) return;
      var key = input.name.slice(prefix.length);
      var value = values[key] || '';
      if (value && (key === 'referrer' || key === 'session_entry')) {
        try {
          var url = new URL(value);
          value = safeAttributionUrl(value) ? url.origin + (key === 'referrer' ? '/' : url.pathname) : '';
        } catch (_error) { value = ''; }
      } else if (key.startsWith('utm_') && sensitiveCampaignValue(key, value)) {
        value = '';
      }
      input.value = value;
    });
  }

  window.bscBindOrderAttribution = function (tracker) {
    if (orderTracker === tracker || typeof tracker?.setOrderTracking !== 'function') return;
    orderTracker = tracker;
    var setTracking = tracker.setOrderTracking.bind(tracker);
    // The WooCommerce consent integration may also request a change later.
    tracker.setOrderTracking = function (allow) {
      var enabled = !!allow && allowOrderTracking();
      try {
        if (tracker.params.allowTracking !== enabled) setTracking(enabled);
      } finally {
        syncOrderInputs(tracker, enabled && tracker.params.allowTracking);
      }
    };
    syncOrderInputs(tracker, tracker.params.allowTracking);
  };

  function syncOrderAttribution() {
    try {
      var allow = allowOrderTracking();
      var category = orderTracker?.params?.consentCategory;
      if (category && typeof window.wp_has_consent === 'function') {
        allow = allow && window.wp_has_consent(category) === true;
      }
      if (orderTracker) orderTracker.setOrderTracking(allow);
    } catch (_error) { /* The optional WooCommerce extension must never block payment. */ }
  }

  function analyticsPageUrl(value) {
    if (!value) return '';
    var url;
    try { url = new URL(value); } catch (_error) { return ''; }
    if (!['http:', 'https:'].includes(url.protocol)) return '';
    url.username = '';
    url.password = '';
    url.hash = '';
    if (privateLink(url)) return url.origin + '/checkout/';
    // Keep campaign attribution while excluding recovery links, checkout credentials and form data.
    for (const [name, param] of Array.from(url.searchParams)) {
      const campaign = /^(utm_(source|medium|campaign|id|term|content|source_platform|creative_format|marketing_tactic)|gclid|gbraid|wbraid|dclid|fbclid|msclkid)$/i.test(name);
      const catalog = /^(s|post_type|paged|product_cat|orderby)$/i.test(name)
        || (name === 'bsc_search_page' && /^[1-9]\d{0,5}$/.test(param));
      if ((!campaign && !catalog) || sensitiveCampaignValue(name, param)) {
        url.searchParams.delete(name);
      }
    }
    return url.href;
  }

  function startAnalytics() {
    if (!/^G-[A-Z0-9]+$/.test(measurementId) || document.querySelector('script[data-bsc-ga4]')) return;

    window.dataLayer = window.dataLayer || [];
    window.gtag = window.gtag || function () { window.dataLayer.push(arguments); };
    var config = {
      page_location: analyticsPageUrl(window.location.href),
      page_referrer: analyticsPageUrl(document.referrer),
    };
    if (privateLink(new URL(window.location.href))) config.page_title = 'Checkout';
    else if (contactDetails(document.title)) config.page_title = 'Tienda';
    try {
      var refresh = JSON.parse(window.sessionStorage.getItem(refreshKey));
      window.sessionStorage.removeItem(refreshKey);
      consentRefresh = !!refresh && refresh.path === window.location.pathname && Date.now() - refresh.time < 15000;
    } catch (_error) { /* Storage may be blocked. */ }
    if (consentRefresh) config.send_page_view = false;
    window.gtag('js', new Date());
    window.gtag('config', measurementId, config);

    var script = document.createElement('script');
    script.async = true;
    script.referrerPolicy = 'no-referrer';
    script.src = 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(measurementId);
    script.setAttribute('data-bsc-ga4', '');
    document.head.appendChild(script);
  }

  function pushEcommerceEvent(eventName, ecommerce, key, newView) {
    if (!hasAnalyticsConsent()) return;

    if (key) {
      if (sentEvents.has(key)) return;
      try { if (!newView && window.sessionStorage.getItem(key)) return; } catch (_error) { /* Storage may be blocked. */ }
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
    return true;
  }

  function readEventData(id) {
    var node = document.getElementById(id);
    if (!node) return null;
    try { return JSON.parse(node.textContent); } catch (_error) { return null; }
  }

  // A return to the same cart after inactivity starts a new attempt. Keep purchase keys independent.
  function touchCheckout(cart) {
    var key = 'bsc_ga4_checkout_activity_' + cart;
    var now = Date.now();
    var last = checkoutActivity.get(cart) || 0;
    try { last = Number(window.sessionStorage.getItem(key)) || last; } catch (_error) { /* In memory only. */ }
    if (!last || last > now || now - last >= 30 * 60 * 1000) {
      ['begin', 'shipping', 'payment', 'form_validated', 'checkout_accepted'].forEach(function (step) {
        var eventKey = 'bsc_ga4_' + step + '_' + cart;
        sentEvents.delete(eventKey);
        try { window.sessionStorage.removeItem(eventKey); } catch (_error) { /* Storage may be blocked. */ }
      });
    }
    checkoutActivity.set(cart, now);
    try { window.sessionStorage.setItem(key, String(now)); } catch (_error) { /* Storage may be blocked. */ }
  }

  function trackCheckout(paymentType) {
    if (!hasAnalyticsConsent()) return;
    var data = readEventData('bsc-ga4-checkout');
    if (!Array.isArray(data?.ecommerce?.items) || !data.ecommerce.items.length || !data.cart) return;

    touchCheckout(data.cart);
    pushEcommerceEvent('begin_checkout', data.ecommerce, 'bsc_ga4_begin_' + data.cart);
    if (data.shipping_tier) {
      pushEcommerceEvent('add_shipping_info', Object.assign({ shipping_tier: data.shipping_tier }, data.ecommerce), 'bsc_ga4_shipping_' + data.cart);
    }
    if (paymentType) {
      pushEcommerceEvent('add_payment_info', Object.assign({ payment_type: paymentType }, data.ecommerce), 'bsc_ga4_payment_' + data.cart);
    }
  }

  // Deduplicate bursts per stage. A different failure in the same interval still matters.
  function trackSignal(name, stage) {
    if (!hasAnalyticsConsent()) return;
    var now = Date.now();
    var last = checkoutSignalAt.get(stage);
    if (last && now >= last && now - last < 1500) return;
    if (pushEcommerceEvent(name, { checkout_stage: stage })) checkoutSignalAt.set(stage, now);
  }

  function trackFormStage(stage) {
    if (!hasAnalyticsConsent() || !document.querySelector('form[name="checkout"]')) return;
    var data = readEventData('bsc-ga4-checkout');
    if (!data?.cart || !Array.isArray(data.ecommerce?.items) || !data.ecommerce.items.length) return;
    if (stage === 'form_validated' || stage === 'checkout_accepted') {
      touchCheckout(data.cart);
      pushEcommerceEvent(stage, { checkout_stage: stage }, 'bsc_ga4_' + stage + '_' + data.cart);
    } else if (['form_validation', 'gateway_unavailable', 'city_load', 'shipping', 'order_review', 'order_submission'].includes(stage)) {
      trackSignal('checkout_error', stage);
    }
  }

  document.addEventListener('bsc:checkout', function (event) {
    trackFormStage(event.detail?.stage);
  });

  // Widget activity is not a bank transaction. Only the server can confirm a sale.
  document.addEventListener('bsc:wompi', function (event) {
    if (!document.querySelector('[data-bsc-wompi-open]')) return;
    var state = event.detail?.state;
    if (['timeout', 'load_error', 'unavailable', 'open_error'].includes(state)) {
      trackSignal('checkout_error', 'wompi_' + state);
    } else if (['opening', 'waiting', 'web_checkout', 'closed', 'return', 'check_status'].includes(state)) {
      trackSignal('wompi_step', 'wompi_' + state);
    }
  });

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
      return response.ok ? response.json() : null;
    }).then(function (result) {
      if (result?.success === true && !hasConsent() && cookieValue(cookie) === receipt) {
        clearCookie(cookie);
      }
    }).catch(function () { /* Retry when the shopper next opens the store. */ });
  }

  function revokeMeta() {
    try {
      if (typeof window.fbq === 'function') window.fbq('consent', 'revoke');
    } catch (_error) { /* Still clear cookies and revoke server consent. */ }
    ['_fbp', '_fbc', 'wc_facebook_signals_state'].forEach(clearCookie);
    try { window.sessionStorage.removeItem('wc_facebook_signals_seen_event_ids'); } catch (_error) { /* Storage may be blocked. */ }
    revokeOrderConsent(purchaseConsentCookie, 'bsc_meta_revoke_purchase_consent', hasMetaConsent);
  }

  function trackMetaPurchase() {
    if (analyticsConfig.sensitive_page || privateLink(new URL(window.location.href))) return;
    var payload = readEventData('bsc-meta-purchase');
    if (!payload?.event_id || !payload.pixel || !payload.data || !hasMetaConsent() || typeof window.fbq !== 'function') return;
    var key = 'bsc_meta_purchase_' + payload.event_id;
    try { if (window.sessionStorage.getItem(key)) return; } catch (_error) { /* Storage may be blocked. */ }
    try {
      window.fbq('trackSingle', payload.pixel, 'Purchase', payload.data, {eventID: payload.event_id});
    } catch (_error) { return; }
    try { window.sessionStorage.setItem(key, '1'); } catch (_error) { /* Meta still deduplicates by event ID. */ }
  }

  function refreshMetaView(metaAllowed, privateView) {
    if (!privateView) return false;
    var url = new URL(window.location.href);
    // Never restart a payment, replay a recovery link or discard a checkout in progress.
    if (isPaymentPage() || checkoutEdited || analyticsConfig.sensitive_page || privateLink(url)) return false;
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
    if (hasAnalyticsConsent() && document.querySelector('script[data-bsc-ga4]')) {
      try {
        window.sessionStorage.setItem(refreshKey, JSON.stringify({ path: url.pathname, time: Date.now() }));
      } catch (_error) { /* Storage may be blocked. */ }
    }
    window.location.replace(url.href);
    return true;
  }

  function isPaymentPage() {
    return !!(document.querySelector('[data-bsc-wompi-open], form#order_review')
      || document.body.classList.contains('woocommerce-order-pay')
      || /\/order-pay\//.test(window.location.pathname));
  }

  // Undefined means the original server render. Null means an empty, failed or incompatible replacement.
  var filteredCatalog;

  function currentPageData() {
    return filteredCatalog === undefined ? readEventData('bsc-ga4-page') : filteredCatalog;
  }

  function trackCurrentPage() {
    var page = currentPageData();
    if (filteredCatalog) {
      // Keep consent changes and AJAX refreshes idempotent without storing filter terms or product lists.
      if (!page.reported) page.reported = !!pushEcommerceEvent(page.event, page.ecommerce);
      return;
    }
    if (page?.event && page.ecommerce) {
      // Distinct searches and filters share a pathname. Suppress refreshes, not navigation.
      var newView = !page.key && !consentRefresh && window.performance?.getEntriesByType?.('navigation')[0]?.type !== 'reload';
      pushEcommerceEvent(page.event, page.ecommerce, page.key || 'bsc_ga4_page_' + page.event + '_' + window.location.pathname, newView);
      var alternatives = readEventData('bsc-ga4-alternatives');
      if (page.event === 'view_item' && alternatives?.items?.length) {
        pushEcommerceEvent('view_item_list', alternatives, 'bsc_ga4_alternatives_' + window.location.pathname, newView);
      }
    }
  }

  document.addEventListener('bsc:catalog-updated', function (event) {
    var data = event.detail;
    var cards = document.querySelectorAll('#bscProductsContainer [data-bsc-list-item]');
    if (data?.item_list_id !== 'catalog' || !Array.isArray(data.items) || !cards.length
      || cards.length !== data.items.length || !data.items.every(function (item, index) {
        return item?.index === index && String(item.item_id) === cards[index].dataset.bscListItem;
      })) {
      filteredCatalog = null;
      return;
    }
    var previous = currentPageData();
    if (previous?.event !== 'view_item_list' || JSON.stringify(previous.ecommerce) !== JSON.stringify(data)) {
      filteredCatalog = { event: 'view_item_list', ecommerce: data, reported: false };
    }
    if (hasAnalyticsConsent()) trackCurrentPage();
  });

  function updateTracking() {
    var allowAnalytics = hasAnalyticsConsent();
    syncOrderAttribution();
    if (measurementId) window['ga-disable-' + measurementId] = !allowAnalytics;
    if (!allowAnalytics) {
      if (measurementId && consentState(analyticsCookie) === 'denied') {
        ['_ga', '_ga_' + measurementId.replace(/^G-/, ''), '_gid'].forEach(clearCookie);
      }
      document.querySelectorAll('input[name="bsc_ga4_client_id"], input[name="bsc_ga4_session_id"]').forEach(function (input) {
        input.remove();
      });
      revokeOrderConsent(analyticsOrderCookie, 'bsc_ga4_revoke_order_consent', hasAnalyticsConsent);
      return;
    }
    if (measurementId && !cookieValue(analyticsOrderCookie)) renewOrderConsent(analyticsOrderCookie, false);
    try { startAnalytics(); } catch (_error) { return; }
    if (!document.querySelector('#bscProductsContainer[aria-busy="true"]')) trackCurrentPage();
    trackCheckout();
    try { captureGaCheckoutContext(); } catch (_error) { /* Continue checkout without optional identifiers. */ }
  }

  function initPreferences() {
    var checkout = document.querySelector('form[name="checkout"]');
    if (checkout) {
      ['input', 'change'].forEach(function (eventName) {
        checkout.addEventListener(eventName, function () { checkoutEdited = true; });
      });
    }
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

    var summary = panel.querySelector('[data-bsc-cookie-summary]');
    var details = panel.querySelector('[data-bsc-cookie-details]');
    var customize = panel.querySelector('[data-bsc-cookie-customize]');
    var accept = panel.querySelector('[data-bsc-cookie-accept]');
    var manual = false;
    var lastPreferences;
    var channel;

    function currentPreferences() {
      return fields.map(function (field) { return consentState(field.name); }).join(',');
    }

    function showDetails(visible) {
      if (!summary || !details) return;
      // Older cached markup may lack one or both quick actions.
      details.hidden = !visible && !!accept && !!customize;
      summary.hidden = !details.hidden;
    }

    function showPanel(visible, moveFocus) {
      panel.hidden = !visible;
      if (open) {
        open.setAttribute('aria-expanded', String(visible));
      }
      if (moveFocus === false) return;
      var focus = visible ? title : (manual ? open : null);
      if (focus) focus.focus({ preventScroll: true });
    }

    function syncFields() {
      fields.forEach(function (field) { field.checked = consentState(field.name) === 'granted'; });
    }

    function syncPreferences() {
      lastPreferences = currentPreferences();
      var metaAllowed = !!metaField && hasMetaConsent();
      if (metaAllowed && !cookieValue(purchaseConsentCookie)) renewOrderConsent(purchaseConsentCookie, false);
      if (metaField && !metaAllowed && (analyticsConfig.meta_tracking || cookieValue(purchaseConsentCookie))) revokeMeta();
      if (metaField && refreshMetaView(metaAllowed, privateView)) {
        if (!hasAnalyticsConsent()) updateTracking();
        return;
      }
      updateTracking();
      syncFields();
      if (fields.every(function (field) { return consentState(field.name) !== 'unknown'; })) {
        showPanel(false, false);
      }
    }

    function savePreferences(reject) {
      var hadMetaConsent = hasMetaConsent();
      var hadAnalyticsConsent = hasAnalyticsConsent();
      fields.forEach(function (field) {
        writeCookie(field.name, !reject && field.checked ? 'granted' : 'denied', preferenceMaxAge);
      });
      lastPreferences = currentPreferences();

      var metaAllowed = !!metaField && hasMetaConsent();
      if (metaField && !metaAllowed) revokeMeta();
      if (metaAllowed && !hadMetaConsent) clearCookie('wc_facebook_signals_state');
      if (metaAllowed) renewOrderConsent(purchaseConsentCookie, !hadMetaConsent);
      if (measurementId && hasAnalyticsConsent()) {
        renewOrderConsent(analyticsOrderCookie, !hadAnalyticsConsent);
      }
      showPanel(false);

      try { window.localStorage.setItem(preferenceChange, String(Date.now())); } catch (_error) { /* Cookies still apply. */ }
      if (channel) channel.postMessage('changed');
      if (metaField && refreshMetaView(metaAllowed, privateView)) {
        if (!hasAnalyticsConsent()) updateTracking();
        return;
      }
      updateTracking();
    }

    if (open) {
      open.hidden = false;
      open.addEventListener('click', function () {
        manual = true;
        syncFields();
        showDetails(true);
        showPanel(true);
      });
    }
    if (customize) customize.addEventListener('click', function () {
      showDetails(true);
      if (fields.length) fields[0].focus({ preventScroll: true });
    });
    if (accept) accept.addEventListener('click', function () {
      fields.forEach(function (field) { field.checked = true; });
      savePreferences(false);
    });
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
    function syncIfChanged() {
      if (currentPreferences() !== lastPreferences) syncPreferences();
    }
    function onPreferenceChange() {
      syncIfChanged();
      // A cross-tab message can arrive before the cookie store has propagated.
      window.setTimeout(syncIfChanged, 150);
    }
    try {
      channel = new BroadcastChannel(preferenceChange);
      channel.onmessage = onPreferenceChange;
    } catch (_error) { /* Storage and focus still cover older browsers. */ }
    window.addEventListener('storage', function (event) {
      if (event.key === preferenceChange) onPreferenceChange();
    });
    window.addEventListener('focus', syncIfChanged);
    window.addEventListener('pageshow', function (event) {
      if (event.persisted) syncPreferences();
    });
    document.addEventListener('visibilitychange', function () {
      if (!document.hidden) syncIfChanged();
    });
    syncPreferences();
    if (!isPaymentPage() && !document.querySelector('form[name="checkout"], #bsc-meta-purchase')
      && !document.body.classList.contains('woocommerce-order-received')
      && fields.some(function (field) { return consentState(field.name) === 'unknown'; })) {
      showDetails(false);
      showPanel(true, false);
    }
  }

  function trackCartChange(name, item) {
    if (!item?.item_id || !item.quantity || !Number.isFinite(item.price)) return;
    pushEcommerceEvent(name, {
      currency: analyticsConfig.currency || 'COP',
      value: item.price * item.quantity,
      items: [item],
    });
  }

  // Count navigation intents separately from bookings, payments and WhatsApp clicks.
  function trackStorefrontIntent(link) {
    if (!link || analyticsConfig.sensitive_page || consentState(analyticsCookie) !== 'granted'
      || !/^G-[A-Z0-9]+$/.test(measurementId) || privateLink(new URL(location.href))
      || !safeAttributionUrl(location.href) || isPaymentPage()) return;
    var intent = link.dataset.bscIntent;
    if (!['directions', 'showroom_stock', 'consultation', 'workshop_dates', 'workshop_notice', 'guide_product'].includes(intent)) return;
    pushEcommerceEvent('bsc_' + intent + '_click', {
      page_location: location.origin + location.pathname,
      page_referrer: '',
    });
  }

  function trackWhatsAppLink(link) {
    if (!link || !hasAnalyticsConsent() || analyticsConfig.sensitive_page || privateLink(new URL(location.href))) return;
    try {
      var target = new URL(link.href);
      if (target.protocol !== 'https:' || target.username || target.password
        || !['api.whatsapp.com', 'wa.me', 'wa.link', 'web.whatsapp.com'].includes(target.host)) return;
      var placement = link.closest('.bsc-sold-out') ? 'sold_out'
        : link.closest('header, nav') ? 'menu'
        : link.closest('.whatsapp-float') ? 'floating'
        : link.closest('footer') ? 'footer'
        : link.closest('.bsc__contact-card') ? 'contact' : 'content';
      // Count an intent only. No destination, phone, prefilled text, order or conversation identifier.
      if (measurementId) {
        startAnalytics();
        if (typeof window.gtag === 'function') {
          window.gtag('event', 'whatsapp_click', { send_to: measurementId, placement: placement });
        }
      } else {
        window.dataLayer = window.dataLayer || [];
        window.dataLayer.push({ event: 'whatsapp_click', placement: placement });
      }
    } catch (_error) { /* A blocked tag cannot stop the link. */ }
  }

  document.addEventListener('click', function (event) {
    if (!hasAnalyticsConsent()) return;
    trackWhatsAppLink(event.target.closest?.('a[href]'));
    trackStorefrontIntent(event.target.closest?.('main a[data-bsc-intent][href]'));
    var alternative = event.target.closest?.('a[data-bsc-alternative]');
    if (alternative) {
      var choices = readEventData('bsc-ga4-alternatives');
      var choice = choices?.items?.find(function (entry) { return String(entry.item_id) === alternative.dataset.bscAlternative; });
      if (choice) pushEcommerceEvent('select_item', Object.assign({}, choices, { items: [choice] }));
      return;
    }
    var guided = event.target.closest?.('a[data-bsc-guide-item]');
    if (guided) {
      // Only the chosen product is sent. The answers given to the guide are never part of the event.
      var guide = readEventData('bsc-ga4-guide');
      var picked = guide?.items?.find(function (entry) { return String(entry.item_id) === guided.dataset.bscGuideItem; });
      if (picked) pushEcommerceEvent('select_item', Object.assign({}, guide, { items: [picked] }));
      return;
    }
    var link = event.target.closest?.('[data-bsc-list-item] a[href]');
    if (!link) return;
    var list = currentPageData();
    if (list?.event !== 'view_item_list' || !Array.isArray(list.ecommerce?.items)) return;
    var id = link.closest('[data-bsc-list-item]').dataset.bscListItem;
    var item = list.ecommerce.items.find(function (entry) { return String(entry.item_id) === id; });
    if (item) pushEcommerceEvent('select_item', Object.assign({}, list.ecommerce, { items: [item] }));
  });

  if (window.jQuery) {
    window.jQuery(function ($) {
      $(document.body).on('bsc_cart_change', function (_event, name, item) {
        trackCartChange(name, item);
      });
      $(document.body).on('added_to_cart', function (_event, _fragments, _hash, $button, metaFragment, item) {
        if (metaFragment && analyticsConfig.meta_tracking && hasMetaConsent()) {
          // Only regular cart fragments go through WooCommerce's fragment cache.
          $('div.wc-facebook-pixel-event-placeholder').first().replaceWith(metaFragment);
        }
        if (!$button || !$button.length) return;

        var quantity = parseInt($button.data('quantity'), 10);
        if (!Number.isFinite(quantity) || quantity < 1) quantity = 1;

        trackCartChange('add_to_cart', item?.item_id ? item : buttonItem($button, quantity));
      });

      $(document.body).on('updated_checkout', function (_event, response) {
        if (response?.result === 'success') trackCheckout();
      });
      $(document.body).on('checkout_error', function () {
        // WooCommerce replaces this group before each failed submission.
        var shipping = document.querySelector('form[name="checkout"] .woocommerce-NoticeGroup-checkout [data-bsc-checkout-stage="shipping"]');
        trackFormStage(shipping ? 'shipping' : 'order_submission');
      });
      $('form[name="checkout"]').on('checkout_place_order_success', function (_event, result) {
        var method = $(this).find('input[name="payment_method"]:checked, input[type="hidden"][name="payment_method"]').first().val();
        trackCheckout(method);
        if (result?.result === 'success') trackFormStage('checkout_accepted');
      });
    });
  }

  initPreferences();
  trackMetaPurchase();
  window.bscPushEcommerceEvent = pushEcommerceEvent;
}());
