const { test, expect } = require('@playwright/test');
const fs = require('fs');
const path = require('path');

// BSC-20: HTML real de la entrada de campaña generado por tests/campaign-landing-integration.php
// (BSC_CAMPAIGN_LANDING_HTML=<carpeta>). Se sirve en una URL interceptada; todo lo que no sea un
// archivo estático local (AJAX, analítica, terceros) se bloquea.
const dir = process.env.PW_CAMPAIGN_LANDING_HTML || '';
const file = name => path.join(dir, `campaign-landing-${name}.html`);

test.describe('entrada de campaña', () => {
  test.skip(!dir || !fs.existsSync(file('active')), 'Sin HTML generado por la prueba de integración');

  // Los archivos estáticos se sirven desde el disco: el tema de este árbol y el núcleo y los plugins
  // de la instalación local. No hay red ni servidor de por medio.
  const themeRoot = path.resolve(__dirname, '../../..');
  const publicRoot = path.resolve(themeRoot, '../../..');
  function localFile(pathname) {
    const decoded = decodeURIComponent(pathname);
    if (!/\.(css|js|png|jpe?g|webp|gif|svg|woff2?|ttf)$/i.test(decoded) || decoded.includes('..')) return '';
    const theme = decoded.match(/^\/wp-content\/themes\/[^/]+\/(.+)$/);
    if (theme) return path.join(themeRoot, theme[1]);
    if (/^\/(wp-includes|wp-content\/plugins)\//.test(decoded)) return path.join(publicRoot, decoded);
    return '';
  }

  async function open(page, name) {
    const html = fs.readFileSync(file(name), 'utf8');
    const scripts = [];
    await page.route('**/*', route => {
      const url = new URL(route.request().url());
      if (url.pathname === '/bsc20-campaign-preview/') {
        return route.fulfill({ status: 200, headers: { 'content-type': 'text/html; charset=utf-8' }, body: Buffer.from(html, 'utf8') });
      }
      const local = route.request().method() === 'GET' ? localFile(url.pathname) : '';
      if (!local || !fs.existsSync(local)) return route.abort();
      if (route.request().resourceType() === 'script') scripts.push(url.pathname);
      return route.fulfill({ path: local });
    });
    await page.goto('http://bsc.local/bsc20-campaign-preview/?utm_source=instagram&utm_medium=social&utm_campaign=bsc20-prueba');
    await page.waitForLoadState('load');
    return scripts;
  }

  async function noHorizontalOverflow(page) {
    const { scroll, width } = await page.evaluate(() => ({ scroll: document.documentElement.scrollWidth, width: window.innerWidth }));
    expect(width).toBe(390);
    expect(scroll).toBeLessThanOrEqual(width);
  }

  test('activa: producto, precio, código y compra visibles en 390×844 sin desbordar @webkit', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    const scripts = await open(page, 'active');
    const main = page.locator('main.bsc-campaign[data-bsc-campaign-state="active"]');
    await expect(main.locator('.bsc-campaign__title')).toBeVisible();
    expect(await main.locator('.bsc-campaign__grid').evaluate(el => getComputedStyle(el).gridTemplateColumns.split(' ').length)).toBe(2);
    await expect(main.locator('.bsc-campaign__offer-value')).toHaveText(/% de descuento/);
    await expect(main.locator('.bsc-campaign__notice')).toContainText('Se agot');
    const cards = main.locator('.bsc__product-card');
    await expect(cards).toHaveCount(2);
    await expect(cards.first().locator('.card__price')).toContainText('41.000');
    await expect(cards.first().locator('.card__button button, .card__button a').first()).toBeVisible();
    const box = await cards.first().boundingBox();
    expect(box.width).toBeGreaterThan(120);
    for (const img of await main.locator('img').all()) {
      await expect(img).toHaveAttribute('width', /^\d+$/);
      await expect(img).toHaveAttribute('height', /^\d+$/);
    }
    await noHorizontalOverflow(page);
    expect(scripts.filter(src => /swiper/i.test(src))).toEqual([]);
    expect(scripts.some(src => src.endsWith('/js/cart.js'))).toBe(true);
  });

  test('vencida: aviso claro y alternativas, nunca vacía @webkit', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await open(page, 'ended');
    const main = page.locator('main.bsc-campaign[data-bsc-campaign-state="ended"]');
    await expect(main.locator('h1')).toHaveText(/Esta campaña terminó/);
    await expect(main.locator('.bsc-campaign__offer')).toHaveCount(0);
    await expect(main.locator('.bsc__product-card').first()).toBeVisible();
    await expect(main.locator('.bsc-campaign__more-link')).toBeVisible();
    await noHorizontalOverflow(page);
  });
});
