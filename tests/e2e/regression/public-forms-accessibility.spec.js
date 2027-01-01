// #316 / #328: foco visible, errores anunciados y zoom en los formularios públicos.
// Las respuestas del servidor se simulan: no se guarda nada ni se envía correo.
const { expect, test } = require('@playwright/test');
const { expectsStorefront, routes } = require('../helpers/env');
const { gotoAndStabilize } = require('../helpers/ui');

async function mockAjax(page, action, body) {
  await page.route('**/wp-admin/admin-ajax.php*', async (route) => {
    if ((route.request().postData() || '').includes(`action=${action}`)) {
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(body) });
      return;
    }
    await route.continue();
  });
}

const outline = (locator) => locator.evaluate((el) => getComputedStyle(el).outlineStyle);

test.describe('BSC public forms accessibility', () => {
  test.beforeEach(() => {
    test.skip(!expectsStorefront(), 'Storefront mode is required');
  });

  test('contact: keyboard focus is visible and a server error marks its field', async ({ page }) => {
    await mockAjax(page, 'bsc_contact_form_submit', {
      success: false,
      data: { message: 'Correo no válido QA', field: 'email' },
    });
    await gotoAndStabilize(page, routes.contact);

    await page.locator('#bsc-contact-name').focus();
    await page.keyboard.press('Tab');
    const email = page.locator('#bsc-contact-email');
    await expect(email).toBeFocused();
    expect(await outline(email)).toBe('solid');

    await page.locator('#bsc-contact-submit').focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('#bsc-contact-notice[role="alert"]')).toContainText('Correo no válido QA');
    await expect(email).toHaveAttribute('aria-invalid', 'true');
    await expect(email).toHaveAttribute('aria-describedby', 'bsc-contact-notice');
    await expect(email).toBeFocused();

    const ratio = await page
      .locator('.bsc__contact-hero__mark')
      .evaluate((img) => img.getBoundingClientRect().width / img.getBoundingClientRect().height);
    expect(ratio).toBeCloseTo(370 / 232, 1);
  });

  test('newsletter: error is announced and success receives focus', async ({ page }) => {
    await mockAjax(page, 'bsc_newsletter_subscribe', { success: true, data: { message: 'Alta QA' } });
    await gotoAndStabilize(page, routes.home);

    const email = page.locator('#bsc-newsletter-email');
    await email.fill('correo@invalido');
    await email.press('Enter');
    await expect(page.locator('#bsc-newsletter-error[role="alert"]')).toBeVisible();
    await expect(email).toHaveAttribute('aria-invalid', 'true');

    await email.fill('qa.a11y@bsc.local');
    await email.press('Enter');
    await expect(page.locator('#bsc-newsletter-success-msg')).toBeFocused();
  });

  test('creators: the failing link is marked', async ({ page }) => {
    await gotoAndStabilize(page, routes.bubbleCreators);
    await page.locator('#bc-name').fill('QA');
    await page.locator('#bc-email').fill('qa.a11y@bsc.local');
    await page.locator('#bc-instagram').fill('https://example.com/qa');
    await page.locator('#bc-tiktok').fill('https://www.tiktok.com/@qa');
    await page.locator('#bc-message').fill('Mensaje sintético.');
    await page.locator('#bc-form-submit').click();

    await expect(page.locator('#bc-instagram')).toHaveAttribute('aria-invalid', 'true');
    await expect(page.locator('#bc-instagram')).toBeFocused();
  });

  const generalErrors = [
    {
      name: 'a server error without a field',
      message: 'Servicio ocupado QA',
      respond: (route) =>
        route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify({ success: false, data: { message: 'Servicio ocupado QA' } }),
        }),
    },
    {
      name: 'a failed request',
      message: 'Error de conexión',
      respond: (route) => route.abort('failed'),
    },
  ];
  for (const { name, message, respond } of generalErrors) {
    test(`creators: ${name} is announced`, async ({ page }) => {
      await page.route('**/wp-admin/admin-ajax.php*', async (route) => {
        if ((route.request().postData() || '').includes('action=bsc_creator_apply')) {
          await respond(route);
          return;
        }
        await route.continue();
      });
      await gotoAndStabilize(page, routes.bubbleCreators);
      await page.locator('#bc-name').fill('QA');
      await page.locator('#bc-email').fill('qa.a11y@bsc.local');
      await page.locator('#bc-instagram').fill('https://www.instagram.com/qa/');
      await page.locator('#bc-tiktok').fill('https://www.tiktok.com/@qa');
      await page.locator('#bc-message').fill('Mensaje sintético.');
      await page.locator('#bc-form-submit').click();

      const alert = page.locator('#bc-form-error[role="alert"]');
      await expect(alert).toBeVisible();
      await expect(alert).toContainText(message);
    });
  }

  // 200 % sobre 1280 px equivale a un ancho de 640 px CSS.
  for (const name of ['home', 'contact', 'bubbleCreators']) {
    test(`${name} does not scroll sideways at 200% zoom`, async ({ page }) => {
      await page.setViewportSize({ width: 640, height: 400 });
      await gotoAndStabilize(page, routes[name]);
      const overflow = await page.evaluate(
        () => document.documentElement.scrollWidth - document.documentElement.clientWidth
      );
      expect(overflow).toBeLessThanOrEqual(1);
    });
  }
});
