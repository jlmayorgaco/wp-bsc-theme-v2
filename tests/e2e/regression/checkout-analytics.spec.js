// Isolated browser with the storefront script and WordPress jQuery. All network requests are intercepted.
const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const jquery = process.env.BSC_TEST_JQUERY || '../../../wp-includes/js/jquery/jquery.min.js';
const analytics = fs.readFileSync('js/analytics.js', 'utf8');
const origin = 'https://store.example.test';
const ga = 'bsc_analytics_consent';
const meta = 'bsc_meta_consent';

async function storefront(context, analyticsAllowed = true) {
  test.skip(!fs.existsSync(jquery), 'Install WordPress beside the theme or supply BSC_TEST_JQUERY.');
  await context.addCookies([
    { url: origin, name: ga, value: analyticsAllowed ? 'granted' : 'denied' },
    { url: origin, name: meta, value: 'granted' },
  ]);
  await context.route('**/*', async route => {
    const url = new URL(route.request().url());
    if (url.origin !== origin) return route.abort();
    if (url.pathname === '/jquery.js') return route.fulfill({ path: jquery, contentType: 'application/javascript' });
    if (url.pathname === '/analytics.js') return route.fulfill({ body: analytics, contentType: 'application/javascript' });
    const empty = url.pathname === '/empty/';
    const list = url.searchParams.has('s');
    const broken = url.pathname === '/broken/';
    const radios = url.pathname === '/radio/';
    const item = { item_id: url.searchParams.get('s') === 'solar' ? 'P02' : 'P01', price: 17000, quantity: 2 };
    const ecommerce = { currency: 'COP', value: 34000, items: empty ? [] : [item] };
    const pageEvent = list ? 'view_item_list'
      : ({ '/product/': 'view_item', '/cart/': 'view_cart', '/confirmed/': 'purchase' })[url.pathname];
    const data = pageEvent ? { event: pageEvent, ecommerce } : { cart: 'basket-1', ecommerce };
    if (pageEvent === 'purchase') {
      data.key = 'bsc_ga4_paid_purchase_41';
      data.ecommerce.transaction_id = 'QA41';
    }
    return route.fulfill({ contentType: 'text/html', body: `<!doctype html>
      <html lang="es"><title>Compra 300 123 4567</title><body>
      <form name="checkout">
        <input name="billing_email" value="sample@example.test">
        ${radios ? '<input type="radio" name="payment_method" value="other">' : ''}
        <input type="${radios ? 'radio' : 'hidden'}" name="payment_method" value="wompi" ${radios ? 'checked' : ''}>
      </form>
      <div data-bsc-list-item="P01"><a href="#product">Producto</a></div>
      ${url.searchParams.has('soldout') ? '<a data-bsc-alternative="P02" href="#other">Otro producto</a><script type="application/json" id="bsc-ga4-alternatives">{"currency":"COP","item_list_id":"sold_out_alternatives","items":[{"item_id":"P02","price":57000,"quantity":1}]}</script>' : ''}
      <button data-product_sku="P01" data-quantity="2" data-product_price="17000">Agregar</button>
      <script type="application/json" id="bsc-ga4-${pageEvent ? 'page' : 'checkout'}">${JSON.stringify(data)}</script>
      <script type="application/json" id="bsc-meta-purchase">${broken ? '{"pixel":"11","event_id":"42","data":{}}' : 'invalid JSON'}</script>
      <script src="/jquery.js"></script>
      <script>
      window.bsc_analytics = { consent_required: true, measurement_id: 'G-TEST', meta_tracking: true };
      window.measurements = [];
      window.fbq = () => { throw new Error('Meta unavailable'); };
      window.gtag = (...args) => {
        if (${broken}) throw new Error('Analytics unavailable');
        if (args[0] === 'get') return args[3](args[2] === 'client_id' ? '100.101' : '1700000000');
        window.measurements.push(args);
      };
      </script>
      <script src="/analytics.js"></script>
      <script>jQuery(() => { window.readyForCheckout = true; });</script>
      </body></html>` });
  });
}

async function completeCheckout(page) {
  await page.waitForFunction(() => window.readyForCheckout);
  return page.evaluate(() => {
    const $ = window.jQuery;
    const form = $('form[name="checkout"]');
    const node = $('#bsc-ga4-checkout');
    const data = JSON.parse(node.text());
    data.shipping_tier = 'Nacional';
    node.text(JSON.stringify(data));
    const events = () => window.measurements.filter(args => args[0] === 'event').map(args => args[1]);
    $(document.body).trigger('updated_checkout', [{ result: 'failure' }]);
    const beforeShipping = events();
    $(document.body).trigger('updated_checkout', [{ result: 'success' }]);
    $(document.body).trigger('updated_checkout', [{ result: 'success' }]);
    const beforeOrder = events();
    const validate = () => document.dispatchEvent(new CustomEvent('bsc:checkout', { detail: { stage: 'form_validated' } }));
    validate();
    validate();
    const success = () => form.triggerHandler('checkout_place_order_success', [{ result: 'success' }, {}]);
    const proceeds = success() !== false && success() !== false;
    return { beforeShipping, beforeOrder, proceeds, calls: window.measurements, events: events() };
  });
}

