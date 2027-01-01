// ACC01: auditoría de accesibilidad de las páginas clave de la tienda, sin axe-core ni red externa.
//
// Por defecto recorre bsc.local (solo local). Con BSC_A11Y_SNAPSHOTS=<carpeta> carga en su lugar páginas ya
// renderizadas por PHP (un archivo <clave>.html por página) y sirve CSS, JS e imágenes desde el disco de
// la instalación, para auditar un árbol que bsc.local no sirve (por ejemplo, un worktree).
const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');
const { audit, tabStops } = require('../helpers/a11y-audit.cjs');

const snapshots = process.env.BSC_A11Y_SNAPSHOTS || '';
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const origin = 'http://bsc.local';
const pages = {
  inicio: '/',
  categoria: '/product-category/group-skin-care/sk-tipo-piel/sk-tipo-piel-grasa/',
  busqueda: '/?s=serum&post_type=product',
  checkout: '/checkout/',
  login: '/login/',
  registro: '/register/',
  contacto: '/contact-us/',
  guia: '/faq/?bsc_piel=grasa',
};

async function load(page, baseURL, key) {
  const outside = [];
  // La opción reducedMotion de playwright.config.js no llega a la página (matchMedia da false): se emula aquí.
  // Sin ella, el desplazamiento suave de los carruseles deja el foco fuera de pantalla unos 300 ms.
  await page.emulateMedia({ reducedMotion: 'reduce' });
  if (snapshots) {
    const file = path.join(snapshots, key + '.html');
    test.skip(!fs.existsSync(file), 'Sin captura para ' + key);
    await page.route('**/*', route => {
      const u = new URL(route.request().url());
      if (u.hostname !== 'bsc.local') { outside.push(u.origin); return route.abort(); }
      if (u.pathname === '/__acc01') return route.fulfill({ contentType: 'text/html; charset=utf-8', body: fs.readFileSync(file) });
      if (/^\/wp-(content|includes)\//.test(u.pathname)) {
        const local = path.join(wpRoot, decodeURIComponent(u.pathname));
        if (fs.existsSync(local) && fs.statSync(local).isFile()) return route.fulfill({ path: local });
      }
      if (route.request().method() !== 'GET' || u.pathname.startsWith('/wp-json/') || u.search.includes('wc-ajax')) return route.fulfill({ json: {} });
      return route.fulfill({ status: 404, body: '' });
    });
    await page.goto(origin + '/__acc01', { waitUntil: 'load' });
  } else {
    test.skip(new URL(baseURL).hostname !== 'bsc.local', 'Solo la tienda local');
    await page.route('**/*', route => {
      const u = new URL(route.request().url());
      if (u.hostname !== 'bsc.local') { outside.push(u.origin); return route.abort(); }
      return route.continue();
    });
    await page.goto(origin + pages[key], { waitUntil: 'load' });
  }
  return outside;
}

for (const key of Object.keys(pages)) {
  test('ACC01 ' + key + ': nombres, etiquetas, contraste, ids y zonas táctiles', async ({ page, baseURL }) => {
    await load(page, baseURL, key);
    const phone = page.viewportSize().width < 500;
    const r = await audit(page, { minTarget: 24 });
    expect(r.unnamed, 'controles sin nombre accesible').toEqual([]);
    expect(r.unlabelled, 'campos sin etiqueta').toEqual([]);
    expect(r.contrast, 'texto con contraste insuficiente').toEqual([]);
    expect(r.ids, 'ids repetidos').toEqual([]);
    expect(r.targets, 'controles por debajo de 24 px (WCAG 2.5.8)').toEqual([]);
    expect(r.overflow, 'desplazamiento horizontal').toBeLessThanOrEqual(1);
    if (phone) {
      await page.setViewportSize({ width: 320, height: 640 });
      expect((await audit(page)).overflow, 'reflujo a 320 px').toBeLessThanOrEqual(1);
    }
  });

  test('ACC01 ' + key + ': el foco se ve y no cae en contenido oculto', async ({ page, baseURL }) => {
    await load(page, baseURL, key);
    await page.keyboard.press('Tab');
    await expect(page.locator('a.skip-link')).toBeFocused();
    const stops = await tabStops(page, page.viewportSize().width < 500 ? 40 : 60);
    expect(stops.noRing, 'paradas de Tab sin indicador visible').toEqual([]);
    expect(stops.hidden, 'paradas de Tab ocultas o fuera de pantalla').toEqual([]);
  });
}

test('ACC01 controles táctiles de 44 px en el teléfono', async ({ page, baseURL }) => {
  test.skip(page.viewportSize().width > 1000, 'Solo teléfono');
  const checks = {
    inicio: ['#mobileMenuToggle', '#mobile-search-btn', '#profile-button-mobile', '.home__contact__submit'],
    login: ['.bsc-password-toggle', '.form__input'],
    contacto: ['#seguimiento > summary', '.bsc__contact-submit', '.bsc__contact-shop'],
  };
  for (const [key, selectors] of Object.entries(checks)) {
    await load(page, baseURL, key);
    for (const selector of selectors) {
      const nodes = page.locator(selector);
      for (let i = 0; i < await nodes.count(); i++) {
        const box = await nodes.nth(i).boundingBox();
        if (!box) continue;
        expect(Math.round(box.width), key + ' ' + selector + ' ancho').toBeGreaterThanOrEqual(44);
        expect(Math.round(box.height), key + ' ' + selector + ' alto').toBeGreaterThanOrEqual(44);
      }
    }
  }
});

test('ACC01 el menú de categorías se abre con Enter y no queda abierto sobre la página', async ({ page, baseURL }) => {
  test.skip(page.viewportSize().width <= 1000, 'Solo escritorio');
  await load(page, baseURL, 'inicio');
  const button = page.locator('button.bsc__menu-nav--button').first();
  const panel = page.locator('#' + await button.getAttribute('aria-controls'));
  await button.focus();
  await expect(panel).toBeHidden();
  await expect(button).toHaveAttribute('aria-expanded', 'false');
  await page.keyboard.press('Tab');
  await expect(panel).toBeHidden();
  await button.focus();
  await page.keyboard.press('Enter');
  await expect(panel).toBeVisible();
  await expect(button).toHaveAttribute('aria-expanded', 'true');
  await expect.poll(() => panel.evaluate(el => el.contains(document.activeElement))).toBe(true);
  await page.keyboard.press('Escape');
  await expect(panel).toBeHidden();
  await expect(button).toBeFocused();
  // Recorrer toda la cabecera con Tab no deja paneles abiertos.
  for (let i = 0; i < 15; i++) await page.keyboard.press('Tab');
  await expect(page.locator('.bsc__menu-nav--content.visible')).toHaveCount(0);
});
