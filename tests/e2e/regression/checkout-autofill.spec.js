// Synthetic checkout form: no order submission, payment request, or external network.
const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const jquery = process.env.BSC_TEST_JQUERY || '../../../wp-includes/js/jquery/jquery.min.js';
const checkout = fs.readFileSync('js/checkout.js', 'utf8');

async function loadCheckout(page) {
  test.skip(!fs.existsSync(jquery), 'Set BSC_TEST_JQUERY to a local WordPress jQuery file.');
  await page.route('**/*', route => {
    const path = new URL(route.request().url()).pathname;
    if (path === '/jquery.js') return route.fulfill({ path: jquery, contentType: 'application/javascript' });
    if (path === '/checkout.js') return route.fulfill({ body: checkout, contentType: 'application/javascript' });
    if (path === '/checkout/') return route.fulfill({ contentType: 'text/html', body: `<!doctype html><html><body>
    <form name="checkout">
      <div class="bsc__checkout-form">
        <p class="form-row"><input name="billing_first_name" required></p>
        <p class="form-row"><input name="billing_last_name" required></p>
        <p class="form-row"><input name="billing_email" type="email" required autocomplete="email"></p>
        <p class="form-row"><input name="billing_phone" type="tel" required></p>
        <p class="form-row"><input name="billing_address_1" required></p>
        <p class="form-row"><input name="billing_address_2"></p>
        <p class="form-row"><select id="billing_state" name="billing_state"><option value="CO">Cundinamarca</option></select></p>
        <p class="form-row"><select id="billing_city" name="billing_city"><option value="11001000">Bogotá</option></select></p>
        <input name="billing_postcode">
        <input name="billing_country" value="CO">
        <label><input type="checkbox" name="ship_to_different_address"> Enviar a otra dirección</label>
        <div class="bsc__shipping-fields" style="display:none">
          <input name="shipping_first_name">
          <input name="shipping_last_name">
          <input name="shipping_address_1">
          <input name="shipping_address_2">
          <input name="shipping_city">
          <select id="shipping_state" name="shipping_state"><option value="">Selecciona</option><option value="Cundinamarca">Cundinamarca</option></select>
          <input name="shipping_postcode">
          <input name="shipping_country" value="CO">
        </div>
      </div>
      <div id="order_review"><div class="review-summary__row"><div id="review-summary__shipping"></div></div></div>
    </form>
    <script src="/jquery.js"></script><script src="/checkout.js"></script>
  </body></html>` });
    return route.abort();
  });
  await page.goto('https://checkout.test/checkout/');
}

for (const buyer of ['guest', 'returning customer']) {
  test(`@webkit ${buyer} checkout exposes address autofill hints and preserves entered values`, async ({ page }) => {
    await loadCheckout(page);
    await page.locator('[name="billing_first_name"]').fill(buyer === 'guest' ? 'Prueba' : 'Cuenta');
    await page.locator('[name="billing_address_1"]').fill('Calle Sintética 123');
    await expect(page.locator('[name="billing_first_name"]')).toHaveAttribute('autocomplete', 'section-billing given-name');
    await expect(page.locator('[name="billing_last_name"]')).toHaveAttribute('autocomplete', 'section-billing family-name');
    await expect(page.locator('[name="billing_email"]')).toHaveAttribute('autocomplete', 'email');
    await expect(page.locator('[name="billing_phone"]')).toHaveAttribute('autocomplete', 'section-billing tel');
    await expect(page.locator('[name="billing_address_1"]')).toHaveAttribute('autocomplete', 'section-billing address-line1');
    await expect(page.locator('[name="billing_city"]')).toHaveAttribute('autocomplete', 'section-billing address-level2');
    await expect(page.locator('[name="billing_postcode"]')).toHaveAttribute('autocomplete', 'section-billing postal-code');
    await expect(page.locator('[name="billing_first_name"]')).toHaveValue(buyer === 'guest' ? 'Prueba' : 'Cuenta');
    await expect(page.locator('[name="billing_address_1"]')).toHaveValue('Calle Sintética 123');

    await page.locator('[name="ship_to_different_address"]').check();
    await expect(page.locator('.bsc__shipping-fields')).toBeVisible();
    await expect(page.locator('[name="shipping_first_name"]')).toHaveAttribute('autocomplete', 'section-shipping given-name');
    await expect(page.locator('[name="shipping_address_1"]')).toHaveAttribute('autocomplete', 'section-shipping address-line1');
    await page.evaluate(() => window.jQuery(document.body).trigger('updated_checkout'));
    await expect(page.locator('[name="shipping_city"]')).toHaveAttribute('autocomplete', 'section-shipping address-level2');
    await expect(page.locator('[name="shipping_country"]')).toHaveAttribute('autocomplete', 'section-shipping country');
    await page.locator('[name="shipping_address_1"]').fill('Carrera Sintética 45');
    await page.locator('#shipping_state').selectOption('Cundinamarca');
    await expect(page.locator('#shipping_state')).toHaveValue('Cundinamarca');
    await expect(page.locator('[name="shipping_address_1"]')).toHaveValue('Carrera Sintética 45');
  });
}
