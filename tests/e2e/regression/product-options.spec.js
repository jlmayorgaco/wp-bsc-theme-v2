const { test, expect } = require('@playwright/test');

const origin = 'https://bsc.local';
const sizes = '[data-bsc-size-option]';
const tones = '[data-bsc-color-option]';
const cart = '.bsc__product-info .bsc__product-cart';

async function productPage(page, baseURL, mutate, edit = null, items = [], query = '') {
  test.skip(new URL(baseURL).hostname !== 'bsc.local', 'Requires the local two-size product.');
  const errors = [];
  page.on('pageerror', err => errors.push(err.message));
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.route('**/*', async route => {
    const req = route.request();
    const url = new URL(req.url());
    if (url.origin !== origin) return route.abort();
    if (req.isNavigationRequest() && edit) {
      const response = await route.fetch({ maxRedirects: 0 });
      return route.fulfill({ response, body: edit(await response.text()) });
    }
    const data = Object.fromEntries(new URLSearchParams(req.postData() || ''));
    if (['bsc_add_to_cart', 'update_cart_quantity'].includes(data.action)) return mutate(route, data);
    if (data.action === 'bsc_get_cart_quantities') return route.fulfill({ json: { success: true, data: items } });
    if (url.searchParams.get('wc-ajax') === 'get_refreshed_fragments') return route.fulfill({ json: { fragments: {} } });
    if (req.method() === 'POST') return route.fulfill({ json: { success: true } });
    return route.continue();
  });
  const response = await page.goto(origin + '/product/6-5/' + query);
  expect(response.status()).toBe(200);
  await expect(page.locator(cart + ' .is-selection-required')).toBeVisible();
  return errors;
}

test('@webkit mobile option prices are visible before selection and follow the chosen size', async ({ page, baseURL }) => {
  const errors = await productPage(page, baseURL, route => route.abort());
  const buy = page.locator(cart + ' .bsc__button-add-to-cart');
  await expect(buy).toHaveAttribute('data-option-range', /89.900/);
  await expect(buy).toHaveAccessibleName(/tamaño.*89.900/i);
  await expect(page.locator('html')).not.toHaveClass(/bsc-instagram-product/);
  if (page.viewportSize().width <= 768) {
    await expect(buy).toBeInViewport({ ratio: 0.99 });
    expect(await buy.evaluate(b => b.scrollWidth <= b.clientWidth + 1 && b.scrollHeight <= b.clientHeight + 1)).toBe(true);
  }
  await page.locator(sizes).first().click();
  await expect(buy).not.toHaveAttribute('data-option-range');
  await expect(buy).toHaveAttribute('data-cart-price', /89.900/);
  expect(errors).toEqual([]);
});

test('@webkit Instagram compact page keeps the gallery and lets buyers choose before the description', async ({ page, baseURL }) => {
  const query = '?utm_source=instagram&utm_medium=social&utm_campaign=bsc_ficha&utm_content=compacta';
  const errors = await productPage(page, baseURL, route => route.abort(), null, [], query);
  await expect(page.locator('html')).toHaveClass(/bsc-instagram-product/);
  await expect(page.locator('.bsc__product-gallery')).toBeVisible();
  await expect(page.locator('.bsc__product-price')).toBeVisible();
  // BSC-15: options, then the main action, then the description.
  await expect(page.locator('[data-bsc-product-options] + .bsc__product-cart ~ .bsc__product-shortdesc')).toHaveCount(1);
  await expect(page.locator(sizes).first()).toHaveAttribute('aria-pressed', 'false');
  if (page.viewportSize().width <= 768) {
    await expect(page.locator('.bsc__product-price')).toBeInViewport();
    expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
  }
  await page.locator(cart + ' .bsc__button-add-to-cart').click();
  const first = page.locator(sizes).first();
  await expect(first).toBeInViewport();
  await first.click();
  await expect(first).toHaveAttribute('aria-pressed', 'true');
  expect(errors).toEqual([]);
});

