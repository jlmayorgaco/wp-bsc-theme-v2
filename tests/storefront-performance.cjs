// Local mobile lab, never field data. Run from the theme with BSC_LOCAL_INTEGRATION=1.
// node tests/storefront-performance.cjs /path/outside/repo/results.json
// Append --home for VEN-08. Three cold and warm loads, CPU x4, consent denied, no cart calls.
const fs = require('node:fs');
const assert = require('node:assert/strict');
const { chromium } = require('@playwright/test');

const origin = 'https://bsc.local';
const output = process.argv[2];
assert.equal(process.env.BSC_LOCAL_INTEGRATION, '1', 'Explicit local integration opt-in required.');
assert(output && !fs.existsSync(output), 'Choose a new JSON file for this run.');
const homeOnly = process.argv.includes('--home');
const paths = homeOnly ? { home: '/' } : {
  home: '/',
  category: '/product-category/group-skin-care/sk-rutina/sk-rutina-s4-tonicos/',
  product: '/product/rice-mask/',
  checkout: '/checkout/',
};
const network = { offline: false, latency: 75, downloadThroughput: 625000, uploadThroughput: 187500 };
const screen = { width: 390, height: 844 };
const results = { paths, screen, network, repetitions: 3, settleMs: 1250, rows: [] };
if (homeOnly) results.slowdown = 4;

function inspectHome() {
  const hero = document.querySelector('.bsc__home-swiper img[fetchpriority="high"]');
  const active = [...document.querySelectorAll('link[rel="preload"][as="image"]')]
    .filter(link => !link.media || matchMedia(link.media).matches);
  const sliders = [...document.querySelectorAll('div.bsc__slider')];
  return {
    preload: !!hero?.currentSrc && active.length === 1 &&
      (active[0].href === hero.currentSrc || active[0].imageSrcset.includes(hero.currentSrc)),
    heroRequests: hero?.currentSrc ? performance.getEntriesByName(hero.currentSrc).length : 0,
    sliders: sliders.length,
    repeated: sliders.some(slider => {
      const links = [...slider.querySelectorAll('a.card__images')].map(a => a.href);
      return new Set(links).size !== links.length;
    }),
    overflow: document.documentElement.scrollWidth > innerWidth,
  };
}

function observe() {
  const state = { lcp: null, element: '', cls: 0, shift: '', tap: null };
  window.bscLab = state;
  new PerformanceObserver(list => {
    for (const entry of list.getEntries()) {
      state.lcp = Math.round(entry.startTime);
      state.element = entry.url ? new URL(entry.url).pathname.split('/').pop() : entry.element?.tagName || '';
    }
  }).observe({ type: 'largest-contentful-paint', buffered: true });
  let start = 0, previous = 0, sum = 0;
  new PerformanceObserver(list => {
    for (const entry of list.getEntries()) {
      if (entry.hadRecentInput) continue;
      const time = entry.startTime;
      if (time - previous >= 1000 || time - start >= 5000) { start = time; sum = 0; }
      previous = time;
      sum += entry.value;
      if (sum > state.cls) {
        state.cls = sum;
        const node = entry.sources?.[0]?.node;
        state.shift = node?.classList?.[0] || node?.tagName || '';
      }
    }
  }).observe({ type: 'layout-shift', buffered: true });
  // Two frames after the menu tap are a reproducible response proxy, not INP.
  window.addEventListener('pointerdown', event => {
    if (!event.target.closest('#mobileMenuToggle')) return;
    const time = event.timeStamp;
    requestAnimationFrame(() => requestAnimationFrame(() => {
      state.tap = Math.round(performance.now() - time);
    }));
  }, { capture: true, once: true });
}

function measure() {
  const nav = performance.getEntriesByType('navigation')[0];
  const resources = performance.getEntriesByType('resource').filter(entry => entry.name.startsWith(location.origin + '/'));
  const bytes = re => resources.filter(entry => re.test(new URL(entry.name).pathname))
    .reduce((total, entry) => total + entry.transferSize, 0);
  const config = window.bsc_analytics || {};
  return {
    ...window.bscLab,
    cls: Number(window.bscLab.cls.toFixed(4)),
    ttfb: Math.round(nav.responseStart - nav.requestStart),
    load: Math.round(nav.loadEventEnd),
    transferred: nav.transferSize + bytes(/./),
    images: bytes(/\.(webp|avif|jpe?g|png|svg|gif)$/i),
    styles: bytes(/\.css$/i),
    fonts: bytes(/\.(woff2?|ttf|otf)$/i),
    scripts: bytes(/\.js$/i),
    requests: resources.length + 1,
    ajax: resources.filter(entry => /admin-ajax|wc-ajax/.test(entry.name)).length,
    cached: resources.filter(entry => !entry.transferSize && entry.decodedBodySize).length,
    top: resources.filter(entry => entry.transferSize > 0).sort((a,b) => b.transferSize - a.transferSize)
      .slice(0, 5).map(entry => [new URL(entry.name).pathname.split('/').pop(), entry.transferSize]),
    gaConfigured: !!config.measurement_id, metaEnabled: !!config.meta_tracking,
    content: document.querySelectorAll('.bsc__product-card').length,
    h1: document.querySelectorAll('h1').length,
    horizontalOverflow: Math.max(0, document.documentElement.scrollWidth - innerWidth),
    navigation: nav.type,
  };
}

