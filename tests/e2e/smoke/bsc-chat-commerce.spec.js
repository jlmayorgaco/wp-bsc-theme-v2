const { test, expect, chromium } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const crypto = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

// QA03: compra y taller de extremo a extremo, en el navegador, contra el sitio Local real (https://bsc.local).
//
// Recorre lo que la prueba PHP (`plugins/bsc-chat/tests/integration/commerce-race.php`) no puede ver: la página de canje del enlace
// con un carrito previo, dos compradoras sobre el mismo enlace, el enlace caducado y la última unidad ya vendida.
// No usa dobles de red, pero sí necesita el sitio Local encendido, el mu-plugin `bsc-chat-local.php` (simulación) y el PHP de Local.
// Por eso solo corre si se pide: BSC_MVP_LIVE=1 (y, si hace falta, BSC_PHP con la ruta de php.exe).
//   BSC_MVP_LIVE=1 NODE_PATH=<tema>/node_modules npx playwright test tests/e2e/smoke/bsc-chat-commerce.spec.js --project=desktop --workers=1 --retries=0
//
// Solo datos sintéticos: la prueba crea sus propios productos (SKU QA03-…) y una segunda clienta (qa03-…@example.invalid), y los borra
// al terminar junto con los pedidos que ella misma generó. La clienta de la demo (con04-clienta) también es sintética. La base local
// es copia de producción: la limpieza solo borra filas cuyo SKU, usuario o correo (`@example.invalid`) lleva la marca de esta prueba.
// No paga ni llama a Wompi: el pago es el evento sintético de `tools/bsc-chat-local-demo.php pagar`, sin firma (la firma se prueba en PHP).
// Las capturas van a docs/chat-bsc/evidencia/QA03-capturas/ (o BSC_QA03_SHOTS).
const SITE = 'https://bsc.local';
const THEME = path.resolve(__dirname, '../../..');
const WP_ROOT = path.resolve(THEME, '../../..');
const TOOL = path.join(THEME, 'tools/bsc-chat-local-demo.php');
const SHOTS = process.env.BSC_QA03_SHOTS || path.join(THEME, 'docs/chat-bsc/evidencia/QA03-capturas');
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

// El PHP de Local no trae php.ini en consola: se le pasan las extensiones que WordPress necesita.
function phpFlags(php) {
  const ext = path.join(path.dirname(php), 'ext');
  return ['-d', 'extension_dir=' + ext, ...['mysqli', 'mbstring', 'openssl', 'curl', 'sodium'].flatMap((n) => ['-d', 'extension=' + n])];
}

// Subcomandos de la herramienta de demostración (la misma que usa la guía PROBAR-LOCAL.md).
function demo(...args) {
  const run = spawnSync(findPhp(), [TOOL, ...args.map(String)], { encoding: 'utf8', timeout: 120000 });
  if (run.status !== 0) throw new Error('demo ' + args.join(' ') + ' falló: ' + (run.stderr || run.error));
  return run.stdout.trim();
}
const jsonOf = (text) => JSON.parse(text.split('\n').filter((l) => l.startsWith('{') || l.startsWith(' ') || l.startsWith('}')).join('\n'));
const cookiesOf = (header) => header.trim().split('; ').map((kv) => { const i = kv.indexOf('='); return { name: kv.slice(0, i), value: kv.slice(i + 1), domain: 'bsc.local', path: '/', secure: true }; });

