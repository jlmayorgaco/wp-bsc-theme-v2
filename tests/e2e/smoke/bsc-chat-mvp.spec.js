const { test, expect, chromium } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// MVP01: el MVP simulado de BSC Chat de punta a punta, contra el sitio Local real (https://bsc.local).
//
// No usa dobles: necesita el sitio Local encendido, el mu-plugin `bsc-chat-local.php` (simulación) y el PHP de Local.
// Por eso solo corre si se pide: BSC_MVP_LIVE=1 (y, si hace falta, BSC_PHP con la ruta de php.exe).
//   BSC_MVP_LIVE=1 NODE_PATH=<tema>/node_modules npx playwright test tests/e2e/smoke/bsc-chat-mvp.spec.js --project=desktop --workers=1 --retries=0
// No paga ni llama a Wompi: el pago es el evento sintético de `tools/bsc-chat-local-demo.php pagar`.
// Las capturas van a docs/chat-bsc/evidencia/MVP01-capturas/ (o BSC_MVP_SHOTS).
const SITE = 'https://bsc.local';
const THEME = path.resolve(__dirname, '../../..');
const TOOL = path.join(THEME, 'tools/bsc-chat-local-demo.php');
const SHOTS = process.env.BSC_MVP_SHOTS || path.join(THEME, 'docs/chat-bsc/evidencia/MVP01-capturas');
const PRODUCT = 'serum demo mvp';
const APP = SITE + '/wp-admin/admin.php?page=bsc-chat#/conversaciones/';

function findPhp() {
  if (process.env.BSC_PHP) return process.env.BSC_PHP;
  const base = path.join(process.env.USERPROFILE || process.env.HOME || '', 'AppData/Roaming/Local/lightning-services');
  if (fs.existsSync(base)) {
    const dir = fs.readdirSync(base).filter((n) => n.startsWith('php-8.2')).sort().pop();
    if (dir) return path.join(base, dir, 'bin/win64/php.exe');
  }
  return 'php';
}

// Subcomandos de la herramienta de demostración (la misma que usa la guía PROBAR-LOCAL.md).
function demo(...args) {
  const run = spawnSync(findPhp(), [TOOL, ...args.map(String)], { encoding: 'utf8', timeout: 120000 });
  if (run.status !== 0) throw new Error('demo ' + args.join(' ') + ' falló: ' + (run.stderr || run.error));
  return run.stdout.trim();
}
const jsonOf = (text) => JSON.parse(text.split('\n').filter((l) => l.startsWith('{') || l.startsWith(' ') || l.startsWith('}')).join('\n'));
const cookiesOf = (header) => header.trim().split('; ').map((kv) => { const i = kv.indexOf('='); return { name: kv.slice(0, i), value: kv.slice(i + 1), domain: 'bsc.local', path: '/', secure: true }; });

const bubbles = (page) => page.locator('.bsc-web__bubble').allInnerTexts();
async function waitFor(page, test, ms, label) {
  const end = Date.now() + ms;
  while (Date.now() < end) {
    const hit = (await bubbles(page)).find(test);
    if (hit) return hit;
    await page.waitForTimeout(1200);
  }
  throw new Error('Sin respuesta a tiempo: ' + label + ' | burbujas: ' + JSON.stringify(await bubbles(page)));
}
async function say(page, text) {
  await page.getByLabel('Escribe tu mensaje').fill(text);
  await page.getByRole('button', { name: 'Enviar' }).click();
}
async function openChat(page, url) {
  await page.goto(url, { waitUntil: 'networkidle' });
  await page.mouse.move(10, 10);
  await page.waitForTimeout(2500);
  await page.getByRole('button', { name: 'Abrir chat con BSC' }).click();
  await page.waitForTimeout(1200);
}

