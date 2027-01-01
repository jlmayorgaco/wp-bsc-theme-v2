// Exercise the actual PHP panel and storefront script without external trackers or a database.
const { test, expect } = require('@playwright/test');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');

const panel = execFileSync(process.env.PHP_BIN || 'php', ['-n', '-r', `
  define('ABSPATH', __DIR__);
  function add_filter(...$args) {}
  function add_action(...$args) {}
  function bsc_ga4_consent_required() {return true;}
  function bsc_ga4_get_measurement_id() {return 'G-TEST';}
  function facebook_for_woocommerce() {}
  function esc_url($url) {return $url;}
  function esc_attr($attr) {return $attr;}
  function bsc_get_static_page_url($slug) {return '/cookies/';}
  require 'inc/analytics/consent.php';
  bsc_cookie_preferences_render();
`], { encoding: 'utf8' });
const script = fs.readFileSync('js/analytics.js', 'utf8');
const css = fs.readFileSync('style.css', 'utf8');
const origin = 'https://store.example.test';
const path = '/producto/?utm_source=instagram&utm_medium=social&utm_campaign=prueba-dem03&utm_content=reel-uno';
const ga = 'bsc_analytics_consent';
const meta = 'bsc_meta_consent';

test.beforeEach(async ({ context }) => {
  await context.route('**/*', async route => {
    const url = new URL(route.request().url());
    if (url.origin !== origin) return route.abort();
    const payment = url.pathname.includes('order-pay');
    const privateView = url.searchParams.has('bsc_meta_view') &&
      (await context.cookies(origin)).some(cookie => cookie.name === meta && cookie.value === 'granted');
    return route.fulfill({ contentType: 'text/html', body: `<!doctype html>
      <html lang="es"><meta name="viewport" content="width=device-width, initial-scale=1">
      <style>${css}</style><body class="bsc">
      <button data-bsc-cookie-open hidden>Preferencias</button>
      <div class="bsc-mobile-search-panel"></div>
      ${payment ? '<button data-bsc-wompi-open>Pagar ahora</button>' : ''}
      ${panel}
      <script id="bsc-ga4-page" type="application/json">{"event":"view_item","ecommerce":{"currency":"COP","items":[{"item_id":"fake"}]}}</script>
      <script>window.bsc_analytics={consent_required:true,measurement_id:'G-TEST',showroom_pixel:'123456',meta_tracking:${privateView}};
      window.dataLayer=[]; window.metaCalls=[]; window.fbq=(...args)=>metaCalls.push(args);
      ${script}</script></body></html>` });
  });
});

async function preferences(page) {
  return page.evaluate(() => ({
    tracker: !!document.querySelector('script[data-bsc-ga4]'),
    items: window.dataLayer.filter(args => args[1] === 'view_item').length,
    meta: window.bsc_analytics.meta_tracking,
  }));
}

test('El aviso centrado deja libre la barra de compra al configurar en móvil', async ({ page }) => {
  for (const [width, height] of [[320, 568], [390, 844], [768, 1024]]) {
    await page.setViewportSize({ width, height });
    await page.goto(origin + path);
    const panel = page.locator('[data-bsc-cookie-panel]');
    await expect(panel).toBeVisible();
    for (const label of ['Aceptar', 'Rechazar', 'Configurar']) {
      await expect(panel.getByRole('button', { name: label, exact: true })).toBeVisible();
    }
    for (const expanded of [false, true]) {
      if (expanded) await panel.locator('[data-bsc-cookie-customize]').click();
      const bounds = await panel.boundingBox();
      expect(Math.abs(bounds.y + bounds.height / 2 - height / 2)).toBeLessThan(2);
      expect(bounds.y + bounds.height).toBeLessThanOrEqual(height - 79);
      expect(await panel.evaluate(el => el.scrollWidth <= el.clientWidth)).toBe(true);
    }
  }
});

