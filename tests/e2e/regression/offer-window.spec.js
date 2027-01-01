// The real PHP templates, Swiper and production styles, with a fixed clock and no external traffic.
const { test, expect } = require('@playwright/test');
const { execFileSync } = require('node:child_process');
const html = execFileSync(process.env.PHP_BIN || 'php', ['-n', 'tests/ci/offer-preview.php'], { encoding: 'utf8' });
const assets = {
  '/theme.css': 'storefront-landing.css',
  '/swiper.css': 'vendor/swiper/swiper-bundle.min.css',
  '/swiper.js': 'vendor/swiper/swiper-bundle.min.js',
  '/init.js': 'js/swiper-init.js',
  '/jquery.js': process.env.BSC_TEST_JQUERY || '../../../wp-includes/js/jquery/jquery.min.js',
  '/offer.js': 'js/first-purchase-offer.js',
};
const origin = 'https://offers.example.test';
const start = 1800000000000;
const hero = '.bsc__home-swiper';

async function open(page, delayImage = false) {
  const requests = [];
  let release;
  const ready = new Promise(resolve => { release = resolve; });
  await page.clock.install({ time: new Date(start - 30000) });
  await page.route('**/*', async route => {
    const url = new URL(route.request().url());
    if (url.origin !== origin) return route.abort();
    const path = url.pathname;
    if (path === '/') return route.fulfill({ contentType: 'text/html; charset=utf-8', body: `<!doctype html>
      <html lang="es"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
      <link rel="stylesheet" href="/swiper.css"><link rel="stylesheet" href="/theme.css">
      <body class="bsc">${html}
      <script src="/swiper.js"></script><script src="/init.js"></script>
      <script src="/jquery.js"></script><script src="/offer.js"></script></body></html>` });
    if (assets[path]) return route.fulfill({ path: assets[path] });
    if (!/^\/[1-5]\.svg$/.test(path)) return route.abort();
    requests.push(path);
    if (delayImage && path === '/2.svg') await ready;
    return route.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="1440" height="700"><rect width="100%" height="100%" fill="pink"/></svg>' });
  });
  await page.goto(origin, { waitUntil: 'domcontentloaded' });
  await expect(page.locator(hero)).toHaveClass(/swiper-initialized/);
  return { requests, release };
}

test('Bubble Points reserva su espacio al avanzar mientras la imagen sigue en tránsito', async ({ page }) => {
  const { requests, release } = await open(page, true);
  try {
    await expect.poll(() => requests.includes('/2.svg')).toBe(true);
    expect(requests).not.toContain('/4.svg');
    // Mobile hides the arrows. Drag from the right edge across the visible banner.
    const rect = await page.locator(hero).boundingBox();
    const y = rect.y + rect.height / 2;
    await page.mouse.move(rect.x + rect.width * 0.85, y);
    await page.mouse.down();
    await page.mouse.move(rect.x + rect.width * 0.15, y, { steps: 8 });
    await page.mouse.up();
    const active = page.locator('.swiper-slide-active');
    await expect(active.locator('h2')).toHaveText('Bubble Points');
    const box = active.locator('.slide__image');
    const height = await box.evaluate(el => el.offsetHeight);
    expect(height).toBeGreaterThan(0);
    expect(await box.evaluate(el => getComputedStyle(el).backgroundColor)).not.toBe('rgba(0, 0, 0, 0)');
    expect(await box.locator('img').evaluate(el => el.complete)).toBe(false);
    release();
    await box.locator('img').evaluate(el => el.decode());
    expect(await box.evaluate(el => el.offsetHeight)).toBe(height);
    expect(requests.filter(path => path === '/2.svg')).toHaveLength(1);
  } finally {
    release();
  }
});

test('las ofertas vencen en la pestaña abierta y al volver del historial', async ({ page }) => {
  const errors = [];
  await page.setViewportSize({ width: 1366, height: 768 });
  page.on('pageerror', error => errors.push(error.message));
  await open(page);
  await page.clock.fastForward(31000);
  await expect(page.locator('[data-bsc-promotion="slide_1"]')).toHaveCount(0);
  await expect(page.locator('.swiper-slide-active')).toHaveAttribute('data-bsc-promotion', 'slide_2');
  await page.locator('.bsc-swiper__nav--next').press('Enter');
  await expect(page.locator('.swiper-slide-active')).toHaveAttribute('data-bsc-promotion', 'slide_3');
  await page.clock.setSystemTime(new Date(start + 181000));
  await page.evaluate(() => window.dispatchEvent(new Event('pageshow')));
  await expect(page.locator('.swiper-slide')).toHaveCount(1);
  await expect(page.getByRole('link', { name: 'Ver 5' })).toBeVisible();
  await page.clock.fastForward(60000);
  await expect(page.locator(hero)).toBeHidden();
  await expect(page.locator('.swiper-slide')).toHaveCount(0);
  expect(errors).toEqual([]);
});

test('la invitación no flota en móvil y se puede descartar en escritorio', async ({ page }) => {
  await open(page);
  const bar = page.locator('[data-bsc-fpo-bar]');
  await expect(bar).not.toHaveAttribute('hidden', '');
  await expect(bar).toBeHidden();
  await expect(page.locator('[data-bsc-fpo]')).toBeVisible();
  await expect(page.locator('[name=bsc_fpo_consent]')).not.toBeChecked();
  await page.setViewportSize({ width: 1366, height: 768 });
  await expect(bar).toBeVisible();
  await bar.getByRole('button', { name: 'Cerrar la invitación' }).click();
  await expect(bar).toBeHidden();
  await page.reload();
  await expect(bar).toBeHidden();
});