function added(route, data, id = 'first') {
  return route.fulfill({ json: {
    cart_count: 1,
    cart_hash: id,
    bsc_cart_item: { key: id, product_id: Number(data.product_id), variant_key: data.bsc_product_variant_key || '', quantity: 1, stock_total: 2 },
    bsc_confirmation: { quantity: 1, subtotal: '$89.900' },
    fragments: { 'a.cart-contents': '<a class="cart-contents"><span class="count">1</span></a>' },
  } });
}

test('@webkit available sizes have full contrast, work by keyboard and keep errors next to the action', async ({ page, baseURL }) => {
  let calls = 0;
  const errors = await productPage(page, baseURL, async (route, data) => {
    if (++calls === 1) return route.fulfill({ status: 429, json: { success: false, data: { status: 'rate_limited', retry_after: 60 } } });
    return added(route, data);
  });
  const buy = page.locator(cart + ' .bsc__button-add-to-cart');
  const first = page.locator(sizes).first();
  const last = page.locator(sizes).last();
  await expect(first).toHaveCSS('opacity', '1');
  await expect(buy).toBeEnabled();
  await expect(buy).toHaveAccessibleName(/tamaño/i);
  // The launcher may mount between a tap and the cart reply, especially on iOS.
  const shift = await buy.evaluate(button => {
    const root = document.querySelector('[data-bsc-web]');
    if (!root) return 0;
    const launcher = root.querySelector('.bsc-web__launcher') || document.createElement('button');
    const mounted = launcher.isConnected;
    launcher.classList.add('bsc-web__launcher');
    launcher.remove();
    const before = button.offsetWidth;
    root.append(launcher);
    const after = button.offsetWidth;
    if (!mounted) launcher.remove();
    return Math.abs(before - after);
  });
  expect(shift).toBe(0);
  await buy.press('Enter');
  await expect(first).toBeFocused();
  expect(calls).toBe(0);
  await first.press('Space');
  await expect(first).toHaveAttribute('aria-pressed', 'true');
  await expect(last).toHaveCSS('opacity', '1');
  await expect(buy).toHaveAttribute('data-cart-price', /89.900/);
  await buy.press('Enter');
  const alert = page.locator(cart + ' [role=alert]');
  await expect(alert).toBeInViewport();
  await expect(alert).toContainText(/minuto/);
  await expect(page.locator(cart + ' .bsc__quantity-controls')).toHaveCount(0);
  expect(calls).toBe(1);
  await buy.press('Enter');
  const controls = page.locator(cart + ' .bsc__quantity-controls');
  await expect(controls).toBeVisible();
  await expect(controls.locator('.bsc__qty-minus')).toBeFocused();
  await expect(alert).toHaveCount(0);
  await expect(page.locator('dialog[open], .bsc__add-to-cart-toast')).toHaveCount(0);
  await expect(page.locator('.footer__shopping-cart')).toHaveAccessibleName(/pagar.*1 producto/i);
  expect(calls).toBe(2);
  expect(errors).toEqual([]);
});

test('@webkit late replies for another size never replace the active choice', async ({ page, baseURL }) => {
  let release;
  const pending = new Promise(resolve => { release = resolve; });
  const sent = [];
  const errors = await productPage(page, baseURL, async (route, data) => {
    sent.push(data);
    await pending;
    return added(route, data);
  });
  const buy = page.locator(cart + ' .bsc__button-add-to-cart');
  const first = page.locator(sizes).first();
  const last = page.locator(sizes).last();
  await first.click();
  await buy.click();
  await expect.poll(() => sent.length).toBe(1);
  await last.click();
  release();
  await expect(page.locator('.footer__cart-count').first()).toHaveText('1');
  await expect(buy).toBeVisible();
  await expect(buy).toHaveAttribute('data-cart-price', /139.900/);
  const controls = page.locator(cart + ' .bsc__quantity-controls');
  await expect(controls).toHaveCount(0);
  await first.click();
  await expect(controls).toHaveAttribute('data-variant-key', sent[0].bsc_product_variant_key);
  await expect(controls.locator('.bsc__qty-value')).toHaveText('1');
  expect(errors).toEqual([]);
});

