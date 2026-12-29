const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');
const { wpRoot, UUID, id, SOFIA, MINE, DONE, CLOSED, LONG, thread, serve, writes, problems, open, shot, row, panelsNow, visiblePanels, hash } = require('../fixtures/bsc-chat-visual')();

test.skip(!fs.existsSync(path.join(wpRoot, 'wp-admin/css/common.min.css')), 'No se encontró la instalación de WordPress (BSC_WP_ROOT).');

test.describe('Conversaciones en la aplicación de Chat BSC', () => {
  // Ninguna prueba debe dejar errores en la consola.
  test.afterEach(async ({ page }) => {
    expect(problems.get(page) || []).toEqual([]);
  });

  test('el contacto web se comprueba al abrir y desaparece si la visitante lo retira', async ({ context, page }) => {
    const state = await serve(context);
    state.threads.find((item) => item.id === MINE).channel = 'web';
    state.callback = { phone: '+573005550100', verified: false, preference: 'call' };
    await open(page, '#/conversaciones/' + MINE);
    const show = page.getByRole('button', { name: 'Ver solicitud de llamada' });
    await expect(show).toBeVisible();
    await expect(page.locator('body')).not.toContainText(state.callback.phone);
    await show.click();
    await expect(page.locator('body')).toContainText('Número sin verificar');
    await page.getByRole('button', { name: 'Ocultar contacto' }).click();
    state.callback = null;
    await show.click();
    await expect(page.locator('body')).toContainText('La solicitud ya no está disponible');
    await expect(page.locator('body')).not.toContainText('3005550100');
  });

  test('lista agrupada con búsqueda y filtro por canal', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Conversaciones');
    await expect(page.locator('#adminmenuwrap')).toBeVisible();
    for (const label of ['Por revisar', 'Mis chats', 'Equipo', 'Con el bot', 'Resueltas']) await expect(page.locator('.bsc-conv__group-toggle', { hasText: label })).toBeVisible();
    await expect(page.locator('.bsc-conv__group-toggle[data-group="waiting"]')).toContainText('1');
    await expect(page.locator('.bsc-conv__group-toggle[data-group="mine"]')).toContainText('3');
    // Resueltas empieza plegado.
    await expect(row(page, 'Isabel López')).toHaveCount(0);
    await page.locator('.bsc-conv__group-toggle[data-group="resolved"]').click();
    await expect(row(page, 'Isabel López')).toBeVisible();
    await expect(row(page, 'Sofía Ríos')).toContainText('¿Me ayuda una asesora?');
    await expect(row(page, 'Sofía Ríos')).toHaveAttribute('aria-label', /Sofía Ríos, WhatsApp, Por revisar, .*Sin leer/);
    // Búsqueda sin tildes y sin mayúsculas.
    await page.getByPlaceholder('Buscar conversación').fill('SOFIA');
    await expect(page.locator('.bsc-conv__row')).toHaveCount(1);
    // Sin coincidencias: se mantiene el término y se ofrece limpiar.
    await page.getByPlaceholder('Buscar conversación').fill('zzz');
    await expect(page.getByText('No hay coincidencias.')).toBeVisible();
    await expect(page.getByPlaceholder('Buscar conversación')).toHaveValue('zzz');
    await shot(page, info, 'app02-1440-sin-coincidencias');
    await page.getByRole('button', { name: 'Limpiar filtros' }).click();
    await expect(page.getByPlaceholder('Buscar conversación')).toHaveValue('');
    await expect(page.getByPlaceholder('Buscar conversación')).toBeFocused();
    // Canal.
    await page.getByRole('combobox', { name: 'Canal' }).selectOption('instagram');
    await expect(page.locator('.bsc-conv__row')).toHaveCount(1);
    await expect(row(page, 'Mateo García')).toBeVisible();
    // Pocas llamadas de red al abrir: la lista y nada más (control es de la cabecera).
    expect(state.calls.filter((call) => call.endpoint === 'threads').length).toBeGreaterThanOrEqual(1);
    expect(state.calls.every((call) => call.nonce === 'fixture-nonce')).toBe(true);
  });

  test('la bandeja mantiene WordPress, abre el siguiente chat y permite ampliar el hilo', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '', { width: 1366, height: 768 });
    await expect(page.locator('#adminmenuwrap')).toBeVisible();
    await expect(page.locator('#wpadminbar')).toBeVisible();
    await expect(page.locator('#wpbody-content .wrap #bsc-chat-app')).toBeVisible();
    await expect(page.locator('.bsc-conv__detail')).toBeHidden();
    await expect(page.getByRole('combobox', { name: 'Canal' }).locator('option[value="web"]')).toHaveText('Web');
    await page.getByRole('button', { name: 'Ver el siguiente chat' }).click();
    await expect(page.locator('.bsc-conv__thread h2')).toHaveText('Sofía Ríos');
    expect(writes(state, 'take')).toHaveLength(0);
    await row(page, 'Daniela Torres').click();
    const draft = page.getByLabel('Respuesta al cliente');
    await draft.fill('Conservar al plegar la bolsa');
    const thread = page.locator('.bsc-conv__thread');
    const width = (await thread.boundingBox()).width;
    await page.getByRole('button', { name: '← Volver al chat' }).click();
    await expect(page.locator('.bsc-conv__detail')).toBeHidden();
    expect((await thread.boundingBox()).width).toBeGreaterThan(width);
    await page.getByRole('button', { name: 'Bolsa' }).click();
    await expect(page.locator('.bsc-conv__detail')).toBeVisible();
    await expect(draft).toHaveValue('Conservar al plegar la bolsa');
    const menu = page.getByRole('button', { name: 'Acciones de la conversación' });
    await menu.click();
    await page.keyboard.press('Escape');
    await expect(menu).toBeFocused();
    await expect(menu).toHaveAttribute('aria-expanded', 'false');
    await page.getByRole('button', { name: 'Más secciones de Chat BSC' }).click();
    await page.getByRole('link', { name: 'Asistente', exact: true }).click();
    await expect(page).toHaveURL(/#\/asistente\//);
    await expect(page.locator('#adminmenuwrap')).toBeVisible();
    await page.goBack();
    await expect(page.locator('.bsc-conv__thread h2')).toHaveText('Daniela Torres');
    await expect(draft).toHaveValue('Conservar al plegar la bolsa');
  });

  test('con envío incierto cabe el editor dentro del área de wp-admin', async ({ context, page }) => {
    const state = await serve(context);
    for (const [width, height, mode] of [[1366, 768, 'supervised'], [390, 844, 'supervised'], [320, 640, 'simulation'], [390, 570, 'simulation']]) {
      state.mode = mode;
      await open(page, '#/conversaciones/' + MINE, { width, height });
      await expect(page.locator('[data-delivery="uncertain"]')).toBeVisible();
      const send = page.getByRole('button', { name: 'Enviar respuesta' });
      await expect(send).toBeInViewport({ ratio: 1 });
      const box = await send.boundingBox();
      expect(box.height).toBeGreaterThanOrEqual(44);
      expect(box.y + box.height).toBeLessThanOrEqual(height);
      const history = await page.locator('[data-history]').boundingBox();
      if (height >= 768) expect(history.height).toBeGreaterThanOrEqual(height * 0.45);
      expect(await page.evaluate(() => window.scrollY)).toBe(0);
      expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    }
  });

  test('bandeja vacía: solo queda el acceso a resueltas', async ({ context, page }) => {
    await serve(context, { threads: [thread(4, { id: DONE, display_name: 'Isabel López', state: 'resolved' })], messages: { [DONE]: [] } });
    await open(page);
    await expect(page.getByText('No hay conversaciones pendientes.')).toBeVisible();
    await expect(page.locator('.bsc-conv__group-toggle[data-group="resolved"]')).toBeVisible();
    await page.locator('.bsc-conv__group-toggle[data-group="resolved"]').click();
    await expect(row(page, 'Isabel López')).toBeVisible();
  });

  test('abre un hilo sin recargar, con mensajes, autor, hora y estado de entrega', async ({ context, page }, info) => {
    await serve(context);
    await open(page);
    await page.evaluate(() => { window.__marca = 'viva'; });
    await row(page, 'Daniela Torres').click();
    expect(await hash(page)).toBe('#/conversaciones/' + MINE);
    expect(await page.evaluate(() => window.__marca)).toBe('viva');
    await expect(page.locator('.bsc-conv__thread h2')).toHaveText('Daniela Torres');
    await expect(page.locator('.bsc-conv__thread h2')).toBeFocused();
    await expect(page.locator('.bsc-conv__message')).toHaveCount(3);
    await expect(page.locator('.bsc-conv__message--out .bsc-conv__time')).toContainText('Marcela · ');
    await expect(page.locator('.bsc-conv__message--out .bsc-conv__time')).toContainText('Por confirmar · Revisa antes de reenviar');
    await expect(page.locator('.bsc-conv__day').first()).toHaveText('Hoy');
    // Entrega incierta: aviso y ninguna reenvío automático.
    await expect(page.locator('[data-state="uncertain"]')).toContainText('no se vuelve a enviar solo');
    // Bolsa a la derecha con la compra.
    await expect(page.locator('.bsc-conv__detail')).toContainText('Centella Light Cleansing Oil');
    await expect(page.locator('.bsc-conv__detail')).toContainText('$169.800');
    // Se marca como leído lo que se ve al final.
    await expect(row(page, 'Daniela Torres')).toHaveAttribute('aria-current', 'true');
    await shot(page, info, 'app02-1440-hilo');
    // Enlace directo.
    await open(page, '#/conversaciones/' + MINE);
    await expect(page.locator('.bsc-conv__thread h2')).toHaveText('Daniela Torres');
    // Hilo inexistente.
    await open(page, '#/conversaciones/' + id(99));
    await expect(page.locator('[data-state="gone"]')).toContainText('ya no está disponible');
    await page.getByRole('button', { name: 'Volver a la lista' }).click();
    expect(await hash(page)).toBe('#/conversaciones');
  });

  test('responde con clave de idempotencia y reutiliza la clave si la respuesta se perdió', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    const box = page.getByLabel('Respuesta al cliente');
    await box.fill('Ya te confirmo el envío.');
    state.lose = 'messages';
    await page.getByRole('button', { name: 'Enviar respuesta' }).click();
    await expect(page.getByText('No se confirmó el envío. Tu texto sigue aquí')).toBeVisible();
    await expect(box).toHaveValue('Ya te confirmo el envío.');
    await page.getByRole('button', { name: 'Enviar respuesta' }).click();
    await expect(page.locator('.bsc-conv__message', { hasText: 'Ya te confirmo el envío.' })).toHaveCount(1);
    await expect(box).toHaveValue('');
    const sent = writes(state, 'messages');
    expect(sent).toHaveLength(2);
    expect(sent[0].key).toMatch(UUID);
    expect(sent[1].key).toBe(sent[0].key);
    expect(sent[1].body).toEqual(sent[0].body);
    expect(sent[0].body).toEqual({ version: 1, text: 'Ya te confirmo el envío.' });
    expect(state.effects).toBe(1);
    // Otro texto, otra clave.
    await box.fill('Segundo mensaje');
    await box.press('Control+Enter');
    await expect(page.locator('.bsc-conv__message', { hasText: 'Segundo mensaje' })).toHaveCount(1);
    expect(writes(state, 'messages')[2].key).not.toBe(sent[0].key);
    expect(writes(state, 'messages')[2].body.version).toBeGreaterThan(1);
  });

  test('nota privada: otro fondo, otro botón, otra ruta; el borrador queda separado por modo', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    const reply = page.getByLabel('Respuesta al cliente');
    await reply.fill('borrador de respuesta');
    await page.getByRole('button', { name: 'Nota privada', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Guardar nota privada' })).toBeVisible();
    const note = page.getByLabel('Nota privada', { exact: true });
    await expect(note).toHaveValue('');
    const background = await page.locator('.bsc-conv__form').evaluate((node) => getComputedStyle(node).backgroundColor);
    expect(background).not.toBe('rgba(0, 0, 0, 0)');
    expect(background).not.toBe('rgb(255, 255, 255)');
    await note.fill('La clienta pidió envío a Cali');
    await shot(page, info, 'app02-1440-nota');
    await page.getByRole('button', { name: 'Guardar nota privada' }).click();
    await expect(note).toHaveValue('');
    expect(writes(state, 'notes')).toHaveLength(1);
    expect(writes(state, 'notes')[0].body).toMatchObject({ text: 'La clienta pidió envío a Cali' });
    // La nota no entra en el historial del cliente.
    await expect(page.locator('.bsc-conv__message', { hasText: 'Cali' })).toHaveCount(0);
    await page.getByRole('button', { name: 'Respuesta', exact: true }).click();
    await expect(page.getByLabel('Respuesta al cliente')).toHaveValue('borrador de respuesta');
    // El borrador sobrevive a cambiar de chat.
    await row(page, 'Andrea Luna').click();
    await row(page, 'Daniela Torres').click();
    await expect(page.getByLabel('Respuesta al cliente')).toHaveValue('borrador de respuesta');
  });

  test('tomar el chat, devolver al bot, transferir y resolver', async ({ context, page }) => {
    const state = await serve(context);
    await open(page);
    await row(page, 'Sofía Ríos').click();
    await expect(page.locator('.bsc-conv__reason')).toContainText('Pidió una asesora');
    await expect(page.locator('.bsc-conv__reason')).toContainText('Esperando hace 12 min');
    await page.getByRole('button', { name: 'Tomar chat' }).click();
    await expect(page.getByLabel('Respuesta al cliente')).toBeVisible();
    expect(writes(state, 'take')).toHaveLength(1);
    expect(writes(state, 'take')[0].body).toEqual({ version: 1 });
    expect(writes(state, 'take')[0].key).toMatch(UUID);
    await expect(page.locator('.bsc-conv__group-toggle[data-group="mine"]')).toContainText('4');
    // Transferir.
    await page.getByRole('button', { name: 'Acciones de la conversación' }).click();
    await page.locator('[data-action="assign"]').click();
    await page.getByLabel('Asesora responsable').selectOption('6');
    await page.getByRole('button', { name: 'Confirmar traspaso' }).click();
    await expect(page.getByText(/Atiende Camila Asesora/)).toBeVisible();
    expect(writes(state, 'assign')[0].body).toMatchObject({ assignee_id: 6 });
    // Devolver al bot desde un chat propio.
    await row(page, 'Daniela Torres').click();
    await page.getByRole('button', { name: 'Acciones de la conversación' }).click();
    await page.locator('[data-action="resume"]').click();
    await expect(page.getByText('¿Devolver la conversación al bot?')).toBeVisible();
    await page.getByRole('button', { name: 'Cancelar' }).click();
    await expect(page.getByText('¿Devolver la conversación al bot?')).toHaveCount(0);
    await page.getByRole('button', { name: 'Acciones de la conversación' }).click();
    await page.locator('[data-action="resume"]').click();
    await page.getByRole('button', { name: 'Confirmar', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Tomar chat' })).toBeVisible();
    expect(writes(state, 'resume')).toHaveLength(1);
    // Resolver.
    await row(page, 'María José Gil').click();
    await page.getByRole('button', { name: 'Acciones de la conversación' }).click();
    await page.locator('[data-action="resolve"]').click();
    await page.getByRole('button', { name: 'Confirmar', exact: true }).click();
    await expect(page.getByText('Conversación resuelta')).toBeVisible();
    expect(writes(state, 'resolve')).toHaveLength(1);
  });

  test('dos asesoras toman el hilo: gana la primera, el envío se cierra y el borrador se conserva', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + SOFIA);
    await page.getByRole('button', { name: 'Tomar chat' }).waitFor();
    state.steal(SOFIA);
    await page.getByRole('button', { name: 'Tomar chat' }).click();
    await expect(page.locator('[data-state="taken"]')).toContainText('Atiende Camila Asesora');
    await expect(page.getByText('Otra asesora tomó este chat primero')).toBeVisible();
    await expect(page.getByLabel('Respuesta al cliente')).toHaveCount(0);
    await expect(page.locator('.bsc-conv__thread h2')).toBeVisible();
    await shot(page, info, 'app02-1440-dos-asesoras');
    // Con el envío cerrado, otra asesora puede ser ajena sin que esto cambie el historial.
    await expect(page.locator('.bsc-conv__message')).toHaveCount(3);
  });

  test('fuera de ventana: bloquea el texto libre, explica el motivo y deja la nota privada', async ({ context, page }, info) => {
    await serve(context);
    await open(page, '#/conversaciones/' + CLOSED);
    await expect(page.locator('[data-state="window-closed"]')).toContainText('La ventana de respuesta de 24 horas está cerrada');
    await expect(page.getByLabel('Respuesta al cliente')).toHaveCount(0);
    await shot(page, info, 'app02-1440-fuera-de-ventana');
    await page.getByRole('button', { name: 'Dejar una nota privada' }).click();
    await expect(page.getByLabel('Nota privada', { exact: true })).toBeVisible();
  });

  test('sin red: avisa, conserva el borrador y reintenta sin duplicar', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await page.getByLabel('Respuesta al cliente').fill('Mensaje con la red caída');
    state.down = true;
    await page.evaluate(() => { Object.defineProperty(window.navigator, 'onLine', { configurable: true, get: () => false }); window.dispatchEvent(new Event('offline')); });
    await expect(page.locator('[data-banner="offline"]')).toBeVisible();
    await page.getByRole('button', { name: 'Enviar respuesta' }).click();
    await expect(page.getByText('Sin conexión. Tu texto sigue aquí; reintenta con el mismo botón sin duplicar.')).toBeVisible();
    await expect(page.getByLabel('Respuesta al cliente')).toHaveValue('Mensaje con la red caída');
    await shot(page, info, 'app02-1440-sin-red');
    state.down = false;
    await page.evaluate(() => { Object.defineProperty(window.navigator, 'onLine', { configurable: true, get: () => true }); window.dispatchEvent(new Event('online')); });
    await page.getByRole('button', { name: 'Enviar respuesta' }).click();
    await expect(page.locator('.bsc-conv__message', { hasText: 'Mensaje con la red caída' })).toHaveCount(1);
    expect(state.effects).toBe(1);
  });

  test('tiempo real: mensaje nuevo y cambio de asignación en 3 s o menos, sin recargar y sin mover la lectura', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + LONG);
    await page.evaluate(() => { window.__marca = 'viva'; });
    await expect(page.locator('.bsc-conv__message')).toHaveCount(50);
    // La persona lee más arriba.
    const history = page.locator('[data-history]');
    await history.evaluate((node) => { node.scrollTop = 40; });
    const before = await history.evaluate((node) => node.scrollTop);
    state.say(LONG, 'customer', 'Mensaje nuevo en vivo');
    const started = Date.now();
    await expect(page.getByRole('button', { name: /Saltar al último/ })).toBeVisible({ timeout: 3000 });
    expect(Date.now() - started).toBeLessThanOrEqual(3200);
    expect(await history.evaluate((node) => node.scrollTop)).toBe(before);
    expect(await page.evaluate(() => window.__marca)).toBe('viva');
    await shot(page, info, 'app02-1440-mensaje-nuevo');
    await page.getByRole('button', { name: /Saltar al último/ }).click();
    await expect(page.locator('.bsc-conv__message', { hasText: 'Mensaje nuevo en vivo' })).toBeInViewport();
    await expect(page.getByRole('button', { name: /Saltar al último/ })).toHaveCount(0);
    // Pegada al final, la vista sigue el último mensaje.
    state.say(LONG, 'customer', 'Otro más');
    await expect(page.locator('.bsc-conv__message', { hasText: 'Otro más' })).toBeInViewport({ timeout: 3500 });
    // Cambio de asignación en la lista.
    await expect(page.locator('.bsc-conv__group-toggle[data-group="waiting"]')).toContainText('1');
    state.steal(SOFIA);
    await expect(page.locator('.bsc-conv__group-toggle[data-group="waiting"]')).toHaveCount(0, { timeout: 3500 });
    await expect(page.locator('.bsc-conv__group-toggle[data-group="team"]')).toContainText('2');
    // Hilo abierto cuya asignación cambia: se anuncia y se cierra el envío.
    state.steal(LONG);
    await expect(page.locator('[data-state="taken"]')).toBeVisible({ timeout: 3500 });
    await expect(page.locator('[data-conv-status]')).toContainText('La conversación cambió');
    expect(await page.evaluate(() => window.__marca)).toBe('viva');
  });

  test('cambio de precio y falta de stock en la bolsa: marca la línea y pide confirmar el total', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await expect(page.locator('.bsc-conv__detail')).toContainText('$169.800');
    await expect(page.locator('[data-state="price-changed"]')).toHaveCount(0);
    const cart = state.carts[MINE];
    cart.lines[0].product.unit_cents = 10990000;
    cart.lines[0].total_cents = 10990000;
    cart.lines[1].product.available = false;
    cart.subtotal_cents = 17980000;
    cart.version = 2;
    state.say(MINE, 'customer', '¿Sigue el mismo precio?');
    await expect(page.locator('[data-state="price-changed"]')).toBeVisible({ timeout: 4000 });
    await expect(page.locator('[data-line="11:"]')).toContainText('Cambió el precio');
    await expect(page.locator('[data-line="11:"]')).toContainText('antes $99.900');
    await expect(page.locator('[data-line="12:"]')).toContainText('Sin stock');
    await shot(page, info, 'app02-1440-cambio-de-precio');
    await page.getByRole('button', { name: 'Confirmar nuevo total' }).click();
    await expect(page.locator('[data-state="price-changed"]')).toHaveCount(0);
    await expect(page.locator('.bsc-conv__detail')).toContainText('$179.800');
  });

  test('un 403 al leer la bolsa es de ese chat: no retira el permiso de toda la vista', async ({ context, page }) => {
    const state = await serve(context, { status: { ['threads/' + MINE + '/cart']: 403 } });
    state.threads.find((item) => item.id === SOFIA).reason = 'action_or_classification_unavailable';
    await open(page, '#/conversaciones/' + MINE);
    await expect(page.locator('[data-state="cart-forbidden"]')).toContainText('No puedes ver la bolsa de este chat');
    await expect(page.getByLabel('Respuesta al cliente')).toBeVisible();
    await expect(row(page, 'Sofía Ríos')).toBeVisible();
    // Un código del servidor no se muestra tal cual.
    await row(page, 'Sofía Ríos').click();
    await expect(page.locator('.bsc-conv__reason')).toContainText('Necesita atención de una asesora');
    await expect(page.locator('.bsc-conv__reason')).not.toContainText('action_or_classification_unavailable');
  });

  test('Atrás y Adelante recorren lista → chat → bolsa sin recargar', async ({ context, page }) => {
    await serve(context);
    await open(page, '#/conversaciones', { width: 390, height: 844 });
    await page.evaluate(() => { window.__marca = 'viva'; });
    await visiblePanels(page, ['.bsc-conv__list']);
    await row(page, 'Daniela Torres').click();
    await visiblePanels(page, ['.bsc-conv__thread']);
    await page.getByRole('button', { name: 'Bolsa' }).click();
    expect(await hash(page)).toBe('#/conversaciones/' + MINE + '/carrito');
    await visiblePanels(page, ['.bsc-conv__detail']);
    // Atrás del navegador y Atrás de la aplicación suben un nivel.
    await page.goBack();
    expect(await hash(page)).toBe('#/conversaciones/' + MINE);
    await visiblePanels(page, ['.bsc-conv__thread']);
    await page.goForward();
    await visiblePanels(page, ['.bsc-conv__detail']);
    await page.getByRole('button', { name: '← Volver al chat' }).click();
    expect(await hash(page)).toBe('#/conversaciones/' + MINE);
    await page.getByRole('button', { name: '← Volver', exact: true }).click();
    expect(await hash(page)).toBe('#/conversaciones');
    await visiblePanels(page, ['.bsc-conv__list']);
    await expect(row(page, 'Daniela Torres')).toBeFocused();
    expect(await page.evaluate(() => window.__marca)).toBe('viva');
    // Abrir en otra pestaña directamente en el chat y volver con Atrás de la aplicación (sin historial previo).
    await open(page, '#/conversaciones/' + MINE, { width: 390, height: 844 });
    await page.getByRole('button', { name: '← Volver', exact: true }).click();
    expect(await hash(page)).toBe('#/conversaciones');
  });

  test('distribución según el ancho del contenedor, con el lateral expandido y plegado', async ({ context, page }, info) => {
    const state = await serve(context);
    const cases = [
      [1440, false, 3], [1440, true, 3], [1120, false, 2], [1120, true, 2], [1400, false, 3], [1100, false, 2], [760, false, 1], [390, false, 1],
    ];
    for (const [width, folded, panels] of cases) {
      state.folded = folded;
      await open(page, '#/conversaciones/' + MINE, { width, height: width < 800 ? 844 : 900 });
      await expect(page.locator('.bsc-conv__message').first()).toBeVisible();
      const seen = await panelsNow(page);
      expect(seen.length, `${width}px${folded ? ' plegado' : ''}: ${seen.join(', ')}`).toBe(panels);
      const over = await page.evaluate(() => [document.documentElement.scrollWidth, document.documentElement.clientWidth]);
      expect(over[0], `desborda a ${width}px`).toBeLessThanOrEqual(over[1]);
      if (!folded) await shot(page, info, `app02-${width}-hilo`);
      else await shot(page, info, `app02-${width}-hilo-plegado`);
    }
    // Capturas de la lista y de la bolsa en móvil.
    await open(page, '#/conversaciones', { width: 390, height: 844 });
    await expect(page.locator('.bsc-conv__row').first()).toBeVisible();
    await shot(page, info, 'app02-390-lista');
    await open(page, '#/conversaciones/' + MINE + '/carrito', { width: 390, height: 844 });
    await expect(page.locator('.bsc-conv__detail')).toContainText('Centella');
    await shot(page, info, 'app02-390-carrito');
    await open(page, '#/conversaciones/' + MINE + '/carrito', { width: 760, height: 900 });
    await shot(page, info, 'app02-760-carrito');
  });

  test('el foco del h1 al navegar con ratón no dibuja recuadro (con teclado sí) y la lista no roba el foco entre chats', async ({ context, page }) => {
    await serve(context);
    await open(page, '#/inicio', undefined, '#bsc-chat-app h1');
    await page.getByRole('link', { name: 'Conversaciones', exact: true }).first().click();
    const h1 = page.getByRole('heading', { level: 1 });
    await expect(h1).toHaveText('Conversaciones');
    await expect(h1).toBeFocused();
    const style = await h1.evaluate((node) => { const s = getComputedStyle(node); return { width: s.outlineWidth, style: s.outlineStyle, shadow: s.boxShadow }; });
    // UX01: el foco que se mueve solo no dibuja recuadro; el lector de pantalla lo sigue recibiendo.
    expect(style.style).toBe('none');
    expect(style.shadow).toBe('none');
    // Con teclado (Enter sobre el enlace) el foco visible se conserva.
    await page.getByRole('link', { name: 'Inicio', exact: true }).first().focus();
    await page.keyboard.press('Enter');
    await expect(h1).toHaveText('Centro de control');
    await expect(h1).toBeFocused();
    expect(await h1.evaluate((node) => getComputedStyle(node).outlineStyle)).toBe('solid');
    await page.getByRole('link', { name: 'Conversaciones', exact: true }).first().click();
    await expect(h1).toHaveText('Conversaciones');
    await row(page, 'Daniela Torres').click();
    await expect(page.locator('.bsc-conv__thread h2')).toBeFocused();
    await row(page, 'Camila Vélez').click();
    await expect(page.locator('.bsc-conv__thread h2')).toBeFocused();
  });

  test('permisos: sin responder no hay editor; sin vender no hay bolsa; sin notas no hay nota', async ({ context, page }) => {
    const state = await serve(context, { caps: ['bsc_chat_read'] });
    await open(page, '#/conversaciones/' + MINE);
    await expect(page.locator('[data-state="taken"]')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Tomar chat' })).toHaveCount(0);
    await expect(page.getByLabel('Respuesta al cliente')).toHaveCount(0);
    await expect(page.locator('.bsc-conv__detail')).toContainText('Sin acceso al detalle de venta');
    expect(state.calls.filter((call) => call.endpoint.endsWith('/cart'))).toHaveLength(0);
    await open(page, '#/conversaciones/' + SOFIA);
    await expect(page.getByRole('button', { name: 'Tomar chat' })).toHaveCount(0);
    state.caps = ['bsc_chat_read', 'bsc_chat_reply'];
    await open(page, '#/conversaciones/' + MINE);
    await expect(page.getByLabel('Respuesta al cliente')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Nota privada' })).toHaveCount(0);
    await expect(page.locator('[data-action="assign"]')).toHaveCount(0);
    // Un permiso retirado a mitad de camino cierra la vista con el motivo.
    state.caps = ['bsc_chat_read'];
    await page.getByLabel('Respuesta al cliente').fill('texto');
    await page.getByRole('button', { name: 'Enviar respuesta' }).click();
    await expect(page.getByText('Tu permiso de Chat BSC fue retirado.')).toBeVisible();
  });

  test('sesión vencida y fallo del servidor en la lista', async ({ context, page }) => {
    const state = await serve(context, { status: { threads: 500 } });
    await open(page);
    await expect(page.getByText('No se pudieron cargar las conversaciones.')).toBeVisible();
    state.status = {};
    await page.getByRole('button', { name: 'Reintentar' }).click();
    await expect(page.locator('.bsc-conv__row').first()).toBeVisible();
    state.status = { threads: 401 };
    await row(page, 'Daniela Torres').click();
    await page.getByLabel('Respuesta al cliente').fill('texto');
    await expect(page.getByText('Sesión vencida')).toBeVisible({ timeout: 4000 });
    await expect(page.getByLabel('Respuesta al cliente')).toHaveValue('texto');
  });

  test('modo simulado: «Abrir demostración» abre datos ficticios y nada sale de la página', async ({ context, page }, info) => {
    const state = await serve(context, { mode: 'simulation' });
    await open(page);
    await expect(page.locator('[data-demo-bar]')).toContainText('Modo simulado · Sin conexión a canales externos');
    const before = state.calls.length;
    await page.getByRole('button', { name: 'Abrir demostración' }).click();
    await expect(page.locator('[data-demo-bar]')).toContainText('Simulación · Los mensajes no se envían');
    await expect(row(page, 'Sofía Ríos')).toBeVisible();
    await expect(row(page, 'Sofía Ríos')).toContainText('¿Me ayuda una asesora?');
    await row(page, 'Sofía Ríos').click();
    await page.getByRole('button', { name: 'Tomar chat' }).click();
    await page.getByLabel('Respuesta al cliente').fill('Hola desde la demostración');
    await page.getByRole('button', { name: 'Enviar respuesta' }).click();
    await expect(page.locator('.bsc-conv__message', { hasText: 'Hola desde la demostración' })).toHaveCount(1);
    await shot(page, info, 'app02-1440-demostracion');
    // Ninguna escritura llegó al servidor.
    expect(state.calls.slice(before).filter((call) => call.method !== 'GET' || call.endpoint.startsWith('threads/' + 'demo'))).toHaveLength(0);
    expect(state.calls.filter((call) => call.method === 'POST')).toHaveLength(0);
  });
});
