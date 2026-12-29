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
    const data = list ? { event: 'view_item_list', ecommerce } : { cart: 'basket-1', ecommerce };
    return route.fulfill({ contentType: 'text/html', body: `<!doctype html>
      <html lang="es"><title>Compra 300 123 4567</title><body>
      <form name="checkout">
        <input name="billing_email" value="sample@example.test">
        ${radios ? '<input type="radio" name="payment_method" value="other">' : ''}
        <input type="${radios ? 'radio' : 'hidden'}" name="payment_method" value="wompi" ${radios ? 'checked' : ''}>
      </form>
      <script type="application/json" id="bsc-ga4-${list ? 'page' : 'checkout'}">${JSON.stringify(data)}</script>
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
    const success = () => form.triggerHandler('checkout_place_order_success', [{ result: 'success' }, {}]);
    const proceeds = success() !== false && success() !== false;
    return { beforeShipping, beforeOrder, proceeds, calls: window.measurements, events: events() };
  });
}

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
    expect(result.events).toEqual(['begin_checkout', 'add_shipping_info', 'add_payment_info']);
    const config = result.calls.find(args => args[0] === 'config')[2];
    expect(config.page_location).toBe(origin + '/' + method + '/?utm_source=qa');
    expect(config.page_referrer).toBe(origin + '/checkout/');
    expect(config.page_title).toBe('Tienda');
    expect(page.url()).toBe(target);
    expect(JSON.stringify(result.calls)).not.toMatch(/sample|fixture|789|token|billing_email|4567/);
    const events = result.calls.filter(args => args[0] === 'event');
    expect(events[1][2].shipping_tier).toBe('Nacional');
    expect(events[2][2]).toMatchObject({ payment_type: 'wompi', currency: 'COP', value: 34000,
      items: [{ item_id: 'P01', price: 17000, quantity: 2 }] });
    await expect(page.locator('input[name=bsc_ga4_client_id]')).toHaveValue('100.101');
    await expect(page.locator('input[name=bsc_ga4_session_id]')).toHaveValue('1700000000');
    await page.reload();
    expect((await completeCheckout(page)).events).toEqual([]);
  });
}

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