test('@webkit a recommendation never inherits the main product size', async ({ page, baseURL }) => {
  const sent = [];
  await productPage(page, baseURL, async (route, data) => {
    sent.push(data);
    return added(route, data);
  });
  await page.locator(sizes).first().click();
  const button = page.locator('.bsc__product-recommendations .bsc__button-add-to-cart:visible:not([disabled])').first();
  await button.click();
  await expect.poll(() => sent.length).toBe(1);
  expect(sent[0]).not.toHaveProperty('bsc_product_variant_key');
  expect(sent[0]).not.toHaveProperty('bsc_size_variant_name');
  await expect(page.locator(cart + ' .bsc__button-add-to-cart')).toBeVisible();
});

test('@webkit numeric labels stay strings and an unavailable combination cannot trap the shopper', async ({ page, baseURL }) => {
  const sent = [];
  const errors = await productPage(page, baseURL, (route, data) => {
    sent.push(data);
    return added(route, data);
  }, html => {
    // Two disjoint combinations with numeric option names, without modifying WooCommerce.
    const group = '<section class="bsc-product-options__group bsc-product-options__group--color">'
      + '<span data-bsc-color-current-label></span>'
      + '<button type="button" data-bsc-color-option data-name="1" data-hex="#ee1122">1</button>'
      + '<button type="button" data-bsc-color-option data-name="2" data-hex="#ee1133">2</button></section>';
    return html.replace(/(<script[^>]*data-bsc-product-variant-matrix[^>]*>)([^<]+)(<\/script>)/, (_, start, matrix, end) => {
      const variants = JSON.parse(matrix).map((row, i) => ({ ...row, color_name: String(i + 1), color_hex: i ? '#ee1133' : '#ee1122' }));
      return start + JSON.stringify(variants) + end + group;
    });
  });
  const first = page.locator(tones).first();
  const second = page.locator(tones).last();
  const buy = page.locator(cart + ' .bsc__button-add-to-cart');
  await first.click();
  await page.locator(sizes).first().click();
  await expect(buy).toHaveAttribute('data-cart-price', /89.900/);
  await second.click();
  await expect(buy).toHaveClass(/is-selection-required/);
  await expect(page.locator('[data-bsc-selected-variant-key]')).toHaveValue('');
  await expect(page.locator(sizes).first()).toBeHidden();
  await page.locator(sizes).last().click();
  await buy.click();
  await expect.poll(() => sent.length).toBe(1);
  expect(sent[0].bsc_color_variant_name).toBe('2');
  expect(sent[0].bsc_size_variant_name).toBe('100 ml');
  expect(errors).toEqual([]);
});

