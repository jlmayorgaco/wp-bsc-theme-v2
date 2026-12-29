const { test, expect } = require('@playwright/test');

const origin = 'https://bsc.local';
const category = '/product-category/group-skin-care/sk-rutina/sk-rutina-s4-tonicos/';

async function localStore(page, baseURL, allowBag = false) {
  test.skip(new URL(baseURL).hostname !== 'bsc.local', 'Local storefront only');
  const actions = [];
  const errors = [];
  let coupons = [];
  page.on('pageerror', error => errors.push(error.name));
  await page.route('**/*', async route => {
    const request = route.request();
    const url = new URL(request.url());
    if (url.origin !== origin) return route.abort();
    const params = new URLSearchParams(request.postData() || '');
    const action = params.get('action') || url.searchParams.get('wc-ajax');
    if (action) actions.push(action);
    if (action === 'apply_coupon') {
      coupons = [{ code: params.get('coupon_code') }];
      return route.fulfill({ json: { success: true, data: {} } });
    }
    if (action === 'remove_coupon') {
      coupons = [];
      return route.fulfill({ json: { success: true, data: {} } });
    }
    if (action === 'get_applied_coupons') return route.fulfill({ json: { success: true, data: { coupons } } });
    if (request.method() !== 'GET') {
      const allowed = ['get_refreshed_fragments', 'update_order_review', 'bsc_get_cart_quantities', 'bsc_reload_city_fields'];
      if (allowBag) allowed.push('bsc_add_to_cart');
      if (!allowed.includes(action)) return route.abort();
    }
    return route.continue();
  });
  return { actions, errors };
}

test('@webkit empty search navigates to the shop without adding a phantom line', async ({ page, baseURL }) => {
  const { actions, errors } = await localStore(page, baseURL);
  await page.goto(origin + '/?s=sincoincidenciazzqa');
  const link = page.getByRole('link', { name: 'Volver a la tienda' }).first();
  await expect(link).toBeVisible();
  await expect(link).not.toHaveClass(/bsc__button-add-to-cart/);
  // Reproduce an older page still served from cache.
  await link.evaluate(el => el.classList.add('bsc__button-add-to-cart'));
  await link.click();
  await expect(page).toHaveURL(origin + '/shop/');
  expect(actions).not.toContain('bsc_add_to_cart');
  expect(actions).not.toContain('bsc_get_cart_quantities');
  await expect(page.locator('.bsc-kb-card__link')).toHaveCount(3);
  expect(errors).toEqual([]);
});

test('@webkit product-only search and a missing link lead back to real results', async ({ page, baseURL }) => {
  const { errors } = await localStore(page, baseURL);
  await page.goto(origin + '/?s=serum&post_type=product');
  await expect(page.locator('main h1')).toContainText('serum');
  await expect(page.locator('meta[name="robots"]')).toHaveAttribute('content', /noindex/);
  const cards = page.locator('.bsc__search-page .bsc__product-card');
  await expect(cards.first()).toBeVisible();
  const first = await cards.first().locator('a[href]').first().getAttribute('href');
  const missing = await page.goto(origin + '/producto-inexistente-qa/');
  expect(missing.status()).toBe(404);
  await expect(page.locator('main h1')).toHaveCount(1);
  await expect(page.locator('meta[name=robots]')).toHaveAttribute('content', /noindex/);
  await expect(page.locator('link[rel=canonical]')).toHaveCount(0);
  await page.locator('#bsc-search-results-input').fill('serum');
  await page.locator('#bsc-search-results-input').press('Enter');
  await expect(cards.first().locator('a[href]').first()).toHaveAttribute('href', first);
  expect(errors).toEqual([]);
});

test('@webkit paginated catalog has a self canonical and a matching visible ItemList', async ({ page, baseURL }) => {
  await localStore(page, baseURL);
  await page.goto(origin + category);
  const next = page.locator('a.page-numbers[href*="/page/2/"]').first();
  test.skip(!await next.count(), 'Local catalog needs more than one page of toners');
  const target = new URL(await next.getAttribute('href'), page.url());
  expect(target.pathname).toBe(category + 'page/2/');
  target.searchParams.set('utm_source', 'qa');
  const response = await page.goto(target.href);
  expect(response.status()).toBe(200);
  await expect(page.locator('h1')).toHaveCount(1);
  await expect(page.locator('link[rel=canonical]')).toHaveAttribute('href', origin + category + 'page/2/');
  await expect(page).toHaveTitle(/Página 2/);
  await expect(page.locator('meta[property="og:title"]')).toHaveAttribute('content', await page.title());
  const list = await page.evaluate(() => {
    const schema = [...document.querySelectorAll('script[type="application/ld+json"]')]
      .map(script => JSON.parse(script.textContent)).find(entry => entry['@type'] === 'ItemList');
    return {
      schema: schema?.itemListElement.map(item => item.url),
      visible: [...document.querySelectorAll('#bscProductsContainer .bsc__product-card')].map(item => item.querySelector('a[href]').href),
    };
  });
  expect(list.visible.length).toBeGreaterThan(0);
  expect(list.schema).toEqual(list.visible);
});

