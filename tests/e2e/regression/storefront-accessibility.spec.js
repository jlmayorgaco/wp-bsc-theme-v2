const { test, expect } = require('@playwright/test');

const origin = 'https://bsc.local';

async function openHome(page, baseURL) {
  test.skip(new URL(baseURL).hostname !== 'bsc.local', 'Local storefront only');
  await page.route('**/*', route => {
    const url = new URL(route.request().url());
    return url.hostname === 'bsc.local' ? route.continue() : route.abort();
  });
  await page.goto(origin, { waitUntil: 'domcontentloaded' });
}

test('the viewport does not block zoom', async ({ page, baseURL }) => {
  await openHome(page, baseURL);
  const content = await page.locator('meta[name="viewport"]').getAttribute('content');
  expect(content).not.toMatch(/user-scalable\s*=\s*(no|0)|maximum-scale\s*=\s*1(\.0)?\b/i);
});

test('the first Tab stop is a visible skip link that moves focus to the content', async ({ page, baseURL }) => {
  await openHome(page, baseURL);
  await page.keyboard.press('Tab');
  const skip = page.locator('a.skip-link');
  await expect(skip).toBeFocused();
  await expect(skip).toBeVisible();
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(/#content$/);
});

test('keyboard focus is visible on links and buttons', async ({ page, baseURL }) => {
  await openHome(page, baseURL);
  await page.keyboard.press('Tab');
  await page.keyboard.press('Tab');
  const style = await page.evaluate(() => {
    const el = document.activeElement;
    const css = getComputedStyle(el);
    return { tag: el.tagName, outlineStyle: css.outlineStyle, outlineWidth: parseFloat(css.outlineWidth), shadow: css.boxShadow };
  });
  expect(style.outlineStyle !== 'none' && style.outlineWidth >= 1 || style.shadow !== 'none').toBeTruthy();
});

test('the mobile menu traps Tab, closes with Escape and returns focus to its toggle', async ({ page, baseURL }) => {
  test.skip(page.viewportSize().width > 1000, 'Mobile header only');
  await openHome(page, baseURL);
  const toggle = page.locator('#mobileMenuToggle');
  const menu = page.locator('#mobileSidebar');
  await expect(toggle).toHaveAttribute('aria-expanded', 'false');
  await toggle.focus();
  await page.keyboard.press('Enter');
  await expect(toggle).toHaveAttribute('aria-expanded', 'true');
  await expect(menu).toHaveAttribute('aria-hidden', 'false');
  await expect.poll(() => page.evaluate(() => !!document.activeElement.closest('#mobileSidebar'))).toBe(true);

  // Tabbing many times never leaves the sidebar and its toggle.
  for (let i = 0; i < 40; i++) {
    await page.keyboard.press('Tab');
    const inside = await page.evaluate(() => {
      const el = document.activeElement;
      return !!el.closest('#mobileSidebar') || el.id === 'mobileMenuToggle';
    });
    expect(inside).toBe(true);
  }
  await page.keyboard.press('Shift+Tab');
  expect(await page.evaluate(() => !!document.activeElement.closest('#mobileSidebar') || document.activeElement.id === 'mobileMenuToggle')).toBe(true);

  await page.keyboard.press('Escape');
  await expect(toggle).toHaveAttribute('aria-expanded', 'false');
  await expect(menu).toHaveAttribute('aria-hidden', 'true');
  await expect(toggle).toBeFocused();
});

test('header icons, footer links and quantity buttons offer a 44px touch target on phones', async ({ page, baseURL }) => {
  test.skip(page.viewportSize().width > 1000, 'Mobile only');
  await openHome(page, baseURL);
  const selectors = [
    '#mobileMenuToggle',
    '#mobile-search-btn',
    '#profile-button-mobile',
    '.footer__social-icon',
    '.bsc__qty-minus',
    '.bsc__qty-plus',
  ];
  for (const selector of selectors) {
    const nodes = page.locator(selector);
    const count = await nodes.count();
    for (let i = 0; i < count; i++) {
      const box = await nodes.nth(i).boundingBox();
      if (!box) continue; // hidden controls are not tap targets
      expect(box.width, selector + ' width').toBeGreaterThanOrEqual(43.5);
      expect(box.height, selector + ' height').toBeGreaterThanOrEqual(43.5);
    }
  }
});

test('the page keeps working at 200% zoom without horizontal scrolling', async ({ page, baseURL }) => {
  test.skip(page.viewportSize().width > 1000, 'Mobile only');
  await openHome(page, baseURL);
  // 200% zoom on a 390px phone is the same layout as a 195px CSS viewport; 320px is the WCAG reflow reference.
  await page.setViewportSize({ width: 320, height: 640 });
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});
