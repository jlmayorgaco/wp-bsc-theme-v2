const { test, expect } = require('@playwright/test');

const origin = 'https://bsc.local';
const reviewAction = 'update_order_review';
const allowed = new Set([
  'bsc_add_to_cart', 'get_refreshed_fragments', reviewAction, 'bsc_reload_city_fields',
  'bsc_get_review_summary', 'bsc_get_cart_quantities', 'update_cart_quantity', 'get_applied_coupons',
]);

async function waitForReview(page) {
  await page.waitForFunction(() => window.jQuery && !window.jQuery.active && !document.querySelector('#payment .blockOverlay'));
}

async function chooseCity(page, state, code) {
  const field = page.locator('#billing_state');
  if (await field.inputValue() !== state) await field.selectOption(state);
  const option = page.locator('#billing_city option[value*="' + code + '"]').first();
  const city = await option.getAttribute('value');
  const response = page.waitForResponse(r => {
    if (new URL(r.url()).searchParams.get('wc-ajax') !== reviewAction) return false;
    return new URLSearchParams(r.request().postData()).get('city') === city;
  });
  await page.locator('#billing_city').selectOption(city);
  await response;
  return city;
}

async function startCheckout(page, baseURL, slug = 'prep-cicaronic-toning-essence', instagram = false) {
  test.skip(new URL(baseURL).hostname !== 'bsc.local', 'Requires the isolated local BSC catalog and checkout');
  await page.context().addCookies(['analytics', 'meta'].map(key => ({
    name: 'bsc_' + key + '_consent', url: origin, value: 'denied',
  })));
  await page.route('**/*', route => {
    const req = route.request();
    const url = new URL(req.url());
    const action = url.searchParams.get('wc-ajax') || new URLSearchParams(req.postData()).get('action');
    if (url.origin !== origin || action === 'checkout' || /order-pay|store\/v1\/checkout/.test(url.pathname)) return route.abort();
    if (req.method() !== 'GET' && !allowed.has(action)) return route.abort();
    return route.continue();
  });
  await page.goto(origin + '/product/' + slug + '/' + (instagram ? '?utm_source=ig&utm_medium=social' : ''),
    instagram ? { referer: 'https://l.instagram.com/' } : {});
  await page.locator('.bsc__product-cart .bsc__button-add-to-cart:visible:not([disabled])').first().click();
  if (instagram && page.viewportSize().width <= 768) {
    const pay = page.locator('.footer__shopping-cart.has-items .footer__checkout-label');
    await expect(pay).toBeInViewport();
    await expect(pay).toHaveText('Pagar');
    const qty = await page.locator('.bsc__product-cart .bsc__quantity-controls').boundingBox();
    expect(qty.x + qty.width).toBeLessThanOrEqual((await pay.locator('..').boundingBox()).x);
  }
  const firstReview = page.waitForResponse(r => new URL(r.url()).searchParams.get('wc-ajax') === reviewAction);
  await page.locator('.footer__shopping-cart.has-items').click();
  await firstReview;
  await waitForReview(page);
}

async function expectPrice(page, price) {
  await expect(page.locator('#review-summary__total')).toContainText(price);
  await expect(page.locator('.bsc-checkout-total strong')).toContainText(price);
}

test('@webkit Colombian destinations and account prompts stay unambiguous in Spanish', async ({ page, baseURL }) => {
  await startCheckout(page, baseURL);
  for (const [state, code, label] of [
    ['Cundinamarca', '25898006', 'CARTAGENA, ZIPACON (C/MARCA)'],
    ['Bolivar', '13001000', 'CARTAGENA (BOL)'],
    ['Caqueta', '18150000', 'CARTAGENA DEL CHAIRA (CAQ)'],
    ['San Andres y Providencia', '88564000', 'PROVIDENCIA (S/ANDRES)'],
  ]) {
    await chooseCity(page, state, code);
    await waitForReview(page);
    await expect(page.locator('#billing_city option:checked')).toHaveText(label);
    await expect(page.locator('#billing_city option').first()).toContainText('Selecciona');
  }
  const english = /\b(?:select an option|select a state|billing address|your order|place order|order notes|log in|remember me|lost your password|email address|username|register|shipping address)\b/i;
  expect(await page.locator('body').innerText()).not.toMatch(english);
  await page.goto(origin + '/my-account/');
  await expect(page.locator('input[type="password"]').first()).toBeAttached();
  expect(await page.locator('body').innerText()).not.toMatch(english);
});