// Ayudante de WordPress para preparar y limpiar los datos sintéticos de esta prueba. Se escribe en una carpeta temporal y se borra al final.
const HELPER = String.raw`<?php
$_SERVER['HTTP_HOST'] = 'bsc.local'; $_SERVER['SERVER_NAME'] = 'bsc.local'; $_SERVER['REQUEST_URI'] = '/'; $_SERVER['HTTPS'] = 'on'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
define( 'WP_USE_THEMES', false );
require getenv( 'QA03_WP' ) . '/wp-load.php';
global $wpdb;
$a = json_decode( (string) getenv( 'QA03_ARGS' ), true );
if ( ! is_array( $a ) || ! isset( $a['op'] ) || 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) { fwrite( STDERR, "Solo en bsc.local\n" ); exit( 1 ); }
$stamp = (string) ( $a['stamp'] ?? '' );
if ( ! preg_match( '/^[a-z0-9]{6,12}$/D', $stamp ) ) { fwrite( STDERR, "Marca inválida\n" ); exit( 1 ); }
$p = $wpdb->prefix . 'bsc_chat_';
$make = static function ( string $name, string $sku, int $qty ): int {
	$product = new WC_Product_Simple();
	$product->set_name( $name ); $product->set_sku( $sku ); $product->set_regular_price( '50000' );
	$product->set_status( 'publish' ); $product->set_catalog_visibility( 'visible' );
	$product->set_manage_stock( true ); $product->set_stock_quantity( $qty ); $product->set_stock_status( $qty > 0 ? 'instock' : 'outofstock' );
	return (int) $product->save();
};
$orders_of = static function ( int $pid ) use ( $wpdb ): array {
	return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT i.order_id FROM {$wpdb->prefix}woocommerce_order_items i JOIN {$wpdb->prefix}woocommerce_order_itemmeta m ON m.order_item_id=i.order_item_id WHERE m.meta_key='_product_id' AND m.meta_value=%d", $pid ) ) );
};
$out = array();
if ( 'setup' === $a['op'] ) {
	$main  = $make( 'Serum QA03 ' . $stamp, 'QA03-' . $stamp, 1 );
	$other = $make( 'Bruma QA03 ' . $stamp, 'QA03B-' . $stamp, 10 );
	$pass  = 'Qa03-' . bin2hex( random_bytes( 6 ) );
	$uid   = wp_insert_user( array( 'user_login' => 'qa03-' . $stamp, 'user_pass' => $pass, 'user_email' => 'qa03-' . $stamp . '@example.invalid', 'display_name' => 'Clienta QA03', 'role' => 'customer' ) );
	if ( is_wp_error( $uid ) ) { fwrite( STDERR, $uid->get_error_message() . "\n" ); exit( 1 ); }
	$out = array( 'main' => $main, 'other' => $other, 'user' => (int) $uid, 'login' => 'qa03-' . $stamp, 'pass' => $pass, 'url' => get_permalink( $main ) );
} elseif ( 'clone_expired' === $a['op'] ) {
	// Un enlace nuevo sobre la misma cotización, ya caducado: solo se escribe en el registro de enlaces del chat.
	$digest = hash( 'sha256', (string) $a['token'] );
	$row    = $wpdb->get_row( $wpdb->prepare( "SELECT thread_id,cart_id,cart_version FROM {$p}links WHERE token_digest=UNHEX(%s)", $digest ), ARRAY_A );
	if ( ! is_array( $row ) ) { fwrite( STDERR, "Enlace desconocido\n" ); exit( 1 ); }
	$id    = wp_generate_uuid4();
	$token = bin2hex( random_bytes( 32 ) );
	$exp   = gmdate( 'Y-m-d H:i:s.u', time() - 120 );
	$ok    = $wpdb->query( $wpdb->prepare( "INSERT INTO {$p}links (id,thread_id,cart_id,cart_version,purpose,token_digest,state,expires_at) VALUES (%s,%s,%s,%d,'checkout',UNHEX(%s),'shared',%s)", $id, $row['thread_id'], $row['cart_id'], $row['cart_version'], hash( 'sha256', $token ), $exp ) );
	$out   = array( 'ok' => 1 === $ok, 'id' => $id, 'token' => $token );
} elseif ( 'observe' === $a['op'] ) {
	$product = wc_get_product( (int) $a['main'] );
	$link    = isset( $a['token'] ) ? (string) $wpdb->get_var( $wpdb->prepare( "SELECT state FROM {$p}links WHERE token_digest=UNHEX(%s)", hash( 'sha256', (string) $a['token'] ) ) ) : '';
	$out     = array( 'stock' => $product ? $product->get_stock_quantity() : null, 'status' => $product ? $product->get_stock_status() : null, 'orders' => $orders_of( (int) $a['main'] ), 'link' => $link );
} elseif ( 'cleanup' === $a['op'] ) {
	$kept = array(); $deleted = array();
	foreach ( array( (int) ( $a['main'] ?? 0 ), (int) ( $a['other'] ?? 0 ) ) as $pid ) {
		if ( $pid < 1 ) { continue; }
		foreach ( $orders_of( $pid ) as $oid ) {
			$order = wc_get_order( $oid );
			// Solo pedidos sintéticos: correo .invalid. Cualquier otro se conserva.
			if ( $order && str_ends_with( strtolower( (string) $order->get_billing_email() ), '@example.invalid' ) ) { $order->delete( true ); $deleted[] = $oid; } else { $kept[] = $oid; }
		}
		if ( str_starts_with( (string) get_post_meta( $pid, '_sku', true ), 'QA03' ) ) { wp_delete_post( $pid, true ); $deleted[] = 'producto ' . $pid; }
	}
	if ( ! empty( $a['clone'] ) ) { $wpdb->query( $wpdb->prepare( "DELETE FROM {$p}links WHERE id=%s", (string) $a['clone'] ) ); }
	$uid = (int) ( $a['user'] ?? 0 );
	$u   = $uid > 0 ? get_userdata( $uid ) : false;
	if ( $u && 'qa03-' . $stamp === $u->user_login && str_ends_with( $u->user_email, '@example.invalid' ) ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $uid ); $deleted[] = 'usuario ' . $uid;
	}
	// La clienta de la demo (sintética) vuelve a un carrito vacío, como lo deja preparar.
	$demo = get_user_by( 'login', 'con04-clienta' );
	if ( $demo ) { delete_user_meta( $demo->ID, '_woocommerce_persistent_cart_' . get_current_blog_id() ); $wpdb->delete( $wpdb->prefix . 'woocommerce_sessions', array( 'session_key' => (string) $demo->ID ) ); }
	$out = array( 'deleted' => $deleted, 'kept' => $kept );
}
echo json_encode( $out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), "\n";
`;

