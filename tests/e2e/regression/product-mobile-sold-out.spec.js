const { test, expect } = require('@playwright/test');
const fs = require('fs');
const path = require('path');

// Static fixture with the compiled theme CSS: no server or catalog needed.
const css = fs.readFileSync(path.join(__dirname, '../../../style.css'), 'utf8');
const html = `<!doctype html><html><head><meta name="viewport" content="width=device-width, initial-scale=1"></head><body class="single-product"><main class="bsc bsc__product--page"><div class="bsc__container">
<div class="bsc__product-layout"><div class="bsc__product-gallery"><img alt="" width="900" height="900" src="data:image/gif;base64,R0lGODlhAQABAAAAACw="></div>
<div class="bsc__product-info"><h1 class="bsc__title bsc__title--product">Producto</h1>
<div class="bsc__product-price bsc__price"><span class="price">$ 10.000</span></div>
<div class="bsc__product-shortdesc"><p>Descripcion</p></div>
<div class="bsc__product-cart bsc__product-cart--add-to-cart-button"><button type="button" class="bsc__button bsc__button-add-to-cart" disabled aria-disabled="true"><span>Agotado</span></button></div>
<section class="bsc-sold-out"><h2>Agotado por ahora</h2></section>
<div class="bsc__product-meta">Meta</div></div></div></div></main></body></html>`;

test('mobile sold-out product: disabled bar looks unavailable and help follows the price', async ({ page }) => {
  await page.setViewportSize({ width: 360, height: 740 });
  await page.setContent(html);
  await page.addStyleTag({ content: css });

  const buy = page.locator('.bsc__product-cart button');
  const bg = await buy.evaluate(el => getComputedStyle(el).backgroundColor);
  expect(bg).not.toBe('rgb(51, 51, 51)');

  const y = async sel => (await page.locator(sel).boundingBox()).y;
  const price = await y('.bsc__product-price');
  const help = await y('.bsc-sold-out');
  expect(help).toBeGreaterThan(price);
  expect(help).toBeLessThan(await y('.bsc__product-shortdesc'));
  expect(await y('.bsc__product-shortdesc')).toBeLessThan(await y('.bsc__product-meta'));
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(360);
});