test.describe('MVP simulado de BSC Chat en https://bsc.local', () => {
  test.skip(process.env.BSC_MVP_LIVE !== '1', 'Prueba contra el sitio Local real: se pide con BSC_MVP_LIVE=1.');
  test.describe.configure({ mode: 'serial' });
  test.setTimeout(900000);

  test('la clienta compra, la asesora envía el enlace, el pedido se paga, se despacha y se entrega', async ({}, info) => {
    test.skip(info.project.name !== 'desktop', 'Una sola corrida: el recorrido ya usa el móvil de la clienta y el escritorio de la asesora.');
    fs.mkdirSync(SHOTS, { recursive: true });
    const shot = (page, name, full) => page.screenshot({ path: path.join(SHOTS, name + '.png'), fullPage: Boolean(full) });
    const prep = jsonOf(demo('preparar'));
    expect(prep.contrasena).toBeTruthy();
    const adminCookies = cookiesOf(demo('cookie', 'admin'));

    const browser = await chromium.launch();
    const errors = [];
    try {
      // ---- 1. La clienta inicia sesión (usuario y contraseña de la guía), saluda y pregunta por un producto. ----
      const customer = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 390, height: 844 } });
      const cp = await customer.newPage();
      cp.on('pageerror', (e) => errors.push('clienta: ' + e.message));
      const contexts = [];
      cp.on('response', (r) => { if (r.url().includes('/bsc-chat/v1/web/context')) contexts.push(r.status()); });
      await cp.goto(SITE + '/wp-login.php');
      await cp.locator('#user_login').fill(prep.clienta);
      await cp.locator('#user_pass').fill(prep.contrasena);
      await cp.locator('#wp-submit').click();
      await cp.waitForURL((url) => !url.pathname.includes('wp-login.php'), { timeout: 30000 });
      await openChat(cp, prep.enlace);
      await say(cp, 'Hola');
      await waitFor(cp, (t) => /asistente virtual/i.test(t), 90000, 'saludo');
      await say(cp, '¿Tienen ' + PRODUCT + '?');
      const stock = await waitFor(cp, (t) => /disponible|cuesta/i.test(t) && t.toLowerCase().includes('serum'), 90000, 'stock');
      await shot(cp, '01-clienta-pregunta');
      // El widget envió la cookie con el nonce a /web/context: la clienta queda verificada.
      expect(contexts.length).toBeGreaterThan(0);
      expect(contexts.every((s) => s === 200)).toBe(true);

      // ---- 2. Pide comprar el producto y dice «sí». ----
      await say(cp, 'Quiero comprar ' + PRODUCT);
      const quote = await waitFor(cp, (t) => /confirm|entend|cotiz/i.test(t) && t.toLowerCase().includes('serum') && /\$\s?[0-9]/.test(t) && t !== stock, 90000, 'cotización');
      await say(cp, 'sí');
      await waitFor(cp, (t) => t !== quote && /asesora|equipo|enlace|pago/i.test(t) && !/confirm/i.test(t), 90000, 'aprobación');
      await shot(cp, '02-clienta-aprueba');

      // ---- 3. La asesora, en la aplicación: ve la bolsa sin tomar, toma el chat, busca en el catálogo y envía el enlace. ----
      const agent = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1440, height: 900 } });
      await agent.addCookies(adminCookies);
      const nonce = (await (await agent.request.get(SITE + '/wp-admin/admin-ajax.php?action=rest-nonce')).text()).trim();
      const since = Date.now() - 10 * 60 * 1000;
      const list = await (await agent.request.get(SITE + '/wp-json/bsc-chat/v1/threads?limit=50', { headers: { 'X-WP-Nonce': nonce } })).json();
      const mine = list.items.filter((t) => t.channel === 'web' && t.state === 'waiting' && Date.parse(t.last_at) >= since).sort((x, y) => String(y.last_at).localeCompare(String(x.last_at)))[0];
      expect(mine, 'hay un hilo en espera de la clienta').toBeTruthy();
      const ap = await agent.newPage();
      // wp-admin trae errores de scripts ajenos (jQuery de otros plugins); se anotan, pero la prueba solo exige que la aplicación no los cause.
      ap.on('pageerror', (e) => info.annotations.push({ type: 'wp-admin', description: e.message }));
      const calls = [];
      ap.on('response', (r) => { if (r.url().includes('/bsc-chat/v1/') && r.request().method() !== 'POST') calls.push(r.request().method() + ' ' + r.url().split('/v1/')[1].split('?')[0].replace(mine.id, '<hilo>') + ' ' + r.status()); });
      await ap.goto(APP + mine.id);
      const detail = ap.locator('.bsc-conv__detail');
      await expect(detail).toContainText('Serum Demo MVP', { timeout: 30000 }); // solo lectura, antes de tomar
      await expect(detail).toContainText('Toma el chat');
      await expect(detail).not.toContainText('No puedes ver la bolsa');
      await shot(ap, '03-asesora-bolsa-solo-lectura');
      await ap.getByRole('button', { name: 'Tomar chat' }).click();
      await detail.locator('[data-line]').first().waitFor({ timeout: 30000 });
      await ap.getByLabel('Buscar producto').fill('serum');
      await ap.getByRole('button', { name: 'Buscar' }).click();
      await ap.waitForFunction(() => { const box = document.querySelector('.bsc-conv__catalog'); return box && !/Buscando/.test(box.innerText) && box.querySelector('[data-offer], [role="alert"], [role="status"]'); }, null, { timeout: 30000 });
      await expect(ap.locator('.bsc-conv__catalog')).not.toContainText('no autorizó');
      await expect(ap.locator('.bsc-conv__catalog [data-offer]').first()).toBeVisible();
      await shot(ap, '04-asesora-catalogo');
      await ap.getByRole('button', { name: 'Preparar enlace de pago' }).click();
      await ap.locator('[data-state="link-confirm"]').waitFor({ timeout: 30000 });
      await shot(ap, '05-asesora-confirma-envio');
      // Si el servidor local tarda y la respuesta se pierde, la propia interfaz pide repetir con el mismo botón (misma clave: un solo envío).
      let sent = false;
      for (let attempt = 0; attempt < 3 && !sent; attempt++) {
        await ap.getByRole('button', { name: 'Enviar enlace' }).click();
        sent = await ap.locator('[data-state="link-status"]').waitFor({ timeout: 25000 }).then(() => true, () => false);
      }
      if (!sent) {
        await shot(ap, 'fallo-envio-enlace');
        throw new Error('El enlace no se envió: ' + calls.slice(-8).join(' ; ') + ' | ' + (await detail.innerText()).replace(/\s+/g, ' ').slice(-300));
      }
      await shot(ap, '06-asesora-enlace-enviado');
      expect(calls.filter((c) => c.endsWith(' 403'))).toEqual([]);

      // ---- 4. La clienta recibe el enlace, lo abre y llega al checkout. No paga. ----
      const linkText = await waitFor(cp, (t) => /https:\/\/bsc\.local\/bsc-compra\/[a-f0-9]{64}/.test(t), 120000, 'enlace');
      const url = linkText.match(/https:\/\/bsc\.local\/bsc-compra\/[a-f0-9]{64}/)[0];
      await shot(cp, '07-clienta-recibe-enlace');
      const shop = await customer.newPage();
      shop.on('pageerror', (e) => errors.push('tienda: ' + e.message));
      await shop.goto(url);
      await expect(shop.locator('body')).toContainText('Serum Demo MVP');
      await shot(shop, '07b-clienta-revisa-seleccion', true);
      const posts = [];
      shop.on('response', (r) => { if (r.request().method() === 'POST' && r.url().includes('/bsc-compra/')) posts.push(r.status() + ' ' + r.url().replace(/[a-f0-9]{64}/, '<token>')); });
      await shop.getByRole('button', { name: /Agregar a mi carrito|Acepto los cambios/ }).click();
      try {
        await shop.waitForURL(/\/checkout\//, { timeout: 45000 });
      } catch (error) {
        await shot(shop, 'fallo-checkout', true);
        throw new Error('No llegó al checkout: ' + shop.url() + ' | POST ' + JSON.stringify(posts) + ' | ' + (await shop.locator('body').innerText()).replace(/\s+/g, ' ').slice(0, 400));
      }
      await expect(shop.locator('body')).toContainText('Serum Demo MVP');
      await shot(shop, '08-clienta-checkout-sin-pagar', true);
      await shop.close();

      // La asesora devuelve el chat al bot, como en la guía: así la posventa le escribe a la clienta.
      await ap.getByRole('button', { name: 'Devolver al bot' }).click();
      await ap.getByRole('button', { name: 'Confirmar' }).click();
      await expect(ap.locator('body')).toContainText('Bot activo', { timeout: 30000 });

      // Tras «Devolver al bot» el asistente solo vuelve a hablar cuando la clienta escribe: un saludo basta.
      const spoken = (await bubbles(cp)).length;
      await say(cp, 'Hola');
      await expect.poll(async () => (await bubbles(cp)).length, { timeout: 90000, intervals: [1500] }).toBeGreaterThanOrEqual(spoken + 2);

      // ---- 5. Pedido y pago simulado (evento sintético, sin Wompi). ----
      const made = jsonOf(demo('pedido'));
      expect(made.pedido).toBeGreaterThan(0);
      const num = '#' + made.pedido;
      const paid = jsonOf(demo('pagar', made.pedido));
      expect(paid.resultado).toBe('aprobado');
      await waitFor(cp, (t) => t.includes('quedó confirmado') && t.includes(num), 120000, 'aviso de pago');
      await shot(cp, '09-clienta-pago-confirmado');

      // ---- 6. Guía. ----
      demo('guia', made.pedido);
      await waitFor(cp, (t) => t.includes('ya tiene guía') && t.includes(num), 120000, 'aviso de guía');
      await shot(cp, '10-clienta-guia');

      // ---- 7. Barrido de entrega con el reloj adelantado; la clienta responde «1». ----
      demo('entrega');
      await waitFor(cp, (t) => t.includes('cómo te fue con tu pedido') && t.includes(num), 120000, 'pregunta de entrega');
      await shot(cp, '11-clienta-pregunta-entrega');
      await say(cp, '1');
      await waitFor(cp, (t) => t.includes('está en tus manos') && t.includes(num), 120000, 'confirmación de entrega');
      await shot(cp, '12-clienta-entrega-confirmada');

      // ---- 8. La clienta con sesión pregunta dónde está su pedido. ----
      await say(cp, '¿Dónde está mi pedido?');
      const status = await waitFor(cp, (t) => t.includes(num) && /guía|despach|alist|entreg/i.test(t) && !t.includes('cómo te fue') && !t.includes('está en tus manos') && !t.includes('ya tiene guía'), 120000, 'estado del pedido');
      expect(status).toContain(num);
      await shot(cp, '13-clienta-donde-esta-mi-pedido');

      // ---- 9. Intenciones de posventa con la clienta verificada (pedido ya pagado y despachado). ----
      await say(cp, 'me reenvías el link de pago');
      await waitFor(cp, (t) => /nada pendiente por cobrar|no admite un enlace/i.test(t), 120000, 'reenvío del enlace');
      await say(cp, 'quiero cambiar la dirección a Carrera 7 # 32-10, Bogotá');
      await waitFor(cp, (t) => /no se puede modificar desde aquí|no admite que modifiquemos/i.test(t), 120000, 'cambio de dirección');
      await shot(cp, '14-clienta-intenciones-verificada');

      // ---- 10. Sin sesión, las mismas frases piden verificar la cuenta y no revelan nada. ----
      const guest = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 390, height: 844 } });
      const gp = await guest.newPage();
      gp.on('pageerror', (e) => errors.push('visitante: ' + e.message));
      await openChat(gp, prep.enlace);
      await say(gp, 'me reenvías el link de pago');
      const asked = await waitFor(gp, (t) => /confirmar que la cuenta es tuya/i.test(t), 120000, 'verificación');
      expect(asked).not.toContain(num);
      await shot(gp, '15-visitante-sin-verificar');
    } finally {
      await browser.close();
    }
    expect(errors).toEqual([]);
    expect(info.annotations.filter((a) => a.type === 'wp-admin' && /bsc|chat/i.test(a.description))).toEqual([]);
  });
});
