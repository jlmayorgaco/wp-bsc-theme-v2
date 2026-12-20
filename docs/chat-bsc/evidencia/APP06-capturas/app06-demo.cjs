// APP06: la bolsa y el enlace de pago de Conversaciones, de punta a punta en https://bsc.local (simulación, sin pagar).
// 1) La clienta pregunta, pide comprar y aprueba la cotización en el widget (sesión de navegador que sigue abierta).
// 2) La asesora abre ese chat en admin.php?page=bsc-chat#/conversaciones, lo toma, edita la bolsa, prepara y envía el enlace.
// 3) La clienta recibe el enlace en el mismo widget. 4) Capturas móviles de la bolsa y de la confirmación.
// Uso: NODE_PATH=<tema>/node_modules node app06-demo.cjs <cookie.txt de la administradora> <carpeta de capturas> [producto]
const { chromium } = require('@playwright/test');
const fs = require('fs');
const [cookieFile, out] = process.argv.slice(2);
const product = process.argv[4] || 'super cica toner';
const log = [];
const note = (m) => { log.push(m); console.log(m); };
const APP = 'https://bsc.local/wp-admin/admin.php?page=bsc-chat#/conversaciones/';
const detail = (page) => page.locator('.bsc-conv__detail');
const bubbles = (page) => page.locator('.bsc-web__bubble').allInnerTexts();
async function waitFor(page, test, ms, label) {
  const end = Date.now() + ms;
  while (Date.now() < end) {
    const hit = (await bubbles(page)).find(test);
    if (hit) return hit;
    await page.waitForTimeout(1000);
  }
  throw new Error('Sin respuesta: ' + label + ' | ' + JSON.stringify(await bubbles(page)));
}
async function say(page, text) {
  await page.getByLabel('Escribe tu mensaje').fill(text);
  await page.getByRole('button', { name: 'Enviar' }).click();
  note('clienta: ' + text);
}
(async () => {
  const browser = await chromium.launch();
  const customer = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 390, height: 844 } });
  const cp = await customer.newPage();
  await cp.goto('https://bsc.local/', { waitUntil: 'networkidle' });
  await cp.mouse.move(10, 10);
  await cp.waitForTimeout(2500);
  await cp.getByRole('button', { name: 'Abrir chat con BSC' }).click();
  await cp.waitForTimeout(1500);
  await say(cp, 'Hola, ¿tienen ' + product + '?');
  const stock = await waitFor(cp, (t) => /disponible|unidades|cuesta|\$/.test(t) && t.toLowerCase().includes(product.split(' ')[0]), 60000, 'stock');
  await say(cp, 'Quiero comprar ' + product);
  const quote = await waitFor(cp, (t) => /confirm|entend|cotiz/i.test(t) && t.toLowerCase().includes(product.split(' ')[0]) && /\$\s?[0-9]/.test(t) && t !== stock, 60000, 'cotización');
  await say(cp, 'sí');
  await waitFor(cp, (t) => t !== quote && /asesora|equipo|enlace|pago/i.test(t) && !/confirm/i.test(t), 60000, 'aprobación');
  await cp.screenshot({ path: out + '/00-390-clienta-aprueba.png' });

  // La asesora localiza el hilo más reciente en espera (web, de los últimos minutos).
  const started = Date.now() - 6 * 60 * 1000;
  const probe = await browser.newContext({ ignoreHTTPSErrors: true });
  await probe.addCookies(fs.readFileSync(cookieFile, 'utf8').trim().split('; ').map((kv) => { const i = kv.indexOf('='); return { name: kv.slice(0, i), value: kv.slice(i + 1), domain: 'bsc.local', path: '/', secure: true }; }));
  const nonce = (await (await probe.request.get('https://bsc.local/wp-admin/admin-ajax.php?action=rest-nonce')).text()).trim();
  const list = await (await probe.request.get('https://bsc.local/wp-json/bsc-chat/v1/threads?limit=50', { headers: { 'X-WP-Nonce': nonce } })).json();
  const mine = list.items.filter((t) => t.channel === 'web' && t.state === 'waiting' && Date.parse(t.last_at) >= started).sort((x, y) => String(y.last_at).localeCompare(String(x.last_at)))[0];
  if (!mine) throw new Error('No hay hilo en espera de la clienta.');
  const threadId = mine.id;
  note('hilo ' + threadId);
  const mk = async (width, height) => {
    const ctx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width, height } });
    await ctx.addCookies(fs.readFileSync(cookieFile, 'utf8').trim().split('; ').map((kv) => { const i = kv.indexOf('='); return { name: kv.slice(0, i), value: kv.slice(i + 1), domain: 'bsc.local', path: '/', secure: true }; }));
    const page = await ctx.newPage();
    page.on('pageerror', (e) => note('ERROR de página: ' + e.message));
    page.on('response', async (r) => { if (r.url().includes('/bsc-chat/v1/') && r.request().method() !== 'GET') note(r.request().method() + ' ' + r.url().split('/v1/')[1] + ' -> ' + r.status()); });
    return { ctx, page };
  };

  // Escritorio.
  const { page } = await mk(1440, 900);
  await page.goto(APP + threadId);
  await page.waitForSelector('.bsc-conv__detail [data-state="locked"], .bsc-conv__detail [data-detail-body] strong', { timeout: 30000 });
  await page.waitForTimeout(800);
  note('antes de tomar: ' + (await detail(page).innerText()).replace(/\s+/g, ' '));
  await page.screenshot({ path: out + '/01-1440-sin-tomar.png' });
  const take = page.getByRole('button', { name: 'Tomar chat' });
  if (await take.count()) await take.click();
  await detail(page).locator('[data-line]').first().waitFor({ timeout: 20000 });
  await page.waitForTimeout(500);
  note('tras tomar: ' + (await detail(page).innerText()).replace(/\s+/g, ' '));
  await page.screenshot({ path: out + '/02-1440-bolsa-editable.png' });

  // Edita: suma una unidad, intenta el doble clic en Guardar.
  await page.getByRole('button', { name: /Agregar una unidad de/ }).first().click();
  note('subtotal sin guardar: ' + (await page.locator('[data-subtotal]').innerText()));
  await page.screenshot({ path: out + '/03-1440-editado-sin-guardar.png' });
  await page.getByRole('button', { name: 'Guardar cambios' }).dblclick();
  await page.locator('[data-state="cart-notice"]').waitFor({ timeout: 20000 });
  note('guardado: ' + (await page.locator('[data-subtotal]').innerText()));

  // Catálogo.
  await page.getByLabel('Buscar producto').fill('cica');
  await page.getByRole('button', { name: 'Buscar' }).click();
  await page.waitForFunction(() => { const box = document.querySelector('.bsc-conv__catalog'); return box && !/Buscando/.test(box.innerText) && box.querySelector('[data-offer], [role="alert"], [role="status"]'); }, null, { timeout: 20000 });
  note('catálogo: ' + (await page.locator('.bsc-conv__catalog').innerText()).replace(/\s+/g, ' '));
  await page.screenshot({ path: out + '/04-1440-catalogo.png' });

  // Preparar y enviar.
  await page.getByRole('button', { name: 'Preparar enlace de pago' }).dblclick();
  await page.locator('[data-state="link-confirm"]').waitFor({ timeout: 20000 });
  note('confirmación: ' + (await page.locator('[data-state="link-confirm"]').innerText()).replace(/\s+/g, ' '));
  await page.screenshot({ path: out + '/05-1440-confirmar-envio.png' });
  await page.getByRole('button', { name: 'Enviar enlace' }).dblclick();
  await page.locator('[data-state="link-status"]').waitFor({ timeout: 30000 });
  await page.waitForTimeout(1500);
  note('tras enviar: ' + (await detail(page).innerText()).replace(/\s+/g, ' '));
  await page.evaluate(() => { document.querySelector('.bsc-conv__detail').scrollTop = 1e6; });
  await page.screenshot({ path: out + '/06-1440-enlace-enviado.png' });

  // La clienta recibe el enlace en el mismo widget.
  const end = Date.now() + 120000;
  let url = '';
  while (Date.now() < end && !url) {
    const texts = await bubbles(cp);
    const hit = texts.map((t) => t.match(/https:\/\/bsc\.local\/bsc-compra\/[a-f0-9]{64}/)).find(Boolean);
    if (hit) url = hit[0]; else await cp.waitForTimeout(1500);
  }
  note('clienta recibió enlace: ' + (url ? url.replace(/[a-f0-9]{64}$/, '<token>') : 'NO'));
  await cp.screenshot({ path: out + '/09-390-clienta-recibe-enlace.png' });

  // Móvil: misma conversación, solo ver.
  const mobile = await mk(390, 844);
  await mobile.page.goto(APP + threadId + '/carrito');
  await mobile.page.locator('[data-state="link-status"]').waitFor({ timeout: 30000 });
  await mobile.page.waitForTimeout(800);
  await mobile.page.evaluate(() => { document.querySelector('.bsc-conv__detail').scrollTop = 1e6; });
  await mobile.page.screenshot({ path: out + '/07-390-bolsa-con-estado.png', fullPage: true });
  await mobile.page.getByRole('button', { name: 'Preparar enlace de pago' }).click();
  await mobile.page.locator('[data-state="link-confirm"]').waitFor({ timeout: 20000 });
  await mobile.page.screenshot({ path: out + '/08-390-confirmar-envio.png' });
  await mobile.page.keyboard.press('Escape');

  fs.writeFileSync(out + '/app06-demo.log.txt', log.join('\n') + '\n');
  await browser.close();
})().catch((e) => { console.error('FALLÓ', e.message); fs.writeFileSync(out + '/app06-demo.log.txt', log.join('\n') + '\nFALLÓ ' + e.message + '\n'); process.exit(1); });
