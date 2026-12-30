const { test, expect } = require('@playwright/test');

const origin = 'https://bsc.local';
const group = origin + '/product-category/group-skin-care/';
const parent = group + 'sk-rutina/';
const cards = '#bscProductsContainer .card__images';
const form = '#bscFiltersForm';

test.beforeEach(async ({ page, baseURL }) => {
  test.skip(new URL(baseURL).hostname !== 'bsc.local', 'Use the local BSC catalog');
  await page.context().addCookies(['analytics', 'meta'].map(key => ({
    name: 'bsc_' + key + '_consent', url: origin, value: 'denied',
  })));
  await page.route('**/*', route => {
    const request = route.request();
    if (new URL(request.url()).origin !== origin || request.method() !== 'GET') return route.abort();
    return route.continue();
  });
});

const links = page => page.locator(cards).evaluateAll(list => list.map(a => a.href));
const waitForFilter = page => page.waitForResponse(r => new URL(r.url()).searchParams.get('action') === 'bsc_filter_products');

async function openForm(page) {
  const toggle = page.locator('.bsc__filters-mobile-toggle');
  if (await toggle.isVisible() && await toggle.getAttribute('aria-expanded') !== 'true') {
    await toggle.click();
  }
  await expect(page.locator(form)).toBeVisible();
}

async function closeForm(page) {
  const button = page.locator('.bsc__filters-mobile-close');
  if (await button.isVisible()) await button.click();
}

test('@webkit a group has a second page with a canonical URL and distinct products', async ({ page }) => {
  await page.goto(group);
  const initial = await links(page);
  expect(initial).toHaveLength(24);
  const next = page.locator('#bscPaginationContainer a.next');
  await expect(next).toHaveAttribute('href', group + 'page/2/');
  await next.click();
  await expect(page).toHaveURL(group + 'page/2/');
  await expect(page.locator('link[rel=canonical]')).toHaveAttribute('href', page.url());
  await expect(page).toHaveTitle(/Página 2/);
  await expect(page.locator(cards)).toHaveCount(24);
  const second = await links(page);
  expect(second).toHaveLength(24);
  expect(second.some(link => initial.includes(link))).toBe(false);
  const index = await page.locator('script[type="application/ld+json"]').evaluateAll(scripts =>
    scripts.map(node => JSON.parse(node.textContent)).find(item => item['@type'] === 'ItemList'));
  expect(index.itemListElement.map(item => item.url)).toEqual(second);
});

test('@webkit parent filters match the AJAX result after reload and keep their own page links', async ({ page }) => {
  await page.goto(parent + 'page/2/');
  await openForm(page);
  await expect(page.locator(form + ' [name=category]')).toHaveValue('sk-rutina');
  await page.locator(form + ' summary').filter({ hasText: 'Tipo de Piel' }).click();
  const pending = waitForFilter(page);
  await page.locator(form + ' [name=piel][value=sk-tipo-piel-grasa]').check();
  const response = await pending;
  expect(response.ok()).toBe(true);
  expect(new URL(response.url()).searchParams.has('max_price')).toBe(false);
  await expect(page.locator('#bscProductsContainer')).not.toHaveAttribute('aria-busy', 'true');
  const current = parent + '?piel=sk-tipo-piel-grasa';
  await expect(page).toHaveURL(current);
  await closeForm(page);
  await expect(page.locator(cards).first()).toBeVisible();
  const result = await links(page);
  const next = page.locator('#bscPaginationContainer a.next');
  await expect(next).toHaveAttribute('href', parent + 'page/2/?piel=sk-tipo-piel-grasa');
  await page.reload();
  await expect(page.locator('meta[name=robots]')).toHaveAttribute('content', /noindex/);
  expect(await links(page)).toEqual(result);
  await next.click();
  await expect(page).toHaveURL(parent + 'page/2/?piel=sk-tipo-piel-grasa');
  await expect(page.locator(form + ' [name=piel]:checked')).toHaveValue('sk-tipo-piel-grasa');
  await expect(page.locator(cards).first()).toBeVisible();
  expect((await links(page)).some(url => result.includes(url))).toBe(false);
  await page.goBack();
  await expect(page).toHaveURL(current);
  await expect(page.locator(form + ' [name=piel]:checked')).toHaveValue('sk-tipo-piel-grasa');
  expect(await links(page)).toEqual(result);
});