test('@webkit classic checkout skips block prefetch and preserves coupon and cart controls', async ({ page, baseURL }) => {
  const { actions, errors } = await localStore(page, baseURL, true);
  await page.goto(origin + '/');
  await page.locator('.bsc__product-card .bsc__button-add-to-cart:visible:not([disabled])').first().click();
  const bag = page.locator('.footer__shopping-cart.has-items');
  await expect(bag).toBeVisible();
  const banner = page.locator('[data-bsc-cookie-panel]');
  if (page.viewportSize().width <= 767 && await banner.isVisible()) {
    const [notice, button, help] = await Promise.all([
      banner.boundingBox(), bag.boundingBox(), page.locator('.footer__whatsapp').boundingBox(),
    ]);
    expect(notice.y + notice.height).toBeLessThanOrEqual(button.y);
    if (help) expect(button.x + button.width).toBeLessThanOrEqual(help.x);
  }
  const waitForQuote = () => page.waitForResponse(response =>
    new URL(response.url()).searchParams.get('wc-ajax') === 'update_order_review' && response.ok());
  const initialReview = waitForQuote();
  await bag.click();
  await initialReview;
  await expect(page.locator('form[name=checkout]')).toBeVisible();
  await expect(page.locator('script[src*="abandoned-cart.js"]')).toHaveCount(0);
  const subtotal = await page.locator('#review-summary__subtotal').innerText();
  const recoveryReview = waitForQuote();
  await page.goto(origin + '/checkout/?bsc_recover_cart=not-an-active-link');
  await recoveryReview;
  await expect(page).toHaveURL(origin + '/checkout/');
  await expect(page.locator('#review-summary__subtotal')).toHaveText(subtotal);
  expect(actions).not.toContain('bsc_capture_abandoned_cart');
  await expect(page.locator('input[name=payment_method]').first()).toHaveValue('wompi');
  await expect(page.locator('link[rel=prefetch][href*="cart-checkout"],link[rel=prefetch][href*="cart-frontend"]')).toHaveCount(0);
  await expect(page.locator('.bsc-checkout-cart--controls .bsc__qty-value').first()).toHaveText('1');
  await expect(page.locator('[data-bsc-rendered-coupons]')).toHaveCount(1);
  expect(actions).not.toContain('bsc_get_cart_quantities');
  expect(actions).not.toContain('get_applied_coupons');
  await page.locator('#bsc__coupon-input').fill('demo');
  await Promise.all([waitForQuote(), page.locator('#apply_coupon').click()]);
  await expect(page.locator('#applied_coupons_list .coupon-code')).toHaveText('demo');
  await Promise.all([waitForQuote(), page.locator('#applied_coupons_list .remove-coupon').click()]);
  expect(actions).not.toContain('bsc_get_review_summary');
  await expect(page.locator('#applied_coupons_list li')).toHaveCount(0);
  await expect.poll(() => actions.filter(a => a === 'get_applied_coupons').length).toBe(2);
  expect(actions.filter(a => a === 'bsc_add_to_cart')).toHaveLength(1);
  expect(actions).not.toContain('checkout');
  expect(errors).toEqual([]);
});

test('@webkit native WooCommerce attribution follows analytics permission up to checkout and clears all fields', async ({ page, baseURL }) => {
  const { actions, errors } = await localStore(page, baseURL, true);
  const visit = origin + '/?utm_source=instagram&utm_medium=paid_social&utm_campaign=catalogo_dic&utm_content=video_a';
  await page.goto(visit);
  const sourceCookies = () => page.context().cookies(origin).then(items => items.filter(item => item.name.startsWith('sbjs_')));
  expect(await sourceCookies()).toHaveLength(0);
  const panel = page.locator('[data-bsc-cookie-panel]');
  await panel.locator('[data-bsc-cookie-customize]').click();
  await panel.locator('input[name=bsc_analytics_consent]').check();
  await panel.locator('button[type=submit]').click();
  await expect(panel).toBeHidden();
  expect((await sourceCookies()).length).toBeGreaterThan(0);
  await page.locator('.bsc__product-card .bsc__button-add-to-cart:visible:not([disabled])').first().click();
  await page.locator('.footer__shopping-cart.has-items').click();
  const form = page.locator('form[name=checkout]');
  await expect(form).toBeVisible();
  const field = key => form.locator('input[name=wc_order_attribution_' + key + ']');
  await expect(field('utm_source')).toHaveValue('instagram');
  await expect(field('utm_medium')).toHaveValue('paid_social');
  await expect(field('utm_campaign')).toHaveValue('catalogo_dic');
  await expect(field('utm_content')).toHaveValue('video_a');
  await expect(field('session_entry')).toHaveValue(origin + '/');
  await page.locator('[data-bsc-cookie-open]').click();
  await panel.locator('form [data-bsc-cookie-reject]').click();
  await expect(field('utm_source')).toHaveValue('');
  expect(await sourceCookies()).toHaveLength(0);
  const inputs = form.locator('wc-order-attribution-inputs input');
  expect(await inputs.evaluateAll(nodes => nodes.every(input => !input.value))).toBe(true);
  await expect(form).toBeVisible();
  await expect(page.locator('#review-summary__cart-count')).toHaveText('1');
  expect(actions).not.toContain('checkout');
  expect(actions.filter(name => name === 'bsc_add_to_cart')).toHaveLength(1);
  expect(errors).toEqual([]);
});
