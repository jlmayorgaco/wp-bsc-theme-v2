const { test, expect } = require('@playwright/test');

test('@webkit WhatsApp follows the page context and the same store number without opening a chat', async ({ page, baseURL }) => {
  test.skip(new URL(baseURL).hostname !== 'bsc.local');
  const origin = 'https://bsc.local';
  await page.route('**/*', route => {
    const url = new URL(route.request().url());
    return url.hostname === 'bsc.local' ? route.continue() : route.abort();
  });
  const messages = new Set();
  const phones = new Set();
  for (const path of ['/', '/product/6-5/', '/contact-us/']) {
    const response = await page.goto(origin + path, { waitUntil: 'domcontentloaded' });
    expect(response.status()).toBe(200);
    const button = page.locator('.footer__whatsapp');
    await expect(button).toBeVisible();
    const href = new URL(await button.getAttribute('href'));
    expect(href.origin).toBe('https://api.whatsapp.com');
    const message = href.searchParams.get('text');
    expect(Boolean(message?.trim())).toBe(true);
    messages.add(message);
    phones.add(href.searchParams.get('phone'));
    if (path === '/contact-us/') {
      const support = page.locator('main a[href*="api.whatsapp.com"]').first();
      expect((await support.getAttribute('href')) === href.href).toBe(true);
    }
  }
  expect(phones.size).toBe(1);
  expect(messages.size).toBe(3);
});