async function run(browser, choice, repetition) {
  const context = await browser.newContext({
    ignoreHTTPSErrors: true, serviceWorkers: 'block', viewport: screen, isMobile: true,
    hasTouch: true, deviceScaleFactor: 2, locale: 'es-CO', timezoneId: 'America/Bogota',
  });
  try {
    await context.addCookies(['bsc_analytics_consent', 'bsc_meta_consent'].map(name => ({ url: origin, name, value: choice })));
    await context.addInitScript(observe);
    const page = await context.newPage();
    const cdp = await context.newCDPSession(page);
    await cdp.send('Network.enable');
    if (homeOnly) await cdp.send('Emulation.setCPUThrottlingRate', { rate: results.slowdown });
    await cdp.send('Network.emulateNetworkConditions', network);
    let errors = [];
    page.on('pageerror', error => errors.push(error.name));
    page.on('response', res => {
      if (res.status() >= 400 && new URL(res.url()).origin === origin) errors.push('HTTP ' + res.status());
    });
    page.on('requestfailed', request => {
      const url = new URL(request.url());
      if (url.origin === origin && request.failure()?.errorText !== 'net::ERR_ABORTED') errors.push('failed ' + request.resourceType());
      if (url.origin !== origin) errors.push('blocked external ' + url.hostname);
    });
    for (const [route, path] of Object.entries(paths)) {
      if (route === 'checkout') {
        // Only the local guest cart is touched. Never fill or submit the order form.
        await page.goto(origin + '/');
        const add = page.locator('.bsc__product-card .bsc__button-add-to-cart:visible:not([disabled])').first();
        await add.tap({ timeout: 10000 });
        await page.locator('.footer__shopping-cart.has-items').waitFor({ timeout: 15000 });
      }
      await page.goto('about:blank');
      await cdp.send('Network.clearBrowserCache');
      for (const cache of ['cold', 'warm']) {
        errors = [];
        const target = origin + path + (choice === 'granted' ? '?bsc_meta_view=1' : '');
        const response = await page.goto(target, { waitUntil: 'load', timeout: 45000 });
        assert.equal(response.status(), 200);
        assert.equal(new URL(page.url()).pathname, path);
        await page.waitForTimeout(results.settleMs);
        if (route === 'checkout') assert.equal(await page.locator('form[name="checkout"]').count(), 1);
        const toggle = page.locator('#mobileMenuToggle');
        if (await toggle.isVisible()) {
          await toggle.tap({ timeout: 4000 });
          await page.waitForFunction(() => window.bscLab.tap !== null, null, { timeout: 2500 });
          if (await toggle.getAttribute('aria-expanded') !== 'true') errors.push('menu did not open');
        }
        const row = { repetition, choice, route, cache, ...await page.evaluate(measure), errors };
        if (homeOnly) row.home = await page.evaluate(inspectHome);
        results.rows.push(row);
        fs.writeFileSync(output, JSON.stringify(results, null, 2));
        console.log(repetition, choice, route, cache, row.ttfb, row.lcp, row.cls, row.transferred, row.tap, row.errors);
        await page.goto('about:blank');
      }
    }
  } finally { await context.close(); }
}

(async () => {
  // A closed proxy blocks third-party traffic without disabling the browser's HTTP cache.
  const browser = await chromium.launch({ proxy: { server: 'http://127.0.0.1:9', bypass: 'bsc.local' } });
  results.browser = browser.version();
  try {
    for (let repetition = 1; repetition <= results.repetitions; repetition++) {
      for (const choice of homeOnly ? ['denied'] : ['denied', 'granted']) await run(browser, choice, repetition);
    }
    assert.equal(results.rows.length, homeOnly ? 6 : 48);
    if (homeOnly) {
      for (const row of results.rows.filter(item => item.cache === 'cold')) {
        assert(!row.errors.length && row.home.sliders > 0 && !row.home.repeated && !row.home.overflow, 'Check home layout and requests.');
        assert(row.home.preload && row.home.heroRequests === 1, 'Expected one matching preload and hero image request.');
        assert(row.lcp > 0 && row.lcp < 4000 && row.transferred > 0 && row.transferred < 1200000, 'Check home LCP and transfer size.');
      }
    }
  } finally { await browser.close(); }
})().catch(error => { console.error(error.message); process.exitCode = 1; });
