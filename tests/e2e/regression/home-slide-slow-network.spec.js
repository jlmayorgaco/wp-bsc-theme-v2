const { test, expect } = require('@playwright/test');
const { expectsStorefront, routes } = require('../helpers/env');

test.beforeEach(() => {
  test.skip(!expectsStorefront(), 'The public storefront is disabled');
});

// CAP-12 / #322: with a limited connection the next hero slide must already be
// requested (or at least reserve its space and color) when the visitor swipes.
test('home hero slides are not blank under a slow connection', async ({ page, context }) => {
  const client = await context.newCDPSession(page);
  await client.send('Network.enable');
  await client.send('Network.emulateNetworkConditions', {
    offline: false,
    latency: 400,
    downloadThroughput: (400 * 1024) / 8,
    uploadThroughput: (400 * 1024) / 8,
  });
  await page.goto(routes.home, { waitUntil: 'domcontentloaded', timeout: 90000 });
  const hero = page.locator('.bsc__home-swiper');
  const count = await hero.locator('.swiper-wrapper .swiper-slide:not(.swiper-slide-duplicate)').count();
  test.skip(count < 2, 'This storefront only has a static hero');
  await expect(hero).toHaveClass(/swiper-initialized/, { timeout: 60000 });

  const report = [];
  for (let i = 0; i < Math.min(count, 4); i++) {
    const state = await hero.evaluate((el, index) => {
      const slide = el.querySelector(`.swiper-slide:not(.swiper-slide-duplicate)[data-swiper-slide-index="${index}"]`);
      const img = slide.querySelector('img');
      const box = slide.querySelector('.slide__image').getBoundingClientRect();
      return {
        index,
        hasImg: !!img,
        loading: img && img.getAttribute('loading'),
        complete: !!img && img.complete && img.naturalWidth > 0,
        height: Math.round(box.height),
        background: getComputedStyle(slide.querySelector('.slide__image')).backgroundColor,
      };
    }, i);
    report.push(state);
  }
  console.log(JSON.stringify(report));
  // The first two slides are the visible slide and its swipe neighbour: both are eager
  // and every slide reserves height and paints a placeholder color while it loads.
  for (const slide of report.slice(0, 2)) {
    expect(slide.hasImg).toBe(true);
    expect(slide.loading).toBe('eager');
    expect(slide.height).toBeGreaterThan(0);
  }
  // Later slides stay in a <template> until they become a neighbour, so only the color is checked.
  for (const slide of report) {
    expect(slide.background).not.toBe('rgba(0, 0, 0, 0)');
  }
});
