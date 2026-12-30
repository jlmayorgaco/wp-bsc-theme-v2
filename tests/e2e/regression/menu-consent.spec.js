const { test, expect } = require('@playwright/test');

const origin = 'https://bsc.local';
const choices = ['bsc_analytics_consent', 'bsc_meta_consent'];

for (const preference of ['pending', 'granted', 'denied']) {
  test('@webkit menu and cookie preferences remain reachable with ' + preference, async ({ page, context, baseURL }) => {
    test.skip(new URL(baseURL).hostname !== 'bsc.local' || page.viewportSize().width > 768);
    await context.route('**/*', route => {
      const url = new URL(route.request().url());
      return url.hostname === 'bsc.local' ? route.continue() : route.abort();
    });
    if (preference !== 'pending') {
      await context.addCookies(choices.map(name => ({ name, value: preference, url: origin })));
    }
    await page.goto(origin, { waitUntil: 'domcontentloaded' });
    const toggle = page.locator('#mobileMenuToggle');
    const menu = page.locator('#mobileSidebar');
    const panel = page.locator('[data-bsc-cookie-panel]');
    const prefs = page.locator('[data-bsc-cookie-open]');
    await expect(prefs).toBeVisible();
    await expect(panel).toBeVisible({ visible: preference === 'pending' });
    await toggle.tap();
    await expect(menu).toHaveAttribute('aria-hidden', 'false');
    await expect(panel).toBeHidden();
    const group = menu.locator('details.mobile-nav--catalog').filter({ hasText: 'SKIN CARE' }).first();
    await group.locator('summary').tap();
    const links = group.locator('.mobile-nav__item-link');
    expect(await links.count()).toBeGreaterThan(2);
    for (const link of [links.first(), links.nth(Math.floor(await links.count() / 2)), links.last()]) {
      await link.scrollIntoViewIfNeeded();
      await link.tap({ trial: true });
    }
    await page.keyboard.press('Escape');
    await expect(toggle).toBeFocused();
    await expect(menu).toHaveAttribute('aria-hidden', 'true');
    await expect(panel).toBeVisible({ visible: preference === 'pending' });
    const cookies = (await context.cookies(origin)).filter(cookie => choices.includes(cookie.name));
    expect(cookies.map(cookie => cookie.value)).toEqual(preference === 'pending' ? [] : [preference, preference]);
    await page.keyboard.press('Enter');
    await expect(panel).toBeHidden();
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
    await toggle.tap();
    await expect(toggle).toBeFocused();
    if (preference === 'pending') await panel.locator('[data-bsc-cookie-close]').tap();
    await prefs.tap();
    await expect(panel).toBeVisible();
    await panel.locator('[data-bsc-cookie-close]').tap();
    await expect(prefs).toBeFocused();
  });
}
