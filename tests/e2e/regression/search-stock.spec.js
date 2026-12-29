const { test, expect } = require('@playwright/test');

const origin = 'https://bsc.local';
const cards = '.bsc__search-page [data-bsc-list-item]';

test.beforeEach(async ({ page, baseURL }) => {
  test.skip(new URL(baseURL).hostname !== 'bsc.local', 'Only use the Local stock fixture');
  await page.context().addCookies(['analytics', 'meta'].map(key => ({
    name: 'bsc_' + key + '_consent', url: origin, value: 'denied',
  })));
  await page.route('**/*', route => {
    const request = route.request();
    if (new URL(request.url()).origin !== origin || request.method() !== 'GET') return route.abort();
    return route.continue();
  });
});

test('@webkit sold-out model names explain the stock gap and lead to available options', async ({ page }) => {
  await page.goto(origin + '/?s=345');
  const panel = page.locator('.bsc-search-stock');
  await expect(panel.getByRole('heading', { name: 'Agotados por ahora' })).toBeVisible();
  await expect(page.locator('.bsc__search-count')).toHaveCount(0);
  await expect(panel.locator('button, [data-add-to-cart]')).toHaveCount(0);
  const links = panel.getByRole('link', { name: /Pedir aviso por WhatsApp para/ });
  await expect(links).toHaveCount(2);
  for (const link of await links.all()) {
    const draft = new URL(await link.getAttribute('href'));
    expect(draft.origin + draft.pathname).toBe('https://api.whatsapp.com/send');
    expect(draft.searchParams.get('text')).toMatch(/345.*\(ref\. 123(?:03|15)\)/i);
    await expect(link).toHaveAttribute('rel', /noreferrer/);
    expect((await link.boundingBox()).height).toBeGreaterThanOrEqual(44);
  }
  await expect(panel.getByRole('heading', { name: 'Otras opciones disponibles' })).toBeVisible();
  await expect(page.locator(cards)).toHaveCount(4);
  const item = page.locator('.bsc__search-page .card__images').first();
  await expect(item).toHaveAttribute('href', /^https:\/\/bsc\.local\/product\//);
  await item.click();
  await expect(page).toHaveURL(/\/product\//);
});

test('@webkit search pages follow the full group even when WordPress finds fewer matches', async ({ page }) => {
  await page.goto(origin + '/?s=skincare');
  const results = page.locator('.bsc__search-page .card__images');
  const hrefs = () => results.evaluateAll(list => list.map(a => a.href));
  await expect(results).toHaveCount(24);
  const first = await hrefs();
  await page.locator('.shop__pagination a.next').click();
  await expect(page).toHaveURL(origin + '/?s=skincare&bsc_search_page=2');
  await expect(results).toHaveCount(24);
  expect((await hrefs()).some(link => first.includes(link))).toBe(false);
  await page.goto(origin + '/?s=skin%20care&bsc_search_page=900');
  await expect(page.locator('.shop__pagination .current')).toHaveText('7');
  await expect(results).toHaveCount(12);
  await expect(page.locator('.shop__pagination a.prev')).toHaveAttribute('href', /skin%20care&bsc_search_page=6/);
});

test('@webkit throttled suggestions keep an accessible path to full results', async ({ page }) => {
  await page.route('**/*action=bsc_search_products*', route => route.fulfill({
    status: 429, headers: { 'Retry-After': '2' }, body: '',
  }));
  await page.goto(origin + '/');
  await page.locator('.btn-search-toggle:visible, #mobile-search-btn:visible').first().click();
  const input = page.locator('.header-search-input:visible').first();
  await input.fill('boster');
  await expect(page.getByText(/Vuelve a intentar en 2 segundos/)).toBeVisible();
  await expect(page.locator('.search-result-item--all:visible')).toHaveText('Abrir búsqueda completa');
  await input.press('ArrowDown');
  await input.press('Enter');
  await expect(page).toHaveURL(/\/\?s=boster/);
  await expect(page.locator(cards).first()).toBeVisible();
});

test('@webkit live suggestions replace a delayed response and lead to a known stock gap', async ({ page }) => {
  let release;
  const delayed = new Promise(resolve => { release = resolve; });
  await page.route('**/*action=bsc_search_products*q=boster&*', async route => {
    await delayed;
    await route.fulfill({ json: { success: true, data: { products: [{ name: 'Delayed product' }] } } });
  });
  await page.goto(origin + '/');
  await page.locator('.btn-search-toggle:visible, #mobile-search-btn:visible').first().click();
  const input = page.locator('.header-search-input:visible').first();
  const slow = page.waitForRequest('**/*action=bsc_search_products*q=boster&*');
  await input.fill('boster');
  await slow;
  const current = page.waitForResponse('**/*action=bsc_search_products*q=crema&*');
  await input.fill('crema');
  const response = await current;
  release();
  expect(response.ok()).toBe(true);
  const products = (await response.json()).data.products;
  expect(products).toHaveLength(8);
  expect(products.every(product => product.availability === 'instock' && product.price)).toBe(true);
  await expect(page.locator('.search-results:visible .search-result-name').first()).toHaveText(products[0].name);
  await expect(page.getByText('Delayed product')).toHaveCount(0);
  await input.fill('345');
  const more = page.locator('.search-result-item--all:visible');
  await expect(more).toHaveText('Ver opciones en la tienda');
  await more.click();
  await expect(page.locator('.bsc-search-stock li')).toHaveCount(2);
});
