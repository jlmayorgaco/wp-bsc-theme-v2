const { test, expect } = require('@playwright/test');

// Exercise the storefront itself. Cart mutations and analytics collectors never leave the browser.
test('@webkit keeps the bag inside the card through an error, a double click and back navigation', async ({ page, baseURL }) => {
  test.skip(new URL(baseURL).hostname !== 'bsc.local', 'Only run against the local storefront.');
  const origin = 'https://bsc.local';
  const items = [];
  let adds = 0;
  const deltas = [];
  let productId;
  await page.context().addCookies([
    { url: origin, name: 'bsc_analytics_consent', value: 'granted' },
    { url: origin, name: 'bsc_meta_consent', value: 'denied' },
  ]);
  await page.route('**/*', async route => {
    const request = route.request();
    const url = new URL(request.url());
    if (url.hostname !== 'bsc.local') return route.abort();
    const action = new URLSearchParams(request.postData() || '').get('action');
    if (action === 'bsc_get_cart_quantities') return route.fulfill({ json: { success: true, data: items } });
    if (action === 'update_cart_quantity') {
      const delta = Number(new URLSearchParams(request.postData()).get('quantity'));
      deltas.push(delta);
      const qty = items[0].quantity + delta;
      if (qty === 0) items.length = 0;
      else items[0].quantity = qty;
      return route.fulfill({ json: { success: true, data: {
        new_qty: qty, cart_count: qty, removed: qty === 0, product_id: productId, stock_total: 2,
        cart_item_key: 'test', bsc_event_item: { item_id: 'fixture', price: 80000, quantity: 1 },
      } } });
    }
    if (action === 'bsc_add_to_cart') {
      adds++;
      if (adds === 1) return route.abort('failed');
      if (adds === 2) return route.fulfill({ status: 429, json: {
        success: false, data: { status: 'rate_limited', retry_after: 7 },
      } });
      if (adds === 3) return route.fulfill({ status: 503, json: {
        success: false, data: { status: 'cart_busy', retry_after: 2, message: 'Tu bolsa no cambió. Intenta de nuevo en unos segundos.' },
      } });
      items.push({ key: 'test', product_id: productId, quantity: 1, stock_total: 2 });
      return route.fulfill({ json: {
        cart_count: 1,
        cart_hash: 'fixture',
        bsc_cart_item: items[0],
        bsc_confirmation: { quantity: 1, subtotal: '$80.000', shipping: 'Te faltan $220.000 para el envío gratis.' },
        bsc_event_item: { item_id: 'fixture', price: 80000, quantity: 1 },
        fragments: { 'a.cart-contents': '<a class="cart-contents"><span class="count">1</span></a>' },
      } });
    }
    if (request.method() === 'POST') return route.fulfill({ json: { success: true } });
    if (url.pathname.endsWith('/js/analytics.js')) {
      const response = await route.fetch();
      return route.fulfill({ response, body: "window.bsc_analytics.measurement_id='G-TEST';" + await response.text() });
    }
    return route.continue();
  });
  await page.goto(origin, { waitUntil: 'domcontentloaded' });
  const first = page.locator('.bsc__product-card .bsc__button-add-to-cart:visible:not([disabled])').first();
  productId = Number(await first.getAttribute('data-product_id'));
  await first.evaluate(el => el.closest('.bsc__product-card').setAttribute('data-test-bag', ''));
  const card = page.locator('[data-test-bag]');
  const button = card.locator('.bsc__button-add-to-cart');
  const controls = card.locator('.bsc__quantity-controls');
  const events = () => page.evaluate(() => window.dataLayer.filter(row => row[1] === 'add_to_cart').length);
  await button.click();
  await expect(card.getByRole('alert')).toBeVisible();
  await expect(button).toBeVisible();
  expect(await events()).toBe(0);
  await button.click();
  await expect(card.getByRole('alert')).toContainText('7 segundos');
  expect(adds).toBe(2);
  await button.click();
  await expect(card.getByRole('alert')).toContainText('Tu bolsa no cambió');
  await expect(controls).toHaveCount(0);
  await expect(page.locator('.footer__cart-count').first()).toHaveText('0');
  expect(adds).toBe(3);
  expect(await events()).toBe(0);
  await button.evaluate(el => { el.click(); el.click(); });
  await expect(controls).toBeVisible();
  await expect(button).toBeHidden();
  await expect(controls.locator('.bsc__qty-plus')).toBeEnabled();
  await expect(controls.locator('.bsc__qty-minus')).toBeEnabled();
  expect((await controls.boundingBox()).width).toBeGreaterThan(110);
  await expect(page.locator('dialog[open]')).toHaveCount(0);
  const quantity = controls.locator('.bsc__qty-value');
  await expect(quantity).toHaveText('1');
  expect(await quantity.evaluate(el => getComputedStyle(el, '::after').content)).toBe('none');
  const cart = page.locator('.footer__shopping-cart.has-items');
  await expect(cart).toHaveAttribute('href', /checkout/);
  await expect(cart.locator('svg.bsc-icon--bag')).toBeVisible();
  await expect(cart).toHaveText('1');
  expect(await cart.evaluate(el => getComputedStyle(el, '::after').content)).toBe('none');
  await expect(cart).toHaveAccessibleName('Ir a pagar con 1 producto');
  await expect(page.locator('#bsc-cart-update')).toContainText('Subtotal $80.000');
  await expect(page.locator('.footer__cart-count').first()).toHaveText('1');
  expect(adds).toBe(4);
  expect(await events()).toBe(1);
  await controls.locator('.bsc__qty-plus').click();
  await expect(quantity).toHaveText('2');
  await expect(controls.locator('.bsc__qty-plus')).toBeDisabled();
  await expect(cart).toHaveText('2');
  await expect(cart.locator('svg.bsc-icon--bag')).toBeVisible();
  expect(await events()).toBe(2);
  await controls.locator('.bsc__qty-minus').click();
  await expect(quantity).toHaveText('1');
  await controls.locator('.bsc__qty-minus').click();
  await expect(controls).toHaveCount(0);
  expect(deltas).toEqual([1, -1, -1]);
  // Restore from a stale snapshot on Back, then reconcile against the empty cart.
  await button.click();
  await expect(controls).toBeVisible();
  expect(await events()).toBe(3);
  items.length = 0;
  await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true })));
  await expect(controls).toHaveCount(0);
  await expect(button).toBeVisible();
  await expect(page.locator('.footer__cart-count').first()).toHaveText('0');
  expect(await events()).toBe(3);
});