for (const [analytics, ads] of [[false, false], [true, false], [false, true], [true, true]]) {
  test(`@webkit first visit, warm cache and revocation GA=${analytics} Meta=${ads}`, async ({ page }) => {
    await page.goto(origin + path);
    const notice = page.locator('[data-bsc-cookie-panel]');
    await expect(notice).toBeVisible();
    const box = await notice.boundingBox();
    expect(box.x + box.width).toBeLessThanOrEqual(page.viewportSize().width);
    expect(box.y).toBeGreaterThan(0);
    expect(await preferences(page)).toEqual({ tracker: false, items: 0, meta: false });
    if (analytics === ads) {
      await page.locator(analytics ? '[data-bsc-cookie-accept]' : '[data-bsc-cookie-summary] [data-bsc-cookie-reject]').click();
    } else {
      await page.locator('[data-bsc-cookie-customize]').click();
      await expect(page.locator('input:checked')).toHaveCount(0);
      await page.locator('input[name=' + (analytics ? ga : meta) + ']').check();
      await page.locator('button[type=submit]').click();
    }
    const expected = { tracker: analytics, items: Number(analytics), meta: ads };
    await expect.poll(() => preferences(page)).toEqual(expected);
    await expect(notice).toBeHidden();
    for (const [key, value] of new URL(origin + path).searchParams) {
      expect(new URL(page.url()).searchParams.get(key)).toBe(value);
    }
    await page.reload();
    await expect(notice).toBeHidden();
    expect(await preferences(page)).toEqual({ ...expected, items: 0 });
    await page.locator('[data-bsc-cookie-open]').click();
    await expect(page.locator('input:checked')).toHaveCount(Number(analytics) + Number(ads));
    await page.locator('form [data-bsc-cookie-reject]').click();
    await expect.poll(async () => (await page.context().cookies(origin))
      .filter(cookie => [ga, meta].includes(cookie.name) && cookie.value === 'denied').length).toBe(2);
    // Revoking Meta already navigates out of the private view. Wait for it
    // before revisiting the public page so the two navigations cannot race.
    if (ads) await page.waitForURL(origin + path);
    await page.goto(origin + path);
    expect(await preferences(page)).toEqual({ tracker: false, items: 0, meta: false });
  });
}

test('@webkit 360px search, two tabs and payment restoration', async ({ page, context }) => {
  await page.setViewportSize({ width: 360, height: 640 });
  await page.goto(origin + path);
  const notice = page.locator('[data-bsc-cookie-panel]');
  const search = page.locator('.bsc-mobile-search-panel');
  await search.evaluate(el => el.classList.add('visible'));
  await expect(notice).toBeHidden();
  await search.evaluate(el => el.classList.remove('visible'));
  await expect(notice).toBeVisible();
  const other = await context.newPage();
  await other.goto(origin + path);
  await other.locator('[data-bsc-cookie-summary] [data-bsc-cookie-reject]').click();
  await expect(notice).toBeHidden();
  const payment = origin + '/checkout/order-pay/1/?key=fixture';
  await page.goto(payment);
  await page.evaluate(() => { window.stillPaying = true; });
  await other.locator('[data-bsc-cookie-open]').click();
  await other.locator('input[name=' + meta + ']').check();
  await other.locator('button[type=submit]').click();
  await expect(other).toHaveURL(/bsc_meta_view=1/);
  await expect(page).toHaveURL(payment);
  expect(await page.evaluate(() => window.stillPaying)).toBe(true);
  await page.goBack();
  await expect(notice).toBeHidden();
});

test('@webkit changing only Meta does not duplicate the active GA4 visit', async ({ page }) => {
  await page.goto(origin + path);
  await page.locator('[data-bsc-cookie-customize]').click();
  await page.locator('input[name=' + ga + ']').check();
  await page.locator('button[type=submit]').click();
  await expect.poll(() => preferences(page)).toEqual({ tracker: true, items: 1, meta: false });
  await page.locator('[data-bsc-cookie-open]').click();
  await page.locator('input[name=' + meta + ']').check();
  await page.locator('button[type=submit]').click();
  await expect(page).toHaveURL(/bsc_meta_view=1/);
  await expect.poll(() => preferences(page)).toEqual({ tracker: true, items: 0, meta: true });
  const config = await page.evaluate(() => window.dataLayer.find(args => args[0] === 'config')[2]);
  expect(config.send_page_view).toBe(false);
  expect(config.page_location).toBe(origin + path);
});

test('@webkit a private receipt keeps its URL and removes the order key from GA4', async ({ page, context }) => {
  await context.addCookies([ga, meta].map(name => ({ url: origin, name, value: 'granted' })));
  const receipt = origin + '/checkout/order-received/123/?key=test-only&bsc_wompi_transaction_id=tx123';
  await page.goto(receipt);
  await expect.poll(() => preferences(page)).toEqual({ tracker: true, items: 1, meta: false });
  await expect(page).toHaveURL(receipt);
  const config = await page.evaluate(() => window.dataLayer.find(args => args[0] === 'config')[2]);
  expect(config.page_location).toBe(origin + '/checkout/');
  expect(config.page_title).toBe('Checkout');
  expect(JSON.stringify(config)).not.toContain('test-only');
});

test('@webkit a campaign retains safe ad IDs but excludes phone, email, private URLs and fragments', async ({ context, page }) => {
  await context.addCookies([
    { url: origin, name: ga, value: 'granted' },
    { url: origin, name: meta, value: 'denied' },
  ]);
  const params = new URLSearchParams({
    utm_source: 'instagram', utm_medium: 'paid_social', utm_id: '120000000000000001',
    utm_content: '+57 300 000 0011', utm_term: 'qa%40example.invalid',
    gclid: 'EAdTest1234567890abc', email: 'private@example.invalid',
  });
  const target = origin + '/producto/?' + params + '#example-secret';
  await page.goto(target, { referer: origin + '/?utm_source=3000000011' });
  const config = await page.evaluate(() => window.dataLayer.find(args => args[0] === 'config')[2]);
  const location = new URL(config.page_location);
  expect(Object.fromEntries(location.searchParams)).toEqual({
    utm_source: 'instagram', utm_medium: 'paid_social', utm_id: '120000000000000001',
    gclid: 'EAdTest1234567890abc',
  });
  expect(config.page_referrer).toBe(origin + '/');
  expect(JSON.stringify(config)).not.toMatch(/private|example-secret|0011|invalid/);
  expect(page.url()).toBe(target);
});

