// CON03: venta conectada de extremo a extremo en https://bsc.local (simulación, sin pagar).
// Uso: NODE_PATH=<tema>/node_modules node con03-demo.cjs <cookie.txt de la administradora> <carpeta de capturas> [producto]
const { chromium } = require('@playwright/test');
const fs = require('fs');

const cookieRaw = fs.readFileSync(process.argv[2], 'utf8').trim();
const out = process.argv[3];
const product = process.argv[4] || 'super cica toner';
const log = [];
const note = (m) => { log.push(m); console.log(m); };

async function bubbles(page) {
  return page.locator('.bsc-web__bubble').allInnerTexts();
}
async function waitFor(page, test, ms, label) {
  const end = Date.now() + ms;
  while (Date.now() < end) {
    const all = await bubbles(page);
    const hit = all.find(test);
    if (hit) return hit;
    await page.waitForTimeout(1000);
  }
  throw new Error('Sin respuesta a tiempo: ' + label + ' | burbujas: ' + JSON.stringify(await bubbles(page)));
}
async function say(page, text, shot) {
  const before = (await bubbles(page)).length;
  await page.getByLabel('Escribe tu mensaje').fill(text);
  await page.getByRole('button', { name: 'Enviar' }).click();
  note('clienta: ' + text);
  return before;
}