test('@webkit late Google identifiers are retried without delaying payment or surviving a permission change', async ({ page, context }) => {
  await storefront(context);
  await context.addCookies([{ url: origin, name: 'bsc_ga4_order_consent', value: 'invalid' }]);
  await page.goto(origin + '/checkout/');
  await page.waitForFunction(() => window.readyForCheckout);
  const result = await page.evaluate(() => {
    const form = document.forms.checkout;
    const client = () => form.elements.bsc_ga4_client_id?.value;
    const initial = client();
    form.elements.bsc_ga4_client_id.remove();
    let callbacks = [];
    window.gtag = (op, id, name, cb) => { if (op === 'get') callbacks.push([name, cb]); };
    const update = () => window.jQuery(document.body).trigger('updated_checkout', [{ result: 'success' }]);
    update();
    const fields = callbacks.map(([name]) => name);
    callbacks[0][1]('bad-format');
    const invalid = client();
    update();
    callbacks[1][1]('123.999');
    const recovered = new FormData(form).get('bsc_ga4_client_id');
    form.elements.bsc_ga4_client_id.remove();
    const proceeds = form.dispatchEvent(new Event('submit', { cancelable: true }));
    document.cookie = 'bsc_ga4_order_consent=' + 'a'.repeat(32) + '; Path=/';
    callbacks[2][1]('999.999');
    const rotated = client();
    callbacks = [];
    update();
    document.cookie = 'bsc_analytics_consent=denied; Path=/';
    for (const [field, cb] of callbacks) cb(field === 'client_id' ? '222.333' : 1700000001);
    return { initial, fields, invalid, recovered, proceeds, rotated, denied: client(),
      session: form.elements.bsc_ga4_session_id?.value };
  });
  expect(result).toEqual({ initial: '100.101', fields: ['client_id'], invalid: undefined, recovered: '123.999',
    proceeds: true, rotated: undefined, denied: undefined, session: undefined });
});

test('@webkit reviewed alternatives expose a list and selection only with consent', async ({ page, context }) => {
  await storefront(context);
  for (const allowed of [true, false]) {
    if (!allowed) await context.addCookies([{ url: origin, name: ga, value: 'denied' }]);
    await page.goto(origin + '/product/?soldout=1');
    await page.locator('[data-bsc-alternative]').click();
    const calls = await page.evaluate(() => window.measurements.filter(args => args[0] === 'event'));
    expect(calls.map(args => args[1])).toEqual(allowed ? ['view_item', 'view_item_list', 'select_item'] : []);
    if (allowed) expect(calls.at(-1)[2]).toMatchObject({ item_list_id: 'sold_out_alternatives', items: [{ item_id: 'P02' }] });
  }
});

test('@webkit VEN-10 consented browser journey in COP with a single purchase after reload', async ({ page, context }) => {
  await storefront(context);
  const seen = [];
  async function visit(path) {
    await page.goto(origin + path);
    await page.waitForFunction(() => window.readyForCheckout);
  }
  async function collect() {
    seen.push(...await page.evaluate(() => window.measurements.filter(args => args[0] === 'event')));
  }
  await visit('/?s=crema');
  await page.locator('[data-bsc-list-item] a').click();
  await collect();
  await visit('/product/');
  await page.evaluate(() => {
    const $ = window.jQuery;
    $(document.body).trigger('added_to_cart', [{}, 'qa', $('button[data-product_sku]')]);
  });
  await collect();
  await visit('/cart/');
  await collect();
  await visit('/hidden/');
  expect((await completeCheckout(page)).proceeds).toBe(true);
  await collect();
  await visit('/confirmed/');
  await collect();
  await page.reload();
  await page.waitForFunction(() => window.readyForCheckout);
  await collect();
  expect(seen.map(args => args[1])).toEqual([
    'view_item_list', 'select_item', 'view_item', 'add_to_cart', 'view_cart',
    'begin_checkout', 'add_shipping_info', 'form_validated', 'add_payment_info', 'checkout_accepted', 'purchase',
  ]);
  for (const [, name, data] of seen) {
    if (name === 'form_validated' || name === 'checkout_accepted') {
      expect(data).toEqual({ send_to: 'G-TEST', checkout_stage: name });
      continue;
    }
    expect(data).toMatchObject({ send_to: 'G-TEST', currency: 'COP', value: 34000,
      items: [{ item_id: 'P01', price: 17000, quantity: 2 }] });
  }
  expect(seen.at(-1)[2].transaction_id).toBe('QA41');
  expect(JSON.stringify(seen)).not.toMatch(/sample|billing_email|4567|@/);
});

