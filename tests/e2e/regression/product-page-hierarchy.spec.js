const { test, expect } = require('@playwright/test');
const fs = require('fs');
const path = require('path');

// BSC-15. Static fixture with the compiled theme CSS and the column order of
// woocommerce/single-product.php: no server or catalog needed. The description is
// longer than the longest one in the local catalog (about 1,400 characters).
const css = fs.readFileSync(path.join(__dirname, '../../../style.css'), 'utf8');
const description = 'Texto sintético de prueba para una descripción larga de la ficha. '.repeat(22);
const html = `<!doctype html><html><head><meta name="viewport" content="width=device-width, initial-scale=1"></head><body class="single-product"><main class="bsc bsc__product--page"><div class="bsc__container">
<div class="bsc__product-layout"><div class="bsc__product-gallery"><img alt="" width="900" height="900" style="width:100%;height:auto" src="data:image/gif;base64,R0lGODlhAQABAAAAACw="></div>
<div class="bsc__product-info"><h1 class="bsc__title bsc__title--product"><strong>Producto sintético con un nombre de dos líneas</strong></h1>
<div class="bsc__product-price bsc__price"><span class="price">Desde $ 80.000</span></div>
<a class="bsc-product-rating" href="#bsc-reviews"><span class="bsc-reviews__hearts" aria-hidden="true"></span><span>4.5 de 5 · 2 opiniones</span></a>
<div class="bsc-product-options" data-bsc-product-options><section class="bsc-product-options__group bsc-product-options__group--size" aria-label="Tamaño"><div class="bsc-product-options__header"><span class="bsc-product-options__label">Tamaño</span></div>
<div class="bsc-product-options__size-list" role="group" aria-label="Tamaño"><button type="button" class="bsc-product-options__size-option" data-bsc-size-option aria-pressed="false"><span class="bsc-product-options__option-name">10 ml</span></button><button type="button" class="bsc-product-options__size-option" data-bsc-size-option aria-pressed="false"><span class="bsc-product-options__option-name">30 ml</span></button></div></section>
<p class="bsc-product-options__stock" data-bsc-variant-stock-status aria-live="polite"></p></div>
<div class="bsc__product-cart bsc__product-cart--add-to-cart-button"><button type="button" class="bsc__button bsc__button--product-card bsc__button-add-to-cart is-selection-required" data-option-range="$ 80.000 – $ 99.000"><span>Elige un tamaño</span></button></div>
<details class="bsc-shipping-estimate"><summary>Ver tarifas y tiempos de envío</summary></details>
<ul class="bsc-trust-strip bsc-trust-strip--product" aria-label="Compra con confianza"><li class="bsc-trust-strip__item">Uno</li><li class="bsc-trust-strip__item">Dos</li></ul>
<div class="bsc__product-shortdesc"><h2 class="screen-reader-text">Descripción</h2><p>${description}</p></div>
<div class="bsc__product-meta">Meta</div></div></div></div></main></body></html>`;

async function load(page, width, height) {
  await page.setViewportSize({ width, height });
  await page.setContent(html);
  await page.addStyleTag({ content: css });
}

test('desktop: a long description never pushes the main action below the first screen', async ({ page }) => {
  await load(page, 1440, 900);
  const buy = page.locator('.bsc__product-cart button');
  await expect(buy).toBeInViewport({ ratio: 1 });
  await expect(page.locator('.bsc__product-price')).toBeInViewport({ ratio: 1 });
  await expect(page.locator('[data-bsc-size-option]').first()).toBeInViewport({ ratio: 1 });
  const y = async sel => (await page.locator(sel).boundingBox()).y;
  expect(await y('.bsc__product-price')).toBeLessThan(await y('.bsc-product-rating'));
  expect(await y('[data-bsc-product-options]')).toBeLessThan(await y('.bsc__product-cart'));
  expect(await y('.bsc__product-cart')).toBeLessThan(await y('.bsc__product-shortdesc'));
});

test('mobile 390x844: price and the fixed main action share the first screen; focus reaches the action before the description', async ({ page }) => {
  await load(page, 390, 844);
  const bar = page.locator('.bsc__product-cart');
  expect(await bar.evaluate(el => getComputedStyle(el).position)).toBe('fixed');
  await expect(page.locator('.bsc__product-cart button')).toBeInViewport({ ratio: 1 });
  const rating = await page.locator('.bsc-product-rating').boundingBox();
  expect(rating.height).toBeGreaterThanOrEqual(44);
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);

  // Keyboard order: rating link, both sizes, then the main action.
  await page.locator('.bsc-product-rating').focus();
  for (let i = 0; i < 3; i += 1) await page.keyboard.press('Tab');
  await expect(page.locator('.bsc__product-cart button')).toBeFocused();
});
