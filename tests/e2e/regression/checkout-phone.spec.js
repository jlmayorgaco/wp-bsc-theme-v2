// Browser-level gate before WooCommerce sends a form. No live checkout or external network.
const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const jquery = process.env.BSC_TEST_JQUERY || '../../../wp-includes/js/jquery/jquery.min.js';

test('@webkit VEN-03 invalid contact details never reach the WooCommerce submit handler', async ({ page }) => {
  test.skip(!fs.existsSync(jquery), 'Install WordPress or set BSC_TEST_JQUERY.');
  const errors = [];
  page.on('pageerror', e => errors.push(e.message));
  await page.route('**/*', r => r.abort());
  await page.setContent('<form name="checkout" novalidate><div class="bsc__checkout-form">' +
    '<p class="form-row validate-required"><input type="tel" name="billing_phone" required aria-describedby="hint">' +
    '<span id="hint">Teléfono</span></p></div><div id="order_review"></div><button>Continuar</button></form>');
  await page.addScriptTag({ path: jquery });
  await page.addScriptTag({ path: 'js/checkout.js' });
  await page.evaluate(() => new Promise(resolve => window.jQuery(() => {
    window.submitted = [];
    document.querySelector('form').addEventListener('submit', e => {
      e.preventDefault();
      window.submitted.push(e.target.elements.billing_phone.value);
    });
    resolve();
  })));
  const phone = page.locator('input[name="billing_phone"]');
  for (const str of ['', 'abc', '30A01234567', '300123456', '30012345678', '+58 3001234567']) {
    await phone.fill(str);
    await page.getByRole('button', { name: 'Continuar' }).click();
    await expect(phone).toHaveAttribute('aria-invalid', 'true');
    await expect(page.locator('#bsc-checkout-phone-error')).toBeVisible();
    await expect(phone).toBeFocused();
    expect(await page.evaluate(() => window.submitted)).toEqual([]);
  }
  for (const str of ['3001234567', '300 123 4567', '+57 300 123 4567', '(601) 234 5678']) {
    await phone.fill(str);
    await phone.press('Enter');
    await expect(phone).toHaveAttribute('aria-describedby', 'hint');
    await expect(page.locator('#bsc-checkout-phone-error')).toHaveCount(0);
  }
  expect(await page.evaluate(() => window.submitted)).toEqual(['3001234567', '3001234567', '3001234567', '6012345678']);
  expect(errors).toEqual([]);
});
