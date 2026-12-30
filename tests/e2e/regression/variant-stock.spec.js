const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const jquery = process.env.BSC_TEST_JQUERY || '../../../wp-includes/js/jquery/jquery.min.js';

test('@webkit VEN-06 selected size uses the configured stock threshold', async ({ page }) => {
  test.skip(!fs.existsSync(jquery), 'Install WordPress or set BSC_TEST_JQUERY.');
  const errors = [];
  page.on('pageerror', e => errors.push(e.message));
  await page.route('**/*', r => r.abort());
  // cart.js reads document.cookie. Give the fixture an origin without reaching a server.
  await page.route('https://store.test/', r => r.fulfill({ contentType: 'text/html', body: '<!doctype html>' }));
  await page.goto('https://store.test/');
  const variants = [0, 1, 2, 3].map((qty, i) => ({
    key: 'size-' + i, size_name: (i + 1) * 10 + ' ml', stock_total: qty, price: 10000, enabled: true,
  }));
  await page.setContent('<div class="bsc__product-info"><div data-bsc-product-options>' +
    '<input type="hidden" data-bsc-selected-size-name><input type="hidden" data-bsc-selected-variant-key>' +
    '<script type="application/json" data-bsc-product-variant-matrix>' + JSON.stringify(variants) + '</script>' +
    variants.map(v => '<button data-bsc-size-option data-name="' + v.size_name + '">' + v.size_name + '</button>').join('') +
    '<p data-bsc-variant-stock-status data-stock-threshold="2"></p></div>' +
    '<div class="bsc__product-cart"><button class="bsc__button-add-to-cart" data-product_id="1">Agregar</button></div></div>');
  await page.evaluate(() => { window.bsc_ajax = { empty_guest_cart: '1' }; });
  await page.addScriptTag({ path: jquery });
  await page.addScriptTag({ path: 'js/cart.js' });
  await expect(page.locator('[data-name="10 ml"]')).toBeHidden();
  const status = page.locator('[data-bsc-variant-stock-status]');
  for (const [size, label] of [['20 ml', 'Queda 1 unidad'], ['30 ml', 'Quedan 2 unidades'], ['40 ml', 'Disponible para envío']]) {
    await page.getByRole('button', { name: size }).click();
    await expect(status).toHaveText(label);
  }
  await status.evaluate(el => el.dataset.stockThreshold = '0');
  await page.locator('[data-name="20 ml"]').click();
  await expect(status).toHaveText('Disponible para envío');
  expect(errors).toEqual([]);
});