for (const method of ['hidden', 'radio']) {
  test('@webkit checkout events use the selected ' + method + ' method once, without checkout credentials', async ({ page, context }) => {
    await storefront(context);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const target = origin + '/' + method + '/?utm_source=qa&billing_email=sample%40example.test&extra=fixture#token';
    await page.goto(target, { referer: origin + '/checkout/order-pay/789/?key=sample-secret' });
    const result = await completeCheckout(page);
    expect(errors).toEqual([]);
    expect(result.proceeds).toBe(true);
    expect(result.beforeShipping).toEqual(['begin_checkout']);
    expect(result.beforeOrder).toEqual(['begin_checkout', 'add_shipping_info']);
    expect(result.events).toEqual(['begin_checkout', 'add_shipping_info', 'form_validated', 'add_payment_info', 'checkout_accepted']);
    const config = result.calls.find(args => args[0] === 'config')[2];
    expect(config.page_location).toBe(origin + '/' + method + '/?utm_source=qa');
    expect(config.page_referrer).toBe(origin + '/checkout/');
    expect(config.page_title).toBe('Tienda');
    expect(page.url()).toBe(target);
    expect(JSON.stringify(result.calls)).not.toMatch(/sample|fixture|789|token|billing_email|4567/);
    const events = result.calls.filter(args => args[0] === 'event');
    expect(events[1][2].shipping_tier).toBe('Nacional');
    expect(events[3][2]).toMatchObject({ payment_type: 'wompi', currency: 'COP', value: 34000,
      items: [{ item_id: 'P01', price: 17000, quantity: 2 }] });
    await expect(page.locator('input[name=bsc_ga4_client_id]')).toHaveValue('100.101');
    await expect(page.locator('input[name=bsc_ga4_session_id]')).toHaveValue('1700000000');
    await page.reload();
    expect((await completeCheckout(page)).events).toEqual([]);
  });
}

test('@webkit checkout errors are counted without text or customer data, only with consent', async ({ page, context }) => {
  await storefront(context);
  for (const path of ['/radio/', '/empty/', '/denied/']) {
    if (path === '/denied/') await context.addCookies([{ url: origin, name: ga, value: 'denied' }]);
    await page.goto(origin + path);
    await page.waitForFunction(() => window.readyForCheckout);
    const errors = await page.evaluate(() => {
      for (let i = 0; i < 2; i++) {
        window.jQuery(document.body).trigger('checkout_error', ['<p>sample@example.test 3001234567</p>']);
      }
      return window.measurements.filter(args => args[1] === 'checkout_error');
    });
    expect(errors).toEqual(path === '/radio/'
      ? [['event', 'checkout_error', { send_to: 'G-TEST', checkout_stage: 'order_submission' }]] : []);
  }
});

test('@webkit checkout uses the current shipping notice without reading its contents', async ({ page, context }) => {
  await storefront(context);
  for (const allowed of [true, false]) {
    if (!allowed) await context.addCookies([{ url: origin, name: ga, value: 'denied' }]);
    await page.goto(origin + '/radio/');
    const signals = await page.evaluate(() => {
      const group = document.createElement('div');
      group.className = 'woocommerce-NoticeGroup-checkout';
      document.querySelector('form[name="checkout"]').prepend(group);
      for (const code of ['shipping', 'shipping', 'unexpected']) {
        group.innerHTML = '<li data-bsc-checkout-stage="' + code + '">shipping sample@example.test</li>';
        window.jQuery(document.body).trigger('checkout_error', [group.innerHTML]);
      }
      return window.measurements.filter(args => args[1] === 'checkout_error');
    });
    expect(signals).toEqual(allowed ? ['shipping', 'order_submission']
      .map(stage => ['event', 'checkout_error', { send_to: 'G-TEST', checkout_stage: stage }]) : []);
  }
});