test('@webkit sorting keeps items above the old ceiling and a finite price can be cleared', async ({ page }) => {
  await page.goto(group);
  await openForm(page);
  await expect(page.locator('#max_price_output')).toHaveText('Sin límite');
  const pending = waitForFilter(page);
  await page.locator(form + ' select[name=orderby]').selectOption('price-desc');
  const response = await pending;
  expect(response.ok()).toBe(true);
  await expect(page).toHaveURL(group + '?orderby=price-desc');
  await expect(page.locator(cards).first()).toHaveAttribute('href', /double-lasting-serum-foundation/);
  await expect(page.locator('#bscPaginationContainer a.next')).toHaveAttribute('href', group + 'page/2/?orderby=price-desc');
  const sorted = await links(page);
  await page.reload();
  expect(await links(page)).toEqual(sorted);
  await openForm(page);
  const changed = waitForFilter(page);
  await page.locator('#max_price').fill('1000');
  expect((await changed).ok()).toBe(true);
  await closeForm(page);
  const reset = page.getByRole('link', { name: 'Quitar filtros', exact: true });
  await expect(reset).toHaveAttribute('href', group);
  await expect(page.locator(cards)).toHaveCount(0);
  await page.reload();
  await expect(reset).toHaveAttribute('href', group);
  await reset.click();
  await expect(page).toHaveURL(group);
  await expect(page.locator(cards).first()).toBeVisible();
});

test('@webkit a failed filter request preserves a working link and does not report zero stock', async ({ page }) => {
  await page.goto(parent);
  await openForm(page);
  await page.route('**/admin-ajax.php?*', route => {
    if (new URL(route.request().url()).searchParams.get('action') !== 'bsc_filter_products') return route.fallback();
    return route.fulfill({ status: 403, body: '-1' });
  });
  await page.locator(form + ' select[name=orderby]').selectOption('price');
  await closeForm(page);
  const retry = page.getByRole('link', { name: 'Volver a cargar con estos filtros' });
  await expect(retry).toHaveAttribute('href', '/product-category/group-skin-care/sk-rutina/?orderby=price');
  await expect(page.locator('#bscProductsContainer')).not.toContainText('disponibles');
  await retry.click();
  await expect(page.locator(cards).first()).toBeVisible();
  await expect(page).toHaveURL(parent + '?orderby=price');
});

async function captureListEvents(page, permitted) {
  // Use either the local gtag configuration or its dataLayer fallback, without loading a remote tag.
  if (permitted) {
    await page.context().addCookies([{ name: 'bsc_analytics_consent', value: 'granted', url: origin }]);
  }
  await page.addInitScript(() => {
    window.testListEvents = [];
    window.gtag = (kind, event, data) => {
      if (kind !== 'event') return;
      const { send_to, ...ecommerce } = data;
      window.testListEvents.push({ event, ecommerce });
    };
  });
}

const observed = page => page.evaluate(() => [
  ...window.testListEvents,
  ...(window.dataLayer || []).filter(d => d.event && d.ecommerce),
].filter(d => d.event === 'view_item_list' || d.event === 'select_item'));

async function sortGrid(page, value) {
  const pending = waitForFilter(page);
  await page.locator(form + ' select[name=orderby]').selectOption(value);
  const response = await pending;
  expect(response.ok()).toBe(true);
  await expect(page.locator('#bscProductsContainer')).not.toHaveAttribute('aria-busy', 'true');
  return (await response.json()).data.catalog_list;
}

async function selectWithoutLeaving(page, index) {
  await page.locator(cards).nth(index).evaluate(link => {
    link.addEventListener('click', event => event.preventDefault(), { once: true });
    link.click();
  });
}