let helperDir = '';
function wp(args) {
  if (!helperDir) {
    helperDir = fs.mkdtempSync(path.join(os.tmpdir(), 'bsc-qa03-'));
    fs.writeFileSync(path.join(helperDir, 'helper.php'), HELPER);
  }
  const php = findPhp();
  const run = spawnSync(php, [...phpFlags(php), path.join(helperDir, 'helper.php')], {
    encoding: 'utf8',
    timeout: 120000,
    env: { ...process.env, QA03_WP: WP_ROOT, QA03_ARGS: JSON.stringify(args) },
  });
  if (run.status !== 0) throw new Error('helper ' + args.op + ' falló: ' + (run.stderr || run.error));
  return JSON.parse(run.stdout.trim().split('\n').pop());
}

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
async function login(context, user, pass) {
  const page = await context.newPage();
  await page.goto(SITE + '/wp-login.php');
  await page.locator('#user_login').fill(user);
  await page.locator('#user_pass').fill(pass);
  await page.locator('#wp-submit').click();
  await page.waitForURL((url) => !url.pathname.includes('wp-login.php'), { timeout: 30000 });
  return page;
}
// Líneas del carrito de la tienda, sin depender del diseño: nombre y cantidad por fila.
async function cartRows(page) {
  await page.goto(SITE + '/cart/', { waitUntil: 'domcontentloaded' });
  const text = (await page.locator('body').innerText()).replace(/\s+/g, ' ');
  return text;
}