test('@webkit stages are allowlisted and deduplicated independently with consent', async ({ page, context }) => {
  await storefront(context);
  for (const allowed of [true, false]) {
    if (!allowed) await context.addCookies([{ url: origin, name: ga, value: 'denied' }]);
    await page.goto(origin + '/radio/');
    const signals = await page.evaluate(() => {
      for (const stage of ['city_load', 'city_load', 'order_review', 'gateway_unavailable', 'form_validation', 'sample@example.test']) {
        document.dispatchEvent(new CustomEvent('bsc:checkout', { detail: { stage, message: 'private' } }));
      }
      return window.measurements.filter(args => args[1] === 'checkout_error');
    });
    expect(signals).toEqual(allowed ? ['city_load', 'order_review', 'gateway_unavailable', 'form_validation']
      .map(stage => ['event', 'checkout_error', { send_to: 'G-TEST', checkout_stage: stage }]) : []);
  }
});

test('@webkit Wompi signals never carry a payment URL or imply a confirmed transaction', async ({ page, context }) => {
  await storefront(context);
  for (const allowed of [true, false]) {
    if (!allowed) await context.addCookies([{ url: origin, name: ga, value: 'denied' }]);
    await page.goto(origin + '/checkout/order-pay/789/?key=sample-secret');
    const calls = await page.evaluate(() => {
      const send = state => document.dispatchEvent(new CustomEvent('bsc:wompi', { detail: { state, id: 'secret', url: location.href } }));
      send('closed');
      document.body.insertAdjacentHTML('beforeend', '<button data-bsc-wompi-open></button>');
      ['load_error', 'load_error', 'unavailable', 'open_error', 'timeout', 'timeout', 'web_checkout',
        'opening', 'waiting', 'return', 'APPROVED', 'DECLINED', 'secret'].forEach(send);
      return window.measurements;
    });
    expect(JSON.stringify(calls)).not.toMatch(/789|secret|sample|order-pay|APPROVED|DECLINED/);
    const signals = calls.filter(args => args[0] === 'event' && args[1] !== 'begin_checkout');
    const failures = ['load_error', 'unavailable', 'open_error', 'timeout'];
    expect(signals).toEqual(allowed ? [...failures, 'web_checkout', 'opening', 'waiting', 'return']
      .map(state => ['event', failures.includes(state) ? 'checkout_error' : 'wompi_step',
        { send_to: 'G-TEST', checkout_stage: 'wompi_' + state }]) : []);
  }
});

test('@webkit returning after checkout inactivity starts another attempt without clearing purchases', async ({ page, context }) => {
  await storefront(context);
  await page.goto(origin + '/hidden/');
  await completeCheckout(page);
  await page.evaluate(() => {
    sessionStorage.setItem('bsc_ga4_paid_purchase_10', '1');
    sessionStorage.setItem('bsc_ga4_checkout_activity_basket-1', String(Date.now() - 31 * 60 * 1000));
  });
  await page.reload();
  expect((await completeCheckout(page)).events).toEqual(['begin_checkout', 'add_shipping_info', 'form_validated', 'add_payment_info', 'checkout_accepted']);
  expect(await page.evaluate(() => sessionStorage.getItem('bsc_ga4_paid_purchase_10'))).toBe('1');
});

test('@webkit empty cart, denied consent and broken tags cannot block the payment redirect', async ({ page, context }) => {
  await storefront(context);
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  for (const path of ['/empty/', '/broken/', '/denied/']) {
    if (path === '/denied/') await context.addCookies([{ url: origin, name: ga, value: 'denied' }]);
    await page.goto(origin + path);
    const result = await completeCheckout(page);
    expect(result.proceeds).toBe(true);
    expect(result.events).toEqual([]);
    if (path === '/denied/') {
      expect(result.calls).toEqual([]);
      await expect(page.locator('input[name^=bsc_ga4_]')).toHaveCount(0);
    }
  }
  expect(errors).toEqual([]);
});

test('@webkit different searches on one path use the visible list and omit contact details', async ({ page, context }) => {
  await storefront(context);
  const items = [];
  for (const term of ['crema', 'solar', 'sample@example.test', '300 123 4567']) {
    await page.goto(origin + '/?s=' + encodeURIComponent(term));
    const calls = await page.evaluate(() => window.measurements);
    expect(JSON.stringify(calls)).not.toMatch(/sample|4567/);
    items.push(calls.find(args => args[1] === 'view_item_list')?.[2].items[0].item_id);
  }
  expect(items).toEqual(['P01', 'P02', 'P01', 'P01']);
});

test('@webkit search analytics preserve only numeric result page numbers', async ({ page, context }) => {
  await storefront(context);
  for (const value of ['2', 'invalid-string', '123456789', '0']) {
    await page.goto(origin + '/?s=skincare&bsc_search_page=' + value);
    const config = await page.evaluate(() => window.measurements.find(call => call[0] === 'config')[2]);
    expect(config.page_location).toBe(origin + '/?s=skincare' + (value === '2' ? '&bsc_search_page=2' : ''));
  }
});
