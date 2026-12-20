// CON04: posventa conectada de extremo a extremo en https://bsc.local (simulación, sin Wompi real, correos bloqueados).
// Uso: NODE_PATH=<tema>/node_modules node con04-demo.cjs <carpeta de trabajo con wp.php y scenario.php> <carpeta de capturas>
// La carpeta de trabajo trae `php.sh` (PHP de Local con mysqli), `wp.php` (carga WordPress en CLI) y `scenario.php`
// (pasos con el sitio: crear la clienta y el pedido, simular el evento de Wompi, guardar la guía y barrer la entrega).
const { chromium } = require('@playwright/test');
const { execFileSync } = require('child_process');
const fs = require('fs');
const path = require('path');

const work = process.argv[2];
const out = process.argv[3];
const log = [];
const note = (m) => { log.push(m); console.log(m); };
const cli = (...args) => execFileSync('bash', [path.join(work, 'php.sh'), 'wp.php', 'scenario.php', ...args], { cwd: work, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] });
const cookies = (file) => fs.readFileSync(path.join(work, file), 'utf8').trim().split('; ').map((kv) => { const i = kv.indexOf('='); return { name: kv.slice(0, i), value: kv.slice(i + 1), domain: 'bsc.local', path: '/', secure: true }; });

async function bubbles(page) { return page.locator('.bsc-web__bubble').allInnerTexts(); }
async function waitFor(page, test, ms, label) {
  const end = Date.now() + ms;
  while (Date.now() < end) {
    const hit = (await bubbles(page)).find(test);
    if (hit) return hit;
    await page.waitForTimeout(1500);
  }
  throw new Error('Sin respuesta a tiempo: ' + label + ' | burbujas: ' + JSON.stringify(await bubbles(page)));
}
async function say(page, text) {
  await page.getByLabel('Escribe tu mensaje').fill(text);
  await page.getByRole('button', { name: 'Enviar' }).click();
  note('clienta: ' + text);
}

