const { test, expect } = require('@playwright/test');
const path = require('path');

async function mount(page) {
  await page.setContent('<div class="bsc-chat"><section class="bsc-chat__list"><input data-search><select data-channel><option value="">Canal</option><option value="instagram">Instagram</option></select><div class="bsc-chat__rows" data-rows></div></section></div>');
  for (const file of ['tokens.css', 'inbox.css', 'list.css']) {
    await page.addStyleTag({ path: path.resolve('plugins/bsc-chat/assets/css', file) });
  }
  await page.addScriptTag({ path: path.resolve('plugins/bsc-chat/assets/js/inbox.js') });
  await page.evaluate(() => {
    const root = document.querySelector('.bsc-chat');
    window.items = [
      { id: 'a', display_name: 'Sofía Ríos', channel: 'whatsapp', state: 'waiting', waiting_since: '2026-01-01T10:00:00Z', last_at: '2026-01-01T10:01:00Z', unread: 2, preview: 'Hola' },
      { id: 'b', display_name: 'Nombre muy largo de prueba', channel: 'instagram', state: 'human', owner_id: 9, last_at: '2026-01-01T11:00:00Z', unread: 0 },
      { id: 'c', display_name: 'Privado', channel: 'instagram', state: 'human', owner_id: 12, last_at: '2026-01-01T11:00:00Z', unread: 0 }
    ];
    window.list = new window.BscChat.InboxList({ root, rows: root.querySelector('[data-rows]'), search: root.querySelector('[data-search]'), channel: root.querySelector('[data-channel]'), userId: 9, canTeam: false, openThread: id => { window.opened = id; } });
    window.list.render(window.items, 'a');
  });
}

test('mueve una conversación tomada y conserva selección', async ({ page }) => {
  await mount(page);
  await expect(page.getByRole('button', { name: /Sofía Ríos/ })).toHaveAttribute('aria-current', 'true');
  await page.evaluate(() => { Object.assign(window.items[0], { state: 'human', owner_id: 9 }); window.list.render(window.items, 'a'); });
  await expect(page.getByRole('heading', { name: /Mis chats/ })).toBeVisible();
  await page.getByRole('button', { name: /Sofía Ríos/ }).click();
  expect(await page.evaluate(() => window.opened)).toBe('a');
});

test('filtra, oculta otros propietarios y recupera estados', async ({ page }) => {
  await mount(page);
  await expect(page.getByText('Privado')).toHaveCount(0);
  await page.locator('[data-search]').fill('inexistente');
  await page.getByRole('button', { name: 'Limpiar filtros' }).click();
  await expect(page.locator('[data-search]')).toBeFocused();
  await page.evaluate(() => { window.list.loading(); });
  await expect(page.getByText(/Cargando/)).toBeVisible();
  await page.evaluate(() => { window.list.error(() => { window.retried = true; }); });
  await page.getByRole('button', { name: 'Reintentar' }).click();
  expect(await page.evaluate(() => window.retried)).toBe(true);
  await page.evaluate(() => { window.list.revoke(); });
  await expect(page.getByRole('button', { name: /Sofía Ríos/ })).toHaveCount(0);
});

test('ordena la espera y excluye notas privadas de búsqueda y vista previa', async ({ page }) => {
  await mount(page);
  await page.evaluate(() => {
    window.items.push({ id: 'd', display_name: 'Ana', channel: 'instagram', state: 'waiting', waiting_since: '2025-12-31T10:00:00Z', last_at: '2026-01-01T12:00:00Z', preview: 'Nota reservada', preview_type: 'note' });
    window.list.render(window.items, 'a');
  });
  const rows = page.locator('[data-rows] .bsc-chat__row');
  await expect(rows.first()).toHaveAttribute('data-id', 'd');
  await expect(page.getByText('Nota reservada')).toHaveCount(0);
  await page.locator('[data-search]').fill('reservada');
  await expect(page.getByText('No hay coincidencias.')).toBeVisible();
  await page.getByRole('button', { name: 'Limpiar filtros' }).click();
  await page.locator('[data-channel]').selectOption('instagram');
  await expect(page.getByRole('button', { name: /Sofía Ríos/ })).toHaveCount(0);
  await expect(page.getByRole('button', { name: /Ana,/ })).toBeVisible();
});
