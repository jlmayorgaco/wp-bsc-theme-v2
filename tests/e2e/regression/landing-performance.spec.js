const { test, expect } = require('@playwright/test');
const { expectsStorefront, routes } = require('../helpers/env');

test.beforeEach(() => {
  test.skip(!expectsStorefront(), 'The public storefront is disabled');
});

async function checkLandingStyles(page) {
  await expect(page.locator('#bsc-2-0-style-css')).toHaveAttribute('href', /\/storefront-landing\.css\?ver=/);
  await expect(page.locator('#bsc-filter-multicheck-script-js, #bsc-tabs-carousel-js-js')).toHaveCount(0);
}

test('home fetches the first banner and neighbors, then restores each responsive picture', async ({ page }) => {
  await page.goto(routes.home);
  await checkLandingStyles(page);
  const hero = page.locator('.bsc__home-swiper');
  const slides = hero.locator('.swiper-wrapper .swiper-slide');
  const count = await slides.count();
  test.skip(count < 2, 'This storefront only has a static hero');
  await expect(hero).toHaveClass(/swiper-initialized/);
  await expect(hero.locator('template[data-slide-picture]')).toHaveCount(Math.max(count - 3, 0));
  const seen = new Set();
  for (let i = 0; i < count; i++) {
    const slide = hero.locator('.swiper-slide-active');
    await expect(slide).toHaveAttribute('data-swiper-slide-index', String(i));
    const image = slide.locator('img');
    await expect.poll(() => image.evaluate(el => el.complete && el.naturalWidth > 0)).toBe(true);
    seen.add(await slide.getAttribute('data-swiper-slide-index'));
    if (i + 1 < count) {
      await hero.evaluate(el => el.swiper.slideNext(0));
    }
  }
  expect(seen.size).toBe(count);
});

test('workshops fetch one priority cover and defer the lower photo', async ({ page }) => {
  const requests = [];
  page.on('request', request => {
    if (request.url().includes('/images/talleres/portada-')) requests.push(request.url());
  });
  await page.goto(process.env.PW_ROUTE_WORKSHOPS || '/talleres/');
  const hero = page.locator('.bsc-workshops__hero img[fetchpriority="high"]');
  await expect(hero).toHaveAttribute('fetchpriority', 'high');
  await expect(hero).toHaveAttribute('loading', 'eager');
  await hero.evaluate(image => image.decode());
  await expect(page.locator('.bsc-workshops__photo-band img[loading]')).toHaveAttribute('loading', 'lazy');

  // A custom WordPress attachment takes precedence over the theme's art-directed cover.
  const src = await hero.evaluate(image => image.currentSrc);
  if (src.includes('/images/talleres/')) {
    const layout = await page.evaluate(() => matchMedia('(max-width: 760px)').matches ? 'movil' : 'escritorio');
    expect(src).toContain('/portada-' + layout + '-');
    expect(requests).toEqual([src]);
  }
});

test('a slow workshop cover keeps its crop and replaces the temporary preview', async ({ page }) => {
  let release;
  const gate = new Promise(resolve => { release = resolve; });
  await page.route('**/images/talleres/portada-*', async route => {
    await gate;
    await route.continue();
  });
  const hero = page.locator('.bsc-workshops__hero');
  const photo = hero.locator('picture img');
  const preview = hero.locator('.bsc-workshops__preview');
  await page.goto(process.env.PW_ROUTE_WORKSHOPS || '/talleres/', { waitUntil: 'domcontentloaded' });
  test.skip(!await photo.count(), 'The theme cover was replaced in WordPress');
  await expect(preview).toBeVisible();
  await expect(preview).toHaveAttribute('aria-hidden', 'true');
  const layout = await page.evaluate(() => matchMedia('(max-width: 760px)').matches ? 'movil' : 'escritorio');
  await expect(preview).toHaveAttribute('src', new RegExp('previa-' + layout + '\\.webp$'));
  const bounds = await photo.boundingBox();
  expect(await preview.boundingBox()).toEqual(bounds);
  release();
  await photo.evaluate(image => image.decode());
  await expect(preview).toHaveCount(0);
  expect(await photo.boundingBox()).toEqual(bounds);
});

test('workshop gallery shows covers without starting the corresponding videos', async ({ page }) => {
  const media = new Set();
  page.on('request', request => {
    if (request.resourceType() === 'media') media.add(request.url().split('#')[0]);
  });
  await page.goto(process.env.PW_ROUTE_WORKSHOPS || '/talleres/');
  await checkLandingStyles(page);
  const gallery = page.locator('[data-workshop-carousel]');
  const covers = gallery.locator('video[data-poster]');
  test.skip((await covers.count()) === 0, 'No workshop clips with a configured cover');
  const sources = await covers.evaluateAll(videos => videos.map(video => video.src.split('#')[0]));
  await gallery.scrollIntoViewIfNeeded();
  const visible = gallery.locator('[data-position] video[data-poster]');
  if (await visible.count()) {
    await expect.poll(() => visible.evaluateAll(list => list.every(video =>
      video.poster === video.dataset.poster && video.preload === 'none' && video.controls
    ))).toBe(true);
  }
  expect(sources.filter(src => media.has(src))).toEqual([]);
});