test('@webkit Instagram guest can fix the email and continue without a postal code', async ({ page, baseURL }) => {
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  await startCheckout(page, baseURL, undefined, true);
  await page.evaluate(() => {
    window.checkoutStages = [];
    document.addEventListener('bsc:checkout', event => window.checkoutStages.push(event.detail));
  });
  const requests = [];
  await page.route('**/*wc-ajax=checkout*', route => {
    if (new URL(route.request().url()).origin !== origin) return route.abort();
    requests.push(new URLSearchParams(route.request().postData()));
    return route.fulfill({ json: { result: 'failure', messages: '<div class="woocommerce-error">QA</div>' } });
  });
  await expect(page.locator('#billing_state option[value="Cundinamarca"]')).toContainText('Bogotá');
  const city = await chooseCity(page, 'Cundinamarca', '11001000');
  await waitForReview(page);
  await expect(page.locator('#billing_city_field label')).toContainText('Selecciona una ciudad');
  await expect(page.locator('#billing_city option').nth(1)).toHaveText('Bogotá D.C.');
  for (const [field, value] of Object.entries({
    first_name: 'Prueba', last_name: 'Local', cedula: '1000000000', phone: '+57 300 123 4567',
    address_1: 'Calle de prueba 1', email: 'correo-incompleto',
  })) await page.locator('#billing_' + field).fill(value);
  await page.locator('#billing_email').blur();
  await waitForReview(page);
  await page.locator('#place_order').click();
  await expect(page.locator('#billing_email')).toBeFocused();
  await expect(page.locator('#bsc-checkout-email-error')).toBeVisible();
  expect(requests).toHaveLength(0);
  await page.locator('#billing_email').fill('prueba@example.invalid');
  await expect(page.locator('#bsc-checkout-email-error')).toHaveCount(0);
  await expect(page.locator('#billing_postcode')).toHaveValue('');
  await expect(page.locator('#billing_city')).toHaveValue(city);
  await page.locator('#place_order').click();
  await expect.poll(() => requests.length).toBe(1);
  expect(requests[0].get('billing_phone')).toBe('3001234567');
  expect(requests[0].get('billing_city')).toBe(city);
  expect(requests[0].get('payment_method')).toBe('wompi');
  expect(await page.evaluate(() => window.checkoutStages)).toEqual([
    { stage: 'form_validation' }, { stage: 'form_validated' },
  ]);
  expect(errors).toEqual([]);
});

test('@webkit a guest sees the same quote in the bag and payment section in all three zones', async ({ page, baseURL }) => {
  await startCheckout(page, baseURL);
  for (const [state, city, price] of [
    ['Antioquia', '05001000', '96.900'],
    ['San Andres y Providencia', '88001000', '116.900'],
    ['Cundinamarca', '11001000', '88.900'],
  ]) {
    await chooseCity(page, state, city);
    await waitForReview(page);
    await expectPrice(page, price);
    await expect(page.locator('.bsc-review-status')).toBeHidden();
  }
  await page.locator('#billing_state').selectOption('');
  await expectPrice(page, 'Por calcular');
  await expect(page.locator('#bsc-shipping-pending-msg')).toBeVisible();
  await expect(page.locator('#bsc-review-summary')).not.toContainText('87.900');
});

for (const status of [503, 200]) {
  test('@webkit guest recovers a failed review without submitting an order, HTTP ' + status, async ({ page, baseURL }) => {
    await startCheckout(page, baseURL);
    const retry = page.getByRole('button', { name: 'Actualizar total', exact: true });
    let offline = true;
    let checkouts = 0;
    page.on('request', req => {
      if (new URL(req.url()).searchParams.get('wc-ajax') === 'checkout') checkouts++;
    });
    await page.route('**/*wc-ajax=update_order_review*', route => offline
      ? route.fulfill({ status, contentType: 'application/json', body: status === 503 ? '{}' : '-1' })
      : route.fallback());
    const city = await chooseCity(page, 'San Andres y Providencia', '88001000');
    await expect(retry).toBeVisible();
    await expect(page.locator('#place_order')).toBeHidden();
    await expect(page.locator('#review-summary__total')).toBeHidden();
    const cancelled = await page.locator('form[name="checkout"]').evaluate(form =>
      !form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
    expect(cancelled).toBe(true);
    await expect(retry).toBeFocused();
    offline = false;
    await retry.click();
    await expect(retry).toBeHidden();
    await waitForReview(page);
    await expectPrice(page, '116.900');
    await expect(page.locator('#billing_city')).toHaveValue(city);
    await expect(page.locator('#place_order')).toHaveCount(1);
    await page.locator('#place_order').click({ trial: true });
    expect(checkouts).toBe(0);
  });
}

test('@webkit a rate-limited city list stays recoverable beside the field', async ({ page, baseURL }) => {
  await startCheckout(page, baseURL);
  let limited = true;
  await page.route('**/wp-admin/admin-ajax.php*', route => {
    if (!limited || new URLSearchParams(route.request().postData()).get('action') !== 'bsc_reload_city_fields') return route.fallback();
    return route.fulfill({ status: 429, headers: { 'Retry-After': '1' }, json: { success: false } });
  });
  await page.locator('#billing_state').selectOption('Antioquia');
  const retry = page.getByRole('button', { name: 'Reintentar cargar ciudades' });
  await expect(retry).toBeVisible();
  await expect(page.locator('#billing_city_field [role="alert"]')).toContainText('Espera 1 segundo.');
  await expect(page.locator('#billing_city')).not.toContainText('Cargando');
  await waitForReview(page);
  const cancelled = await page.locator('form[name="checkout"]').evaluate(form =>
    !form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
  expect(cancelled).toBe(true);
  await expect(retry).toBeFocused();
  limited = false;
  await retry.click();
  await chooseCity(page, 'Antioquia', '05001000');
  await waitForReview(page);
  await expectPrice(page, '96.900');
  await expect(retry).toBeHidden();
  await expect(page.locator('.bsc-city-status')).toHaveCount(0);
});

test('@webkit quantity changes refresh the payment amount and bag together', async ({ page, baseURL }) => {
  await startCheckout(page, baseURL, 'serum-demo-mvp');
  await expectPrice(page, '60.000');
  const summaries = [];
  page.on('request', req => {
    if (new URLSearchParams(req.postData()).get('action') === 'bsc_get_review_summary') summaries.push(req.method());
  });
  for (const [button, price, qty] of [['plus', '110.000', '2'], ['minus', '60.000', '1']]) {
    await page.locator('.bsc-checkout-cart--controls .bsc__qty-' + button).first().click();
    await expect(page.locator('#review-summary__cart-count')).toHaveText(qty);
    await expectPrice(page, price);
    await waitForReview(page);
    await page.locator('#place_order').click({ trial: true });
  }
  expect(summaries).toEqual([]);
});