test('@webkit a new GA4 list and selected item match the live order and price after sorting', async ({ page }) => {
  await captureListEvents(page, true);
  await page.goto(group);
  const first = await observed(page);
  expect(first.map(event => event.event)).toEqual(['view_item_list']);
  await openForm(page);
  const listing = await sortGrid(page, 'price-desc');
  await closeForm(page);
  const ids = await page.locator('#bscProductsContainer [data-bsc-list-item]').evaluateAll(
    items => items.map(item => item.dataset.bscListItem)
  );
  expect(ids).toHaveLength(24);
  expect(listing.items.map(item => item.item_id)).toEqual(ids);
  expect(listing.items.every((item, index) => item.index === index && item.price > 0 && item.quantity === 1)).toBe(true);
  expect(listing.currency).toBe('COP');
  expect(JSON.stringify(listing)).not.toMatch(/uncategorized|sin categorizar/i);
  const added = ids.findIndex(id => !first[0].ecommerce.items.some(item => item.item_id === id));
  expect(added).toBeGreaterThanOrEqual(0);
  expect(await observed(page)).toEqual([...first, { event: 'view_item_list', ecommerce: listing }]);
  await page.evaluate(data => document.dispatchEvent(new CustomEvent('bsc:catalog-updated', { detail: data })), listing);
  await selectWithoutLeaving(page, added);
  expect((await observed(page)).slice(2)).toEqual([{
    event: 'select_item', ecommerce: { ...listing, items: [listing.items[added]] },
  }]);
  await page.reload();
  const refreshed = await page.locator('#bsc-ga4-page').evaluate(node => JSON.parse(node.textContent));
  expect(refreshed.ecommerce).toEqual(listing);
});

test('@webkit changing consent after a filter reports only the current grid and stops on withdrawal', async ({ page }) => {
  await captureListEvents(page, false);
  await page.goto(group);
  await openForm(page);
  const current = await sortGrid(page, 'price-desc');
  await closeForm(page);
  await selectWithoutLeaving(page, 0);
  expect(await observed(page)).toEqual([]);
  await page.locator('[data-bsc-cookie-open]').click();
  await page.locator('[data-bsc-cookie-details] [name=bsc_analytics_consent]').check();
  await page.locator('[data-bsc-cookie-details] [type=submit]').click();
  const expected = [{ event: 'view_item_list', ecommerce: current }];
  expect(await observed(page)).toEqual(expected);
  await page.locator('[data-bsc-cookie-open]').click();
  await page.locator('[data-bsc-cookie-details] [data-bsc-cookie-reject]').click();
  await openForm(page);
  await sortGrid(page, 'price');
  await closeForm(page);
  await selectWithoutLeaving(page, 1);
  expect(await observed(page)).toEqual(expected);
});

test('@webkit a grid loaded from an empty result reports once and never reuses a stale card', async ({ page }) => {
  await captureListEvents(page, true);
  await page.goto(group + '?max_price=1000');
  await expect(page.locator(cards)).toHaveCount(0);
  expect(await observed(page)).toEqual([]);
  await openForm(page);
  const pending = waitForFilter(page);
  await page.locator('#max_price').fill('200000');
  const response = await pending;
  expect(response.ok()).toBe(true);
  await expect(page.locator('#bscProductsContainer')).not.toHaveAttribute('aria-busy', 'true');
  const listing = (await response.json()).data.catalog_list;
  expect(listing.items.length).toBeGreaterThan(0);
  await closeForm(page);
  expect(await observed(page)).toEqual([{ event: 'view_item_list', ecommerce: listing }]);
  // Legacy cached responses can omit metadata, or contain ranks from a previous render.
  await page.evaluate(data => {
    data.items[0].index = 500;
    document.dispatchEvent(new CustomEvent('bsc:catalog-updated', { detail: data }));
  }, listing);
  await selectWithoutLeaving(page, 0);
  await page.evaluate(() => document.dispatchEvent(new CustomEvent('bsc:catalog-updated')));
  await selectWithoutLeaving(page, 0);
  expect(await observed(page)).toHaveLength(1);
});
