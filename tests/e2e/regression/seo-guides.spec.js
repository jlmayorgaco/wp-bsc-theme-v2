const { test, expect } = require('@playwright/test');
const { existsSync } = require('node:fs');

const schema = (page, type) => page.locator('script[type="application/ld+json"]').evaluateAll(
  (tags, expected) => tags.map(tag => JSON.parse(tag.textContent)).find(x => x['@type'] === expected), type
);

test('@webkit Guías, asesoría y showroom en Bogotá', async ({ page, baseURL }) => {
  test.skip(new URL(baseURL).hostname !== 'bsc.local', 'Only the local fixture');
  test.setTimeout(100000);
  const problems = [];
  page.on('pageerror', err => problems.push(err.message));
  page.on('console', msg => { if (msg.type() === 'error' && !/ERR_FAILED/.test(msg.text())) problems.push(msg.text()); });
  await page.route('**/*', r => new URL(r.request().url()).hostname === 'bsc.local' ? r.continue() : r.abort());
  await page.context().addCookies(['bsc_analytics_consent', 'bsc_meta_consent'].map(name => ({
    url:baseURL, name, value:'denied',
  })));
  const check = async (slug, type) => {
    expect(new URL(page.url()).pathname).toBe(slug);
    await expect(page.locator('main h1')).toHaveCount(1);
    await expect(page.locator('main h1')).toBeVisible();
    await expect(page.locator('link[rel="canonical"]')).toHaveAttribute('href', new URL(slug, page.url()).href);
    await expect(page.locator('main')).not.toContainText(/Fatal error|Warning:|\{cat:/);
    await expect(page).toHaveTitle(/Bubbles/i);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
    const data = await schema(page, type);
    expect(data?.url).toBe(page.url());
    return data;
  };
  const landing = await page.goto('/blog/');
  test.skip(landing.status() === 404 && !process.env.BSC_REQUIRE_GUIDES, 'Run the local installer first');
  await page.goto('/');
  await page.locator('main .home__contact__blog-row').click();
  await check('/blog/', 'Blog');
  await expect(page.locator('.bsc-guides__strip')).toContainText('Bubble blog');
  await page.locator('.bsc-guides__jump').click();
  await expect(page.locator('#titulo-guias')).toBeInViewport();
  const links = await page.locator('.bsc-guides__list a').evaluateAll(nodes => nodes.map(n => n.href));
  expect(links.length).toBeGreaterThanOrEqual(7);
  expect(links.every(link => new URL(link).pathname.startsWith('/blog/'))).toBeTruthy();
  await page.locator('.bsc-guides__list a[href*="donde-comprar-skincare-bogota"]').click();
  const article = await check('/blog/donde-comprar-skincare-bogota/', 'BlogPosting');
  expect(article.dateModified).toBeTruthy();
  await expect(page.locator('.bsc-guides__photo img')).toBeVisible();
  await expect(page.locator('.bsc-guides__list a')).toHaveCount(3);
  await expect(page.locator('.bsc-guides__list a[href*="donde-comprar-skincare-bogota"]')).toHaveCount(0);
  await page.locator('main .bsc-guides__jump').click();
  await expect(page.locator('.bsc-guides__body h2').first()).toBeInViewport();
  await page.locator('.bsc-guides__body a[href$="/contact-us/"]').click();
  const store = await check('/contact-us/', 'Store');
  expect(store.openingHoursSpecification.dayOfWeek).toHaveLength(6);
  expect(store.openingHoursSpecification.opens).toBe('10:00');
  expect(store.openingHoursSpecification.closes).toBe('18:00');
  await expect(page.locator('main')).toContainText('Lunes a sábado');
  const map = new URL(await page.locator('[data-bsc-intent="directions"]').getAttribute('href'));
  expect(map.searchParams.get('query')).toContain(store.address.streetAddress);
  await expect(page.locator('#bsc-contact-form')).toBeVisible();
  await page.locator('main a[href$="/asesoria-skincare/"]').click();
  const service = await check('/asesoria-skincare/', 'Service');
  expect(service.offers.price).toBe('30000');
  await expect(page.locator('[data-bsc-intent="consultation"]')).toHaveAttribute('href', /api\.whatsapp\.com/);
  await page.getByText('Ver todas las guías', { exact:true }).click();
  await check('/blog/', 'Blog');
  await page.goto('/faq/');
  await expect(page.locator('main li').filter({hasText:'Showroom en Bogotá'})).toContainText('lunes a sábado de 10 a. m. a 6 p. m.');
  expect(problems).toEqual([]);
});

test('@webkit Solo se miden intenciones autorizadas sin el destino ni datos privados', async ({page}) => {
  const jquery = process.env.BSC_TEST_JQUERY || '../../../wp-includes/js/jquery/jquery.min.js';
  test.skip(!existsSync(jquery), 'Requires WordPress jQuery');
  const url = 'https://store.example.test/contact-us/';
  await page.route('**/*', r => {
    const path = new URL(r.request().url()).pathname;
    if (path === '/jquery.js') return r.fulfill({path:jquery, contentType:'application/javascript'});
    if (path === '/analytics.js') return r.fulfill({path:'js/analytics.js', contentType:'application/javascript'});
    if (path !== '/contact-us/') return r.abort();
    return r.fulfill({ contentType:'text/html', body:'<main><a href="#private" data-bsc-intent="directions">Mapa</a><a href="#bad" data-bsc-intent="private">Otro</a></main><script src="/jquery.js"></script><script>window.calls=[];window.gtag=(...p)=>{if(p[0]==="event")calls.push(p)};window.bsc_analytics={measurement_id:"G-QA",consent_required:true};</script><script src="/analytics.js"></script>' });
  });
  for (const value of ['denied','granted']) {
    await page.context().addCookies([{url,name:'bsc_analytics_consent',value}]);
    await page.goto(url);
    await page.getByText('Mapa').click();
    await page.getByText('Otro').click();
    const signals = await page.evaluate(()=>window.calls.filter(x=>x[1].startsWith('bsc_')));
    expect(signals.length).toBe(value === 'granted' ? 1 : 0);
    expect(JSON.stringify(signals)).not.toContain('private');
    if (signals.length) expect(signals[0][1]).toBe('bsc_directions_click');
  }
});
