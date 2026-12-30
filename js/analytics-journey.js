// The dashboard reads this same closed vocabulary under Node. No free-form event values.
(function () {
  'use strict';
  const targets = ['add', 'checkout', 'place_order', 'retry_payment', 'payment_status', 'external_payment'];
  const times = ['under_500ms', '500ms_2s', '2s_5s', 'over_5s', 'timeout'];
  const sections = ['contact', 'destination', 'payment'];
  const spec = {
    cta_visible: ['enabled', 'disabled'],
    cta_click: ['activate'],
    cart_feedback: ['checkout_ready', 'quantity_only', 'no_feedback'],
    checkout_section: ['started', 'valid'],
    shipping_quote: ['free', 'charged', 'pending', 'error'],
    action_timing: times,
    ui_friction: ['repeated', 'covered', 'disabled', 'no_feedback'],
    section_visible: ['price', 'options', 'shipping', 'reviews', 'alternatives', 'summary'],
    step_duration: ['under_5s', '5s_15s', '15s_30s', '30s_60s', 'over_60s'],
    web_vital: ['good', 'needs_improvement', 'poor'],
    nav_select: ['menu', 'category', 'home', 'catalog', 'help'],
    search_submit: ['full', 'all'],
    search_response: ['results', 'empty', 'suggestions', 'error'],
    product_details_open: ['details', 'reviews', 'shipping'],
    cart_quantity_change: ['increase', 'decrease', 'remove'],
    checkout_field_error: ['invalid', 'required', 'unknown'],
    checkout_retry: ['validation', 'submission'],
    wompi_load: ['requested', 'available', 'failed', 'timeout'],
    wompi_action: ['retry_payment', 'payment_status', 'external_payment'],
    checkout_resume: ['page_restore', 'visible_again']
  };
  const places = ['home', 'catalog', 'search', 'product', 'bag', 'checkout', 'wompi', 'other',
    'details', 'shipping', 'submit', 'submit_to_wompi', 'suggestions', 'lcp', 'inp', 'cls', ...targets, ...sections];
  if (typeof module === 'object' && module.exports && typeof window === 'undefined') {
    module.exports = { spec, places };
    return;
  }

  const control = '.bsc__button-add-to-cart,.footer__shopping-cart.has-items,.checkout-button,#place_order,[data-bsc-wompi-open],#bsc-wompi-web button,#bsc-wompi-review a';
  const content = '.bsc__product-price,[data-bsc-product-options],.review-summary__shipping,#reviews,[data-bsc-alternative],#bsc-review-summary';
  const identify = node => {
    if (node.matches('.bsc__button-add-to-cart')) return 'add';
    if (node.matches('#place_order')) return 'place_order';
    if (node.matches('#bsc-wompi-web button')) return 'external_payment';
    if (node.matches('#bsc-wompi-review a') || (node.matches('[data-bsc-wompi-open]') &&
        document.querySelector('#bsc-wompi-status')?.dataset.state === 'check_status')) return 'payment_status';
    return node.matches('[data-bsc-wompi-open]') ? 'retry_payment' : 'checkout';
  };
  function area(node) {
    if (node.matches('.bsc__product-price')) return 'price';
    if (node.matches('[data-bsc-product-options]')) return 'options';
    if (node.matches('.review-summary__shipping')) return 'shipping';
    if (node.matches('#reviews')) return 'reviews';
    if (node.matches('[data-bsc-alternative]')) return 'alternatives';
    return 'summary';
  }
  const field = el => {
    if (!el?.closest?.('form[name="checkout"]')) return '';
    if (el.matches('[name="payment_method"],#terms')) return 'payment';
    if (el.matches('#billing_first_name,#billing_last_name,#billing_email,#billing_phone,#billing_cedula')) return 'contact';
    return el.matches('[id^="billing_"],[id^="shipping_"]') ? 'destination' : '';
  };
  const disabled = node => node.matches(':disabled,[aria-disabled="true"],.disabled,.loading');
  const safe = fn => (...args) => { try { return fn(...args); } catch (_) { /* The shop works without diagnostics. */ } };
  const page = () => {
    const body = document.body;
    if (document.querySelector('[data-bsc-wompi-open]')) return 'wompi';
    if (document.querySelector('form[name="checkout"]')) return 'checkout';
    if (body.matches('.woocommerce-cart')) return 'bag';
    if (body.matches('.single-product') || document.querySelector('.bsc__product-info')) return 'product';
    if (body.matches('.search')) return 'search';
    if (body.matches('.home')) return 'home';
    return body.matches('.post-type-archive-product,.tax-product_cat') ? 'catalog' : 'other';
  };

  let active = null;
  function watch(deliver, config) {
    const screen = page();
    const seen = new Set(), cooldown = new Map(), taps = new Map(), timers = new Map();
    const jobs = new Set(), started = new Map(), cleanup = [];
    const now = () => performance.now();
    const emit = safe((event, detail, placement = screen, metric) => {
      if (!spec[event]?.includes(detail) || !places.includes(placement)) return;
      const params = { bsc_detail: detail, placement };
      if (event === 'web_vital' && Number.isFinite(metric)) params.bsc_value = metric;
      return deliver(event, params);
    });
    function once(event, detail, placement = screen) {
      const key = [event, detail, placement].join('.');
      if (!seen.has(key) && emit(event, detail, placement)) seen.add(key);
    }
    function signal(event, detail, placement = screen) {
      const key = [event, detail, placement].join('.');
      if (now() - (cooldown.get(key) ?? -Infinity) < 1500) return;
      if (emit(event, detail, placement)) cooldown.set(key, now());
    }
    function later(fn, ms) {
      const id = setTimeout(safe(() => { jobs.delete(id); fn(); }), ms);
      jobs.add(id);
      return id;
    }
    function listen(obj, name, fn, capture = false) {
      const handler = safe(fn);
      obj.addEventListener(name, handler, { passive: true, capture });
      cleanup.push(() => obj.removeEventListener(name, handler, capture));
    }
    const start = step => started.set(step, now());
    // One short-lived timestamp in this tab. Never put an order key, URL or user ID here.
    const handoff = 'bsc_ga4_submit_at';
    const clearHandoff = safe(() => sessionStorage.removeItem(handoff));
    function finish(step, expired) {
      if (!started.has(step)) return;
      const t = now() - started.get(step);
      started.delete(step);
      emit('action_timing', expired ? 'timeout' : times[t < 500 ? 0 : t < 2000 ? 1 : t < 5000 ? 2 : 3], step);
    }
    if (screen === 'wompi') safe(() => {
      const elapsed = Date.now() - Number(sessionStorage.getItem(handoff));
      clearHandoff();
      if (elapsed >= 0 && elapsed <= 120000) {
        started.set('submit_to_wompi', now() - elapsed);
        finish('submit_to_wompi');
      }
    })();
    else clearHandoff();
    // Count active, visible time only, up to 30 seconds after the last interaction.
    let since = now(), last = since, elapsed = 0, step = screen, paused = document.hidden;
    function touch() {
      const time = now();
      if (!paused) elapsed += Math.max(0, Math.min(time, last + 30000) - since);
      last = since = time;
    }
    function advance(next) {
      if (next === step) return;
      touch();
      const t = elapsed / 1000;
      if (t > 0) emit('step_duration', t < 5 ? 'under_5s' : t < 15 ? '5s_15s' : t < 30 ? '15s_30s' : t < 60 ? '30s_60s' : 'over_60s', step);
      elapsed = 0;
      step = next;
    }
    function examine(node) {
      if (document.hidden || !node.isConnected || !node.getClientRects().length) return;
      const r = node.getBoundingClientRect(), style = getComputedStyle(node);
      if (r.width <= 0 || r.height <= 0 || style.visibility !== 'visible' || Number(style.opacity) === 0) return;
      const vp = window.visualViewport;
      const x = vp?.offsetLeft || 0, y = vp?.offsetTop || 0;
      const width = vp?.width || window.innerWidth, height = vp?.height || window.innerHeight;
      const left = Math.max(x, r.left), top = Math.max(y, r.top);
      const w = Math.min(r.right, x + width) - left, h = Math.min(r.bottom, y + height) - top;
      if (w <= 0 || h <= 0 || w * h < .5 * Math.min(r.width, width) * Math.min(r.height, height)) return;
      const center = document.elementFromPoint(left + w / 2, top + h / 2);
      return center && node.contains(center) ? 'visible' : 'covered';
    }
    function cancel(node) {
      const id = timers.get(node);
      clearTimeout(id);
      jobs.delete(id);
      timers.delete(node);
    }
    let observer;
    const scanned = new WeakSet();
    function scan() {
      if (!observer) return;
      for (const el of document.querySelectorAll(control + ',' + content)) {
        if (!scanned.has(el)) { observer.observe(el); scanned.add(el); }
      }
    }
    if ('IntersectionObserver' in window) {
      observer = new IntersectionObserver(safe(entries => {
        for (const entry of entries) {
          const node = entry.target;
          cancel(node);
          if (!entry.isIntersecting || document.hidden) continue;
          const state = examine(node);
          if (!state) continue;
          const wait = () => {
            timers.delete(node);
            const current = examine(node);
            if (!current || current !== state) return;
            if (node.matches(control)) {
              const target = identify(node);
              if (state === 'covered') once('ui_friction', 'covered', target);
              else once('cta_visible', disabled(node) ? 'disabled' : 'enabled', target);
            } else if (state === 'visible' && node.matches(content)) once('section_visible', area(node));
          };
          timers.set(node, later(wait, 1000));
        }
      }), { threshold: [0, .5, 1] });
      scan();
      cleanup.push(() => observer.disconnect());
    }
    function refresh() {
      if (!observer) return;
      for (const node of timers.keys()) cancel(node);
      observer.disconnect();
      if (!document.hidden) {
        for (const node of document.querySelectorAll(control + ',' + content)) {
          observer.observe(node);
          scanned.add(node);
        }
      }
    }
    listen(window, 'resize', refresh);
    listen(document, 'visibilitychange', () => {
      if (paused === document.hidden) return;
      touch();
      paused = document.hidden;
      if (!paused && ['checkout','wompi'].includes(screen)) signal('checkout_resume','visible_again');
      refresh();
    });
    listen(window, 'pagehide', () => { advance(''); paused = true; });
    listen(window, 'pageshow', e => {
      if (e.persisted) {
        since = last = now(); step = screen; paused = document.hidden;
        if (['checkout','wompi'].includes(screen)) signal('checkout_resume','page_restore');
        refresh();
      }
    });
    listen(document, 'scroll', touch);
    listen(document, 'click', event => {
      touch();
      const el = event.target.closest(control);
      if (el) {
        const target = identify(el);
        if (disabled(el)) { signal('ui_friction', 'disabled', target); return; }
        if (examine(el) === 'visible') once('cta_visible', 'enabled', target);
        emit('cta_click','activate',target);
        if (screen === 'wompi') emit('wompi_action', target);
        const burst = (taps.get(el) || []).filter(time => now() - time <= 2000);
        burst.push(now());
        taps.set(el, burst);
        if (burst.length >= 3) signal('ui_friction','repeated',target);
        if (target === 'add') start('add');
        if (target === 'place_order') start('submit');
        return;
      }
      const a = event.target.closest('a,summary,button');
      if (!a) return;
      if (a.matches('[data-bsc-cookie-accept],[data-bsc-cookie-reject],[data-bsc-cookie-close]')) later(refresh, 100);
      if (a.matches('.bsc__product-detail-category summary') && !a.closest('details').open) emit('product_details_open','details');
      else if (a.matches('a[href="#reviews"]')) emit('product_details_open','reviews');
      else if (a.matches('a[href*="/envios"]')) emit('product_details_open','shipping');
      else if (a.closest('.mobile-nav,.menu-nav__container,nav')) emit('nav_select','menu');
      else if (a.closest('.bsc__product-category')) emit('nav_select','category');
      else if (a.closest('.bsc__breadcrumbs')) emit('nav_select','catalog');
      else if (a.closest('.bsc__header') && a.getAttribute('href') === '/') emit('nav_select','home');
      else if (a.matches('a[href*="wa.me/"],a[href*="api.whatsapp.com/"]')) emit('nav_select','help');
    }, true);

    let lastQuote = '', retry = '', lastError = -Infinity;
    function validSection(group) {
      const inputs = Array.from(document.querySelectorAll('form[name="checkout"] input,form[name="checkout"] select'))
        .filter(el => field(el) === group && !el.disabled && el.type !== 'hidden'
          && (el.required || el.getAttribute('aria-required') === 'true' || el.closest('.validate-required')));
      if (inputs.length && inputs.every(el => el.validity?.valid && !el.matches('[aria-invalid="true"]') &&
          (['checkbox','radio'].includes(el.type) ? el.checked : el.value.trim().length > 0))) once('checkout_section', 'valid', group);
    }
    function error(el) {
      const group = field(el);
      if (group) {
        lastError = now();
        signal('checkout_field_error', el.validity?.valueMissing ? 'required' : 'invalid', group);
      } else if (now() - lastError > 1500) signal('checkout_field_error','unknown');
      retry = 'validation';
    }
    listen(document, 'focusin', e => {
      const group = field(e.target);
      if (group) { once('checkout_section','started',group); advance(group); }
    });
    listen(document, 'invalid', e => { if (field(e.target)) error(e.target); }, true);
    listen(document, 'input', e => { if (field(e.target)) touch(); });
    listen(document, 'change', e => {
      const group = field(e.target);
      if (!group) return;
      once('checkout_section','started',group);
      validSection(group);
      if (e.target.matches('#billing_state,#billing_city,#shipping_state,#shipping_city')) start('shipping');
    });
    listen(document, 'submit', e => {
      if (e.target.matches('form[name="checkout"]')) {
        if (retry) { emit('checkout_retry', retry); retry = ''; }
        if (!started.has('submit')) start('submit');
      } else if (e.target.querySelector('input[name="s"]')) emit('search_submit','full');
    }, true);
    function quote(result) {
      if (result !== lastQuote) { emit('shipping_quote', result); lastQuote = result; }
      if (result !== 'pending') finish('shipping');
    }
    listen(document, 'bsc:checkout', e => {
      const stage = e.detail?.stage;
      if (stage === 'form_validation') {
        error(document.querySelector('form[name="checkout"] [aria-invalid="true"],form[name="checkout"] .woocommerce-invalid input'));
        started.delete('submit');
      } else if (stage === 'form_validated') {
        for (const group of sections) once('checkout_section','valid',group);
        if (retry) { emit('checkout_retry', retry); retry = ''; }
        if (!started.has('submit')) start('submit');
        advance('submit');
      } else if (['city_load','order_review','shipping'].includes(stage)) quote('error');
    });
    listen(document, 'bsc:wompi', e => {
      if (!document.querySelector('[data-bsc-wompi-open]')) return;
      const state = e.detail?.state;
      if (state === 'loading') { start('wompi'); emit('wompi_load','requested'); }
      if (state === 'opening') { finish('wompi'); emit('wompi_load','available'); }
      if (['timeout','load_error','unavailable'].includes(state)) {
        finish('wompi', state === 'timeout');
        emit('wompi_load', state === 'timeout' ? 'timeout' : 'failed');
      }
      refresh();
    });
    if (window.jQuery) {
      const body = window.jQuery(document.body), form = window.jQuery('form[name="checkout"]');
      body.on('added_to_cart.bscJourney', safe(() => {
        taps.clear();
        later(() => {
          if (document.hidden) return;
          finish('add');
          const checkout = document.querySelector('.footer__shopping-cart.has-items,.checkout-button');
          const qty = document.querySelector('.bsc__quantity-controls');
          const result = checkout && examine(checkout) === 'visible' && !disabled(checkout) ? 'checkout_ready'
            : qty && examine(qty) === 'visible' ? 'quantity_only' : 'no_feedback';
          emit('cart_feedback', result);
          if (result === 'no_feedback') signal('ui_friction', result, 'add');
          advance('bag');
          refresh();
        }, 50);
      }));
      body.on('bsc_cart_change.bscJourney', safe((_ev, name, item, outcome) => {
        if (item?.item_id && ['add_to_cart','remove_from_cart'].includes(name)) {
          emit('cart_quantity_change', outcome === 'remove' ? 'remove' : name === 'add_to_cart' ? 'increase' : 'decrease');
        }
        refresh();
      }));
      body.on('updated_checkout.bscJourney', safe((_ev, response) => {
        if (response?.result !== 'success') { quote('error'); return; }
        const data = JSON.parse(document.querySelector('#bsc-ga4-checkout')?.textContent || '{}');
        if (data.shipping_state) quote(data.shipping_state);
        refresh();
      }));
      body.on('checkout_error.bscJourney', safe(() => {
        finish('submit');
        const invalid = document.querySelector('form[name="checkout"] [aria-invalid="true"],form[name="checkout"] .woocommerce-invalid input');
        if (invalid) error(invalid);
        else retry = 'submission';
        refresh();
      }));
      form.on('checkout_place_order_success.bscJourney', safe((_e, result) => {
        if (result?.result === 'success') {
          const submit = started.get('submit');
          finish('submit');
          taps.clear();
          if (submit !== undefined && active?.deliver === deliver && /\/order-pay\//.test(result.redirect || '') &&
              document.cookie.split(';').some(part => part.trim() === 'bsc_analytics_consent=granted')) {
            sessionStorage.setItem(handoff, String(Math.round(Date.now() - now() + submit)));
          }
        }
        // WooCommerce uses the last handler's return value to decide whether to redirect.
      }));
      cleanup.push(() => { body.off('.bscJourney'); form.off('.bscJourney'); });
    }
    if (config.vitals_url && screen !== 'wompi' && typeof PerformanceObserver !== 'undefined') {
      const collect = safe(() => {
        for (const name of ['LCP','INP','CLS']) {
          window.webVitals?.['on'+name]?.(safe(metric => {
            if (active?.deliver !== deliver || document.prerendering) return;
            const rating = metric.rating === 'needs-improvement' ? 'needs_improvement' : metric.rating;
            emit('web_vital', rating, name.toLowerCase(), Math.round(metric.value * 1000) / 1000);
          }));
        }
      });
      const url = new URL(config.vitals_url, location.href);
      if (url.origin === location.origin && url.pathname.endsWith('/web-vitals.iife.js')) {
        if (window.webVitals) collect();
        else {
          const script = document.createElement('script');
          script.src = url.href;
          script.referrerPolicy = 'no-referrer';
          script.onload = collect;
          script.async = true;
          document.head.appendChild(script);
          cleanup.push(() => { script.onload = null; script.remove(); });
        }
      }
    }
    return {
      deliver,
      search() {
        const at = now();
        return safe(result => {
          if (active?.deliver !== deliver || !spec.search_response.includes(result)) return;
          started.set('suggestions', at);
          finish('suggestions');
          signal('search_response', result);
        });
      },
      searchAll: () => emit('search_submit','all'),
      failure: () => { finish('add'); taps.clear(); },
      refresh,
      stop() { clearHandoff(); cleanup.forEach(fn => fn()); jobs.forEach(id => clearTimeout(id)); }
    };
  }
  window.bscJourney = {
    update: safe((deliver, config) => {
      if (!deliver) {
        const old = active;
        active = null;
        old?.stop();
      } else if (!active) active = watch(deliver, config);
      else active.refresh();
    }),
    search: safe(() => active?.search()),
    searchAll: safe(() => active?.searchAll()),
    failure: safe(() => active?.failure()),
    refresh: safe(() => active?.refresh())
  };
}());