test('@webkit changing sizes during removal preserves the other line and its price', async ({ page, baseURL }) => {
  const items = [];
  const removals = [];
  let release;
  const pending = new Promise(resolve => { release = resolve; });
  const errors = await productPage(page, baseURL, async (route, data) => {
    if (data.action === 'bsc_add_to_cart') {
      const item = { key: 'line-' + items.length, product_id: Number(data.product_id), variant_key: data.bsc_product_variant_key, quantity: 1, stock_total: 1 };
      items.push(item);
      return route.fulfill({ json: {
        cart_count: items.length, cart_hash: item.key, bsc_cart_item: item,
        bsc_confirmation: { quantity: items.length, subtotal: '$89.900' },
        fragments: { 'a.cart-contents': '<a class="cart-contents"><span class="count">' + items.length + '</span></a>' },
      } });
    }
    removals.push(data);
    await pending;
    const item = items.shift();
    return route.fulfill({ json: { success: true, data: {
      removed: true, cart_item_key: item.key, cart_count: items.length, product_id: item.product_id,
    } } });
  }, null, items);
  const counter = page.locator('.footer__cart-count').first();
  const buy = page.locator(cart + ' .bsc__button-add-to-cart');
  const controls = page.locator(cart + ' .bsc__quantity-controls');
  const first = page.locator(sizes).first();
  const last = page.locator(sizes).last();
  await first.click();
  await buy.click();
  await expect(controls).toHaveAttribute('data-item-key', 'line-0');
  await expect(controls.locator('.bsc__qty-plus')).toBeDisabled();
  await expect(page.locator('[data-bsc-variant-stock-status]')).toContainText('en tu bolsa');
  await expect(page.locator('[data-bsc-variant-stock-status]')).not.toHaveClass(/is-out-of-stock/);
  await last.click();
  await buy.click();
  await expect(controls).toHaveAttribute('data-item-key', 'line-1');
  await expect(counter).toHaveText('2');
  await first.click();
  await controls.locator('.bsc__qty-minus').click();
  await expect.poll(() => removals.length).toBe(1);
  await expect(controls.locator('.bsc__qty-value')).toHaveText('1');
  await last.click();
  release();
  await expect(counter).toHaveText('1');
  expect(removals[0].cart_item_key).toBe('line-0');
  await expect(controls).toHaveAttribute('data-item-key', 'line-1');
  await expect(buy).toBeHidden();
  await expect(buy).toHaveAttribute('data-cart-price', /139.900/);
  await first.click();
  await expect(buy).toBeVisible();
  await expect(controls).toHaveCount(0);
  expect(errors).toEqual([]);
});

test('@webkit removing stale stock keeps the next available size reachable', async ({ page, baseURL }) => {
  const sent = [];
  const errors = await productPage(page, baseURL, async (route, data) => {
    sent.push(data);
    if (sent.length === 1) return route.fulfill({ status: 409, json: {
      success: false, data: { error: 'No hay stock suficiente para agregar esa cantidad.', stock_total: 0 },
    } });
    return added(route, data);
  });
  const buy = page.locator(cart + ' .bsc__button-add-to-cart');
  await page.locator(sizes).first().click();
  await buy.click();
  await expect(page.locator(sizes).first()).toBeHidden();
  await expect(page.locator('[data-bsc-selected-variant-key]')).toHaveValue('');
  await expect(page.locator(cart + ' [role=alert]')).toBeVisible();
  await expect(buy).toBeEnabled();
  await page.locator(sizes).last().click();
  await expect(page.locator(cart + ' [role=alert]')).toHaveCount(0);
  await buy.click();
  await expect(page.locator(cart + ' .bsc__quantity-controls')).toBeVisible();
  expect(sent.length).toBe(2);
  expect(sent[0].bsc_product_variant_key).not.toBe(sent[1].bsc_product_variant_key);
  expect(errors).toEqual([]);
});

test('@webkit product details open and close from the keyboard with a single indicator', async ({ page, baseURL }) => {
  await productPage(page, baseURL, route => route.abort());
  const detail = page.locator('.bsc__product-detail-category').first();
  const trigger = detail.locator('summary');
  const icon = () => trigger.evaluate(el => getComputedStyle(el, '::after').content);
  await expect(trigger).toHaveCSS('list-style-type', 'none');
  expect((await trigger.boundingBox()).height).toBeGreaterThanOrEqual(44);
  expect(await icon()).toContain('+');
  await trigger.press('Enter');
  await expect(detail).toHaveJSProperty('open', true);
  // The optional WCAPF stylesheet uses an ASCII minus for the same expanded state.
  expect(await icon()).toMatch(/^"[-−]"$/);
  await trigger.press('Space');
  await expect(detail).toHaveJSProperty('open', false);
  expect(await icon()).toContain('+');
});