(async () => {
  const started = Date.now() - 5 * 60 * 1000; // el hilo de esta ejecución es el más reciente en espera
  const browser = await chromium.launch();
  const customer = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 390, height: 844 } });
  const admin = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1280, height: 900 } });
  await admin.addCookies(cookieRaw.split('; ').map((kv) => { const i = kv.indexOf('='); return { name: kv.slice(0, i), value: kv.slice(i + 1), domain: 'bsc.local', path: '/', secure: true }; }));
  const page = await customer.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(e.message));

  // 1. La clienta abre el widget y pregunta por un producto con existencias.
  await page.goto('https://bsc.local/', { waitUntil: 'networkidle' });
  await page.mouse.move(10, 10);
  await page.waitForTimeout(2500);
  await page.getByRole('button', { name: 'Abrir chat con BSC' }).click();
  await page.waitForTimeout(1500);
  await say(page, 'Hola, ¿tienen ' + product + '?');
  const stock = await waitFor(page, (t) => /disponible|unidades|cuesta|\$/.test(t) && t.toLowerCase().includes(product.split(' ')[0]), 60000, 'stock');
  note('asistente: ' + stock.replace(/\s+/g, ' '));
  await page.screenshot({ path: out + '/01-pregunta-stock.png' });

  // 2. Pide comprarlo: el asistente abre la cotización y la propone.
  await say(page, 'Quiero comprar ' + product);
  const quote = await waitFor(page, (t) => /confirm|entend|cotiz/i.test(t) && t.toLowerCase().includes(product.split(' ')[0]) && /\$\s?[0-9]/.test(t) && t !== stock, 60000, 'cotización');
  note('asistente: ' + quote.replace(/\s+/g, ' '));
  await page.screenshot({ path: out + '/02-cotizacion.png' });

  // 3. Ella aprueba.
  await say(page, 'sí');
  const approved = await waitFor(page, (t) => t !== quote && /asesora|equipo|enlace|pago/i.test(t) && !/confirm/i.test(t), 60000, 'aprobación');
  note('asistente: ' + approved.replace(/\s+/g, ' '));
  await page.screenshot({ path: out + '/03-aprobada.png' });

  // 4. La asesora toma el chat, prepara y comparte el enlace por las rutas REST.
  const nonce = (await (await admin.request.get('https://bsc.local/wp-admin/admin-ajax.php?action=rest-nonce')).text()).trim();
  const api = async (method, path, body) => {
    const res = await admin.request.fetch('https://bsc.local/wp-json/bsc-chat/v1' + path, { method, headers: Object.assign({ 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' }, method === 'GET' ? {} : { 'Idempotency-Key': require('crypto').randomUUID() }), data: body === undefined ? undefined : JSON.stringify(body) });
    const text = await res.text();
    let json = null; try { json = JSON.parse(text); } catch (e) { json = text; }
    return { status: res.status(), json };
  };
  // La bandeja lista hilos de pruebas anteriores: se elige el de esta conversación por su primer mensaje y su hora.
  let items = [];
  for (let cursor = '', n = 0; n < 10; n++) {
    const list = await api('GET', '/threads?limit=50' + (cursor ? '&cursor=' + cursor : ''));
    note('GET /threads -> ' + list.status);
    items = items.concat((list.json && list.json.items) || []);
    cursor = list.json && list.json.next_cursor;
    if (!cursor) break;
  }
  const mine = items.filter((t) => t.channel === 'web' && t.state === 'waiting' && Date.parse(t.last_at) >= started);
  const thread = mine.sort((x, y) => String(y.last_at).localeCompare(String(x.last_at)))[0];
  if (!thread) throw new Error('No hay hilo: ' + JSON.stringify(items.slice(0, 3)).slice(0, 400));
  note('hilo ' + thread.id + ' estado ' + thread.state + ' versión ' + thread.version);
  let taken = await api('POST', '/threads/' + thread.id + '/take', { version: thread.version });
  note('POST take -> ' + taken.status);
  const th = taken.json.thread || taken.json;
  const version = th.version;
  const cart = await api('GET', '/threads/' + thread.id + '/cart');
  note('GET cart -> ' + cart.status + ' ' + JSON.stringify(cart.json).slice(0, 300));
  const cartVersion = (cart.json.data || cart.json).version;
  const link = await api('POST', '/threads/' + thread.id + '/cart/link', { version, cart_version: cartVersion });
  note('POST link -> ' + link.status + ' ' + JSON.stringify(link.json).slice(0, 300));
  const linkData = link.json.data || link.json;
  const share = await api('POST', '/threads/' + thread.id + '/cart/share', { version, link_id: linkData.link_id, cart_version: cartVersion });
  note('POST share -> ' + share.status + ' ' + JSON.stringify(share.json).slice(0, 300));

  // 5. La clienta recibe el enlace en el widget y lo abre.
  const linkMsg = await waitFor(page, (t) => /https:\/\/bsc\.local\/bsc-compra\/[a-f0-9]{64}/.test(t), 90000, 'enlace');
  const url = linkMsg.match(/https:\/\/bsc\.local\/bsc-compra\/[a-f0-9]{64}/)[0];
  note('enlace recibido: ' + url.replace(/[a-f0-9]{64}$/, '<token>'));
  await page.screenshot({ path: out + '/04-enlace-recibido.png' });
  const shop = await customer.newPage();
  await shop.goto(url);
  await shop.waitForLoadState('networkidle');
  await shop.screenshot({ path: out + '/05-revision-carrito.png', fullPage: true });
  note('revisión: ' + (await shop.locator('main').innerText()).replace(/\s+/g, ' ').slice(0, 300));
  note('cookies tras la revisión: ' + (await customer.cookies()).map((c) => c.name.replace(/[a-f0-9]{20,}/, '<hash>')).join(', '));
  shop.on('response', async (r) => { if (r.request().method() === 'POST') note('POST ' + r.url() + ' -> ' + r.status() + ' ' + (r.headers().location || '') + ' ' + (r.status() >= 400 ? (await r.text().catch(() => '')).replace(/\s+/g, ' ').slice(0, 300) : '')); });
  await shop.getByRole('button', { name: /Agregar a mi carrito|Acepto los cambios/ }).click();
  await shop.waitForLoadState('networkidle');
  note('tras aceptar: ' + shop.url());
  await shop.screenshot({ path: out + '/06-checkout.png', fullPage: true });
  const body = await shop.locator('body').innerText();
  note('checkout contiene el producto: ' + body.toLowerCase().includes(product.split(' ')[0]));
  fs.writeFileSync(out + '/con03-demo.log.txt', log.join('\n') + '\nerrores de página: ' + JSON.stringify(errors) + '\n');
  await browser.close();
})().catch((e) => { console.error('FALLÓ', e.message); fs.writeFileSync(process.argv[3] + '/con03-demo.log.txt', log.join('\n') + '\nFALLÓ ' + e.message + '\n'); process.exit(1); });
