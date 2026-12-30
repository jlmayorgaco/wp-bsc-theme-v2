const { expect, test } = require('@playwright/test');
const { fixture } = require('../helpers/env');
const { openWpAdminPage, openWpAdminPopup } = require('../helpers/ui');

async function openAdminOrdersPage(page, testInfo) {
  const adminFixture =
    fixture?.adminVariants?.[testInfo.project.name] || fixture?.admin || null;

  test.skip(
    !adminFixture?.username || !adminFixture?.password,
    'The admin fixture is required for admin smoke coverage.'
  );

  await openWpAdminPage(
    page,
    adminFixture,
    '/wp-admin/admin.php?page=bsc-orders',
    async (currentPage) => {
      await expect(currentPage.locator('.wrap.bsc-admin-orders h1').first()).toContainText(
        'Pedidos BSC'
      );
    }
  );
}

test.describe('BSC admin orders smoke', () => {
  test('orders page loads and bulk actions require a selection', async ({ page }, testInfo) => {
    await openAdminOrdersPage(page, testInfo);

    const bulkWarning = page.locator('#bsc-bulk-msg').first();

    await expect(bulkWarning).toBeHidden();

    await page.locator('#bsc-packing-btn').click();
    await expect(bulkWarning).toBeVisible();

    await bulkWarning.waitFor({ state: 'hidden', timeout: 5000 });

    await expect(page.locator('#bsc-bulk-status')).toContainText('En preparación');
    await expect(page.locator('#bsc-bulk-status')).toContainText('Enviado');

    const firstCheckbox = page.locator('input[name="order_ids[]"]').first();

    if ((await firstCheckbox.count()) > 0) {
      await firstCheckbox.check();
      await page.locator('#bsc-bulk-status-btn').click();
      await expect(bulkWarning).toContainText('Selecciona el estado');
      await expect(bulkWarning).toBeVisible();
    }
  });

  test('packing view opens in a new tab for a selected order', async ({ page }, testInfo) => {
    test.skip(
      testInfo.project.name === 'mobile',
      'Popup-based WP admin order actions are covered on tablet/desktop only.'
    );

    await openAdminOrdersPage(page, testInfo);

    const firstCheckbox = page.locator('input[name="order_ids[]"]').first();
    await expect(firstCheckbox).toBeVisible();
    await firstCheckbox.check();
    await page.locator('#bsc-orders-form').evaluate((form) => form.setAttribute('target', '_blank'));

    const popup = await openWpAdminPopup(
      page,
      '#bsc-packing-btn',
      async (currentPopup) => {
        await expect(currentPopup.locator('body.bsc-packing-view').first()).toBeVisible();
        await expect(currentPopup.locator('.bsc-packing-view__order-card').first()).toBeVisible();
        await expect(currentPopup.locator('.bsc-packing-source-label').first()).toBeVisible();
        await expect(currentPopup.locator('.bsc-packing-confirm')).toHaveCount(0);
        await expect(currentPopup.locator('.bsc-packing-source')).toHaveCount(0);
      }
    );

    await popup.close();
    await page.locator('#bsc-orders-form').evaluate((form) => form.removeAttribute('target'));
  });

  test('order labels view opens in a new tab for a selected order', async ({ page }, testInfo) => {
    test.skip(
      testInfo.project.name === 'mobile',
      'Popup-based WP admin order actions are covered on tablet/desktop only.'
    );

    await openAdminOrdersPage(page, testInfo);

    const firstCheckbox = page.locator('input[name="order_ids[]"]').first();
    await expect(firstCheckbox).toBeVisible();
    await firstCheckbox.check();
    await page.locator('#bsc-orders-form').evaluate((form) => form.setAttribute('target', '_blank'));

    const popup = await openWpAdminPopup(
      page,
      '#bsc-labels-btn',
      async (currentPopup) => {
        await expect(currentPopup.locator('body.bsc-order-label-print').first()).toBeVisible();
        await expect(currentPopup.locator('.bsc-labels-toolbar').first()).toBeVisible();
        const label = currentPopup.locator('.bsc-print-label');
        await expect(label).toHaveCount(1);
        await expect(label.locator('svg image')).toBeVisible();
        await expect(label).toContainText('Contiene: Cosméticos');
        await expect(label).toContainText('COSMETICOS, DELICADO! NO PONER PESO ENCIMA');
        await expect(label.locator('text').first()).toHaveText(/^\/ \d{4}$/);
      }
    );

    await expect(popup.locator('#bsc-label-width-mm')).toHaveValue('100');
    await expect(popup.locator('#bsc-label-height-mm')).toHaveValue('153');
    await popup.locator('#bsc-label-height-mm').fill('150');
    await popup.locator('#bsc-label-height-mm').blur();
    await expect(popup.locator('#bsc-label-pdf-height')).toHaveValue('150');
    await popup.locator('[data-bsc-label-action="reset-size"]').click();
    await expect(popup.locator('#bsc-label-pdf-height')).toHaveValue('153');

    const responsePromise = popup.context().waitForEvent('response', (response) =>
      response.url().endsWith('/wp-admin/admin-post.php') && response.request().method() === 'POST'
    );
    await popup.locator('[data-bsc-label-action="download-pdf"]').click();
    const response = await responsePromise;
    expect(response.status()).toBe(200);
    expect(response.headers()['content-type']).toContain('application/pdf');

    await popup.close();
    await page.locator('#bsc-orders-form').evaluate((form) => form.removeAttribute('target'));
  });
});