(async () => {
  const setup = JSON.parse(cli('setup').split('\n').filter((l) => l.startsWith('{')).pop());
  note('setup: ' + JSON.stringify(setup));
  const browser = await chromium.launch();
  const customer = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 390, height: 844 } });
  const admin = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1280, height: 900 } });
  await customer.addCookies(cookies('cookie_cliente.txt'));
  await admin.addCookies(cookies('cookie_admin.txt'));
  const page = await customer.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(e.message));

  // 1. La clienta, con la sesión iniciada, abre el widget en un producto y saluda.
  await page.goto(setup.permalink, { waitUntil: 'networkidle' });
  await page.mouse.move(10, 10);
  await page.waitForTimeout(2500);
  await page.getByRole('button', { name: 'Abrir chat con BSC' }).click();
  await page.waitForTimeout(1500);
  await say(page, 'Hola');
  await waitFor(page, (t) => /asistente virtual/i.test(t), 60000, 'saludo');
  const stored = JSON.parse(await page.evaluate(() => sessionStorage.getItem('bsc-web-chat')));
  const token = stored.session; // `bsc1.<identificador>.…`: el cuerpo de las rutas lleva el token entero, el servidor guarda el identificador
  const sid = token.split('.')[1];
  note('sesión del widget abierta (identificador de ' + sid.length + ' caracteres)');

  // 2. Identificación: la ruta pública de contexto recibe la cookie con el nonce (WEB03). El widget actual no la llama (ver la evidencia).
  const nonce = (await (await customer.request.get('https://bsc.local/wp-admin/admin-ajax.php?action=rest-nonce')).text()).trim();
  const ctx = await customer.request.post('https://bsc.local/wp-json/bsc-chat/v1/web/context', { headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json', Origin: 'https://bsc.local', 'Sec-Fetch-Site': 'same-origin' }, data: JSON.stringify({ session: token, kind: 'product', id: setup.product_id }) });
  note('POST /web/context -> ' + ctx.status() + ' ' + (await ctx.text()).slice(0, 160));

  // 3. Un pedido de prueba ligado al hilo (cotización, pedido pendiente con las marcas del chat y vínculo).
  const orderOut = JSON.parse(cli('order', sid).split('\n').filter((l) => l.startsWith('{')).pop());
  note('pedido de prueba: ' + JSON.stringify(orderOut));
  const orderId = orderOut.order;
  const num = '#' + orderId;

  // 4. Pago: el tema concilia un evento de prueba APPROVED (sin llamar a Wompi) y el chat avisa una sola vez.
  const pay = cli('pay', String(orderId));
  note('pago: ' + pay.split('\n').filter((l) => l.startsWith('{')).pop());
  await waitFor(page, (t) => t.includes('quedó confirmado') && t.includes(num), 90000, 'aviso de pago');
  await page.waitForTimeout(8000); // una segunda entrega, si la hubiera, llegaría en estos sondeos
  const paidCount = (await bubbles(page)).filter((t) => t.includes('quedó confirmado') && t.includes(num)).length;
  note('avisos de pago visibles: ' + paidCount);
  await page.screenshot({ path: path.join(out, '01-pago-confirmado.png') });

  // 5. Guía: Pedidos BSC guarda la guía de una transportadora autorizada (AJAX real con la cookie de la administradora).
  const html = await (await admin.request.get('https://bsc.local/wp-admin/admin.php?page=bsc-orders')).text();
  const adminNonce = (html.match(/bscOrders = \{[^}]*?"nonce":"([a-f0-9]+)"/) || [])[1];
  const save = await admin.request.post('https://bsc.local/wp-admin/admin-ajax.php', { form: { action: 'bsc_save_tracking', nonce: adminNonce, order_id: String(orderId), tracking_code: '2201234567', tracking_link: 'https://www.servientrega.com/Rastreo?guia=2201234567' } });
  note('guardar guía -> ' + save.status() + ' ' + (await save.text()).slice(0, 160));
  await waitFor(page, (t) => t.includes('ya tiene guía') && t.includes(num), 90000, 'aviso de guía');
  await page.screenshot({ path: path.join(out, '02-guia.png') });

  // 6. Entrega: barrido con el reloj adelantado cuatro días. Llega la pregunta con las tres opciones.
  note('barrido de entrega: ' + cli('delivery', String(orderId), '4').split('\n').filter((l) => l.startsWith('sweep')).pop());
  await waitFor(page, (t) => t.includes('cómo te fue con tu pedido') && t.includes(num), 90000, 'pregunta de entrega');
  await page.screenshot({ path: path.join(out, '03-pregunta-entrega.png') });
  await say(page, '1');
  await waitFor(page, (t) => t.includes('está en tus manos') && t.includes(num), 90000, 'confirmación de entrega');
  await page.screenshot({ path: path.join(out, '04-entrega-confirmada.png') });

  // 7. La clienta verificada pregunta por su pedido y recibe el estado.
  await say(page, '¿Dónde está mi pedido?');
  const status = await waitFor(page, (t) => /pedido/i.test(t) && /guía|despach|alist|entreg/i.test(t) && !t.includes('cómo te fue') && !t.includes('está en tus manos') && !t.includes('ya tiene guía'), 90000, 'estado del pedido');
  note('asistente: ' + status.replace(/\s+/g, ' '));
  await page.screenshot({ path: path.join(out, '05-estado-pedido.png') });

  note('estado final en la base: ' + cli('status', String(orderId)).replace(/\s+/g, ' '));
  note('errores de página: ' + JSON.stringify(errors));
  fs.writeFileSync(path.join(out, 'con04-demo.log.txt'), log.join('\n') + '\n');
  await browser.close();
})().catch((e) => { console.error(e); fs.writeFileSync(path.join(out, 'con04-demo.log.txt'), log.join('\n') + '\nFALLO: ' + e.message + '\n'); process.exit(1); });