test('@webkit WhatsApp counts an optional click only, without a destination or text', async ({ page }) => {
  await page.goto(origin + path);
  const click = async (url, className = 'whatsapp-float') => page.evaluate(({ url, className }) => {
    const link = document.createElement('a');
    link.className = className;
    link.href = url;
    link.innerHTML = '<span>Prueba local</span>';
    document.body.appendChild(link);
    let blockedByTheme;
    window.addEventListener('click', event => {
      blockedByTheme = event.defaultPrevented;
      event.preventDefault(); // No navigation, app launch, number lookup or contact.
    }, { once: true });
    link.querySelector('span').click();
    link.remove();
    return blockedByTheme;
  }, { url, className });
  const events = () => page.evaluate(() => window.dataLayer.filter(args => args[1] === 'whatsapp_click').map(args => args[2]));
  const target = 'https://api.whatsapp.com/send?phone=0000000000&text=private-demo';
  expect(await click(target)).toBe(false);
  expect(await events()).toEqual([]);
  await page.locator('[data-bsc-cookie-customize]').click();
  await page.locator('input[name=' + ga + ']').check();
  await page.locator('button[type=submit]').click();
  expect(await click(target)).toBe(false);
  await click('https://wa.me.invalid/0000000000');
  await click('https://wa.me/0000000000?text=private-demo', 'bsc__contact-card');
  expect(await events()).toEqual([
    { send_to: 'G-TEST', placement: 'floating' },
    { send_to: 'G-TEST', placement: 'contact' },
  ]);
  await page.evaluate(() => {
    document.cookie = '_ga=fixture; Path=/';
    document.cookie = '_ga_TEST=fixture; Path=/';
  });
  await page.locator('[data-bsc-cookie-open]').click();
  await page.locator('form [data-bsc-cookie-reject]').click();
  expect(await click(target)).toBe(false);
  expect(await events()).toHaveLength(2);
  expect(await page.evaluate(() => document.cookie)).not.toMatch(/(?:^|;\s*)_ga(?:_TEST)?=/);
  expect(page.url()).toBe(origin + path);
});

test('@webkit WooCommerce cannot re-enable attribution on denied or private payment pages', async ({ page, context }) => {
  await context.addCookies([
    { url: origin, name: ga, value: 'denied' },
    { url: origin, name: meta, value: 'denied' },
  ]);
  const check = async upstream => page.evaluate(allowed => {
    const changes = [];
    const tracker = { params: {}, setOrderTracking(value) { changes.push(value); this.params.allowTracking = value; } };
    window.bscPrepareOrderAttribution(tracker, allowed);
    const initial = tracker.params.allowTracking;
    window.bscBindOrderAttribution(tracker);
    tracker.setOrderTracking(true);
    return { initial, changes };
  }, upstream);
  await page.goto(origin + path);
  expect(await check(true)).toEqual({ initial: false, changes: [] });
  await context.addCookies([{ url: origin, name: ga, value: 'granted' }]);
  await page.goto(origin + path);
  expect(await check(false)).toEqual({ initial: false, changes: [] });
  expect(await check(true)).toEqual({ initial: true, changes: [] });
  const payment = origin + '/checkout/order-pay/1/?key=example-secret';
  await page.goto(payment);
  expect(await check(true)).toEqual({ initial: false, changes: [] });
  expect(page.url()).toBe(payment);
});

test('El contacto del showroom requiere permiso de Meta y no comunica la URL ni una reserva', async ({ page, context }) => {
  await context.addCookies([
    { url: origin, name: ga, value: 'denied' },
    { url: origin, name: meta, value: 'granted' },
  ]);
  await page.goto(origin + '/contact-us/?bsc_meta_view=1');
  const result = await page.evaluate(() => {
    const main = document.createElement('main');
    document.body.appendChild(main);
    main.innerHTML = '<a href="https://api.whatsapp.com/send?phone=000&text=private" data-bsc-intent="showroom_stock">Agendar visita</a>';
    const link = main.querySelector('a');
    link.addEventListener('click', e => e.preventDefault());
    link.click();
    link.dataset.bscIntent = 'showroom_pickup';
    link.click();
    document.cookie = 'bsc_meta_consent=denied; path=/';
    link.click();
    return window.metaCalls.filter(args => args[2] === 'Contact' || args[2] === 'Schedule');
  });
  expect(result).toEqual([
    ['trackSingle', '123456', 'Contact', { content_name: 'showroom_visit' }],
    ['trackSingle', '123456', 'Contact', { content_name: 'showroom_pickup' }],
  ]);
});