test.describe('Compra y taller de extremo a extremo en https://bsc.local', () => {
  test.skip(process.env.BSC_MVP_LIVE !== '1', 'Prueba contra el sitio Local real: se pide con BSC_MVP_LIVE=1.');
  test.describe.configure({ mode: 'serial' });
  test.setTimeout(900000);

  test('un enlace, dos compradoras, carrito previo, enlace caducado y última unidad vendida', async ({}, info) => {
    test.skip(info.project.name !== 'desktop', 'Una sola corrida: el recorrido ya usa el móvil de la clienta y el escritorio de la asesora.');
    fs.mkdirSync(SHOTS, { recursive: true });
    const shot = (page, name, full) => page.screenshot({ path: path.join(SHOTS, name + '.png'), fullPage: Boolean(full) });
    const stamp = crypto.randomBytes(4).toString('hex');
    const prep = jsonOf(demo('preparar'));
    expect(prep.contrasena).toBeTruthy();
    const made = wp({ op: 'setup', stamp });
    expect(made.main).toBeGreaterThan(0);
    const NAME = 'Serum QA03 ' + stamp;
    const OTHER = 'Bruma QA03 ' + stamp;
    const adminCookies = cookiesOf(demo('cookie', 'admin'));
    const browser = await chromium.launch();
    const errors = [];
    const cleanup = { op: 'cleanup', stamp, main: made.main, other: made.other, user: made.user };
    try {
      // ---- 1. La clienta A pide comprar el producto sintético de una sola unidad. ----
      const ctxA = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 390, height: 844 } });
      const cp = await login(ctxA, prep.clienta, prep.contrasena);
      cp.on('pageerror', (e) => errors.push('clienta A: ' + e.message));
      await openChat(cp, made.url);
      await say(cp, 'Hola');
      await waitFor(cp, (t) => /asistente virtual/i.test(t), 90000, 'saludo');
      await say(cp, 'Quiero comprar ' + NAME.toLowerCase());
      const quote = await waitFor(cp, (t) => /confirm|entend|cotiz/i.test(t) && t.toLowerCase().includes('qa03 ' + stamp) && /\$\s?[0-9]/.test(t), 90000, 'cotización');
      await say(cp, 'sí');
      await waitFor(cp, (t) => t !== quote && /asesora|equipo|enlace|pago/i.test(t) && !/confirm/i.test(t), 90000, 'aprobación');
      await shot(cp, '01-compradora-A-pide-la-ultima-unidad');

      // ---- 2. La asesora toma el chat, busca el producto y envía el enlace. ----
      const agent = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1440, height: 900 } });
      await agent.addCookies(adminCookies);
      const nonce = (await (await agent.request.get(SITE + '/wp-admin/admin-ajax.php?action=rest-nonce')).text()).trim();
      const since = Date.now() - 10 * 60 * 1000;
      const list = await (await agent.request.get(SITE + '/wp-json/bsc-chat/v1/threads?limit=50', { headers: { 'X-WP-Nonce': nonce } })).json();
      const mine = list.items.filter((t) => t.channel === 'web' && t.state === 'waiting' && Date.parse(t.last_at) >= since).sort((x, y) => String(y.last_at).localeCompare(String(x.last_at)))[0];
      expect(mine, 'hay un hilo en espera de la clienta').toBeTruthy();
      const ap = await agent.newPage();
      ap.on('pageerror', (e) => info.annotations.push({ type: 'wp-admin', description: e.message }));
      await ap.goto(APP + mine.id);
      const detail = ap.locator('.bsc-conv__detail');
      await expect(detail).toContainText(NAME, { timeout: 30000 });
      await ap.getByRole('button', { name: 'Tomar chat' }).click();
      await detail.locator('[data-line]').first().waitFor({ timeout: 30000 });
      await ap.getByLabel('Buscar producto').fill('qa03 ' + stamp);
      await ap.getByRole('button', { name: 'Buscar' }).click();
      await ap.waitForFunction(() => { const box = document.querySelector('.bsc-conv__catalog'); return box && !/Buscando/.test(box.innerText) && box.querySelector('[data-offer], [role="alert"], [role="status"]'); }, null, { timeout: 30000 });
      await expect(ap.locator('.bsc-conv__catalog [data-offer]').first()).toBeVisible();
      await ap.getByRole('button', { name: 'Preparar enlace de pago' }).click();
      await ap.locator('[data-state="link-confirm"]').waitFor({ timeout: 30000 });
      let sent = false;
      for (let attempt = 0; attempt < 3 && !sent; attempt++) {
        await ap.getByRole('button', { name: 'Enviar enlace' }).click();
        sent = await ap.locator('[data-state="link-status"]').waitFor({ timeout: 25000 }).then(() => true, () => false);
      }
      expect(sent, 'el enlace se envió').toBe(true);
      await shot(ap, '02-asesora-envia-el-enlace');
      const linkText = await waitFor(cp, (t) => /https:\/\/bsc\.local\/bsc-compra\/[a-f0-9]{64}/.test(t), 120000, 'enlace');
      const url = linkText.match(/https:\/\/bsc\.local\/bsc-compra\/[a-f0-9]{64}/)[0];
      const token = url.split('/').pop();
      await ap.getByRole('button', { name: 'Devolver al bot' }).click();
      await ap.getByRole('button', { name: 'Confirmar' }).click();
      await expect(ap.locator('body')).toContainText('Bot activo', { timeout: 30000 });

      // ---- 3. Carrito previo: A ya tiene otro producto. El enlace pregunta, y «conservar» no toca nada. ----
      const a = await ctxA.newPage();
      a.on('pageerror', (e) => errors.push('tienda A: ' + e.message));
      await a.goto(SITE + '/?add-to-cart=' + made.other, { waitUntil: 'domcontentloaded' });
      expect(await cartRows(a)).toContain(OTHER);
      const gotoLink = async (page, link) => { const r = await page.goto(link, { waitUntil: 'domcontentloaded' }); return r.status(); };
      expect(await gotoLink(a, url)).toBe(200);
      await expect(a.locator('body')).toContainText(NAME);
      await expect(a.locator('body')).toContainText(OTHER);
      await expect(a.getByText('Combinar con mi carrito')).toBeVisible();
      await shot(a, '03-compradora-A-carrito-previo-pregunta', true);
      await a.locator('input[name="mode"][value="keep"]').check();
      const keepPost = a.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('/bsc-compra/'));
      await a.getByRole('button', { name: /Agregar a mi carrito|Acepto los cambios/ }).click();
      expect((await keepPost).status()).toBe(200);
      await expect(a.locator('body')).toContainText('Dejamos tu carrito como estaba');
      let rows = await cartRows(a);
      expect(rows).toContain(OTHER);
      expect(rows).not.toContain(NAME);
      expect(wp({ op: 'observe', stamp, main: made.main, token }).link).toBe('shared');
      await shot(a, '04-compradora-A-conserva-su-carrito', true);

      // ---- 4. Enlace caducado: respuesta genérica (404), sin pistas, y el carrito no cambia. ----
      const dead = wp({ op: 'clone_expired', stamp, token });
      expect(dead.ok).toBe(true);
      cleanup.clone = dead.id;
      const deadUrl = SITE + '/bsc-compra/' + dead.token;
      expect(await gotoLink(a, deadUrl)).toBe(404);
      await expect(a.locator('body')).toContainText('Este enlace ya no está disponible');
      const unknownStatus = await gotoLink(a, SITE + '/bsc-compra/' + crypto.randomBytes(32).toString('hex'));
      expect(unknownStatus).toBe(404);
      const unknownText = (await a.locator('body').innerText()).replace(/\s+/g, ' ');
      await gotoLink(a, deadUrl);
      expect((await a.locator('body').innerText()).replace(/\s+/g, ' ')).toBe(unknownText);
      await shot(a, '05-enlace-caducado-generico', true);
      rows = await cartRows(a);
      expect(rows).toContain(OTHER);
      expect(rows).not.toContain(NAME);

      // ---- 5. Dos compradoras, un mismo enlace, a la vez: solo una lo canjea. ----
      const ctxB = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 390, height: 844 } });
      const bPage = await login(ctxB, made.login, made.pass);
      bPage.on('pageerror', (e) => errors.push('tienda B: ' + e.message));
      expect(await gotoLink(bPage, url)).toBe(200);
      await expect(bPage.locator('body')).toContainText(NAME);
      expect(await gotoLink(a, url)).toBe(200);
      await a.locator('input[name="mode"][value="merge"]').check();
      await shot(bPage, '06-compradora-B-ve-el-mismo-enlace', true);
      const postOf = (page) => page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('/bsc-compra/'));
      const click = async (page) => { const waiting = postOf(page); await page.getByRole('button', { name: /Agregar a mi carrito|Acepto los cambios/ }).click(); return waiting; };
      const [ra, rb] = await Promise.all([click(a), click(bPage)]);
      const statuses = [ra.status(), rb.status()].sort();
      expect(statuses, 'un canje (303 al pago) y un rechazo genérico (404)').toEqual([303, 404]);
      const winner = ra.status() === 303 ? 'A' : 'B';
      const loserPage = winner === 'A' ? bPage : a;
      await expect(loserPage.locator('body')).toContainText('Este enlace ya no está disponible');
      await a.waitForTimeout(1500);
      await shot(winner === 'A' ? a : bPage, '07-ganadora-' + winner + '-llega-al-pago', true);
      await shot(loserPage, '08-perdedora-' + (winner === 'A' ? 'B' : 'A') + '-rechazo-generico', true);
      const rowsA = await cartRows(a);
      const rowsB = await cartRows(bPage);
      expect(rowsA).toContain(OTHER); // el carrito previo de A se conserva gane quien gane
      expect(rowsA.includes(NAME)).toBe(winner === 'A');
      expect(rowsB.includes(NAME)).toBe(winner === 'B');
      expect(wp({ op: 'observe', stamp, main: made.main, token }).link).toBe('applied');

      // Tras «Devolver al bot» el asistente solo vuelve a hablar cuando la clienta escribe (y su hilo pasa a ser el más reciente).
      const spoken = (await bubbles(cp)).length;
      await say(cp, 'Hola');
      await expect.poll(async () => (await bubbles(cp)).length, { timeout: 90000, intervals: [1500] }).toBeGreaterThanOrEqual(spoken + 2);

      // ---- 6. Pedido y pago simulado de la compra (evento sintético, sin Wompi): la última unidad se agota. ----
      const order = jsonOf(demo('pedido'));
      expect(order.pedido).toBeGreaterThan(0);
      const num = '#' + order.pedido;
      const before = wp({ op: 'observe', stamp, main: made.main });
      expect(before.orders).toContain(order.pedido);
      const paid = jsonOf(demo('pagar', order.pedido));
      expect(paid.resultado).toBe('aprobado');
      await waitFor(cp, (t) => t.includes('quedó confirmado') && t.includes(num), 120000, 'aviso de pago');
      await shot(cp, '09-compradora-A-pago-confirmado');
      const after = wp({ op: 'observe', stamp, main: made.main });
      info.annotations.push({ type: 'stock', description: 'unidades antes del pago: ' + before.stock + ' (' + before.status + '); después: ' + after.stock + ' (' + after.status + ')' });
      expect(after.stock).toBe(0);
      expect(after.status).toBe('outofstock');
      // Repetir el pago no cobra ni avisa dos veces.
      const again = jsonOf(demo('pagar', order.pedido));
      expect(again.resultado).toBe('aprobado');
      const confirmations = (await bubbles(cp)).filter((t) => t.includes('quedó confirmado') && t.includes(num)).length;
      expect(confirmations).toBe(1);
      expect(wp({ op: 'observe', stamp, main: made.main }).stock).toBe(0);

      // ---- 7. La compradora que no ganó el enlace ya no puede llevarse la unidad que se vendió. ----
      const late = winner === 'A' ? bPage : a;
      await late.goto(SITE + '/?add-to-cart=' + made.main, { waitUntil: 'domcontentloaded' });
      const cartLate = await cartRows(late);
      expect(cartLate.includes(NAME)).toBe(false);
      await shot(late, '10-sin-unidades-para-la-segunda-compradora', true);

      // ---- 8. Guía de despacho y aviso a la clienta. ----
      demo('guia', order.pedido);
      await waitFor(cp, (t) => t.includes('ya tiene guía') && t.includes(num), 120000, 'aviso de guía');
      await shot(cp, '11-compradora-A-guia');
      const guides = (await bubbles(cp)).filter((t) => t.includes('ya tiene guía') && t.includes(num)).length;
      expect(guides).toBe(1);
    } finally {
      await browser.close();
      try {
        const done = wp(cleanup);
        info.annotations.push({ type: 'limpieza', description: JSON.stringify(done) });
        expect(done.kept, 'ningún pedido ajeno a la prueba se tocó').toEqual([]);
      } finally {
        if (helperDir) fs.rmSync(helperDir, { recursive: true, force: true });
      }
    }
    expect(errors).toEqual([]);
    expect(info.annotations.filter((a) => a.type === 'wp-admin' && /bsc|chat/i.test(a.description))).toEqual([]);
  });
});
