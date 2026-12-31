// WEB-04: the real payment controls and widget script, in a phone viewport, with a simulated Wompi.
// No WordPress, no provider and no payment. Every request is answered locally or blocked.
const { test, expect } = require('@playwright/test');
const { execFileSync } = require('node:child_process');
const path = require('node:path');

const helper = path.join(__dirname, '..', '..', 'order-payment-status.php');
const php = flag => execFileSync(process.env.PHP_BIN || 'php', ['-n', helper, flag], { encoding: 'utf8' });
const script = php('--widget-script');
const markup = php('--receipt-markup');

const ORIGIN = 'https://shop.example.test';
const PAY = ORIGIN + '/checkout/order-pay/69087/?key=test';
const STATUS = ORIGIN + '/checkout/order-received/69087/?key=test&bsc_wompi_check=1';

// The fake widget opens only what each case asks for. It never reaches checkout.wompi.co.
const widget = mode => `window.__opens = 0;
window.WidgetCheckout = function () {
  this.open = function (callback) {
    window.__opens += 1;
    window.__close = callback;
    if (${JSON.stringify(mode)} === 'blocked' && window.__opens === 1) throw new Error('Popup blocked');
  };
};`;

test.use({ viewport: { width: 390, height: 844 } });

async function openPayment(page, { widgetJs, retry = false, count = true } = {}) {
  const signals = [];
  let held;
  await page.route('**/*', route => route.abort());
  await page.route(ORIGIN + '/checkout/order-received/**', route => route.fulfill({ contentType: 'text/html', body: '<p>Estado del pedido</p>' }));
  await page.route(ORIGIN + '/wp-admin/admin-ajax.php', route => {
    const body = Object.fromEntries(new URLSearchParams(route.request().postData() || ''));
    signals.push(body);
    route.fulfill({ contentType: 'application/json', body: JSON.stringify(
      'launch' === body.step ? { success: true, data: { state: 'ok' } } : { success: true },
    ) });
  });
  await page.route('https://checkout.wompi.co/widget.js', route => {
    if (widgetJs === 'hang') { held = route; return; }
    if (!widgetJs) return route.abort('blockedbyclient');
    return route.fulfill({ contentType: 'application/javascript', body: widget(widgetJs) });
  });
  const data = {
    currency: 'COP', amountInCents: 8890000, reference: '69087', publicKey: 'pub_test_fixture',
    signature: 'fixture-signature', statusUrl: STATUS, checkoutBaseUrl: 'https://checkout.wompi.co',
    redirectUrl: ORIGIN + '/checkout/order-received/69087/?key=test&bsc_wompi_return=1',
    control: { url: ORIGIN + '/wp-admin/admin-ajax.php', nonce: 'one-order', page: Math.floor(Date.now() / 1000), retry, measure: false, count },
  };
  await page.route(PAY, route => route.fulfill({ contentType: 'text/html; charset=utf-8', body: `<!doctype html><html lang="es"><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1"><main>${markup}</main>
<script>window.bscWompiData = ${JSON.stringify(data)};</script><script>${script}</script></html>` }));
  await page.clock.install();
  await page.goto(PAY, { waitUntil: 'domcontentloaded' });
  return { signals, held: () => held, ui: {
    status: page.locator('#bsc-wompi-status'),
    pay: page.locator('[data-bsc-wompi-open]'),
    help: page.locator('#bsc-wompi-help a'),
    web: page.locator('#bsc-wompi-web button'),
  } };
}

const steps = signals => signals.map(s => s.step);

async function expectExit(ui) {
  await expect(ui.help).toBeVisible();
  await expect(ui.help).toHaveAttribute('href', /api\.whatsapp\.com\/send\?.*Pedido%20%2369087/);
  await expect(ui.pay).toBeInViewport();
}

test('script bloqueado: mensaje, reintento y WhatsApp sobre el mismo pedido', async ({ page }) => {
  const { signals, ui } = await openPayment(page);
  await expect(ui.status).toHaveText(/No pudimos conectar con Wompi/);
  await expect(ui.pay).toBeEnabled();
  await expect(ui.pay).toHaveText('Reintentar pago');
  await expect(ui.web).toBeVisible();
  await expectExit(ui);
  expect(steps(signals)).toEqual(['load_error']);
  for (const signal of signals) {
    expect(Object.keys(signal).sort()).toEqual(['action', 'nonce', 'order', 'page', 'seq', 'step']);
  }
  await page.unroute('https://checkout.wompi.co/widget.js');
  await page.route('https://checkout.wompi.co/widget.js', route => route.fulfill({ contentType: 'application/javascript', body: widget('open') }));
  await ui.pay.tap();
  await expect.poll(() => page.evaluate(() => window.__opens)).toBe(1);
  await expect(page.locator('#bsc-wompi-help')).toBeHidden();
  expect(steps(signals)).toEqual(['load_error', 'launch']);
});

test('red lenta: a los 15 s ofrece reintentar y una carga tardía no abre un pago', async ({ page }) => {
  const { signals, ui, held } = await openPayment(page, { widgetJs: 'hang' });
  await expect(ui.pay).toBeDisabled();
  await page.clock.runFor(15000);
  await expect(ui.status).toHaveText(/reintenta aquí sin crear otro pedido/);
  await expectExit(ui);
  await held()?.fulfill({ contentType: 'application/javascript', body: widget('open') }).catch(() => {});
  expect(await page.evaluate(() => window.__opens || 0)).toBe(0);
  expect(steps(signals)).toEqual(['timeout']);
});

test('ventana bloqueada: el doble toque en reintentar abre un solo pago', async ({ page }) => {
  const { signals, ui } = await openPayment(page, { widgetJs: 'blocked' });
  await expect(ui.status).toHaveText(/No pudimos abrir Wompi/);
  await expectExit(ui);
  await ui.pay.tap();
  await ui.pay.tap({ force: true });
  await expect.poll(() => page.evaluate(() => window.__opens)).toBe(2);
  await expect(ui.pay).toBeDisabled();
  expect(steps(signals)).toEqual(['launch', 'open_error', 'launch']);
});

test('doble toque en Pagar: una sola autorización y un solo widget', async ({ page }) => {
  const { signals, ui } = await openPayment(page, { widgetJs: 'open', retry: true });
  await expect(ui.pay).toHaveText('Continuar con mi pedido');
  await ui.pay.tap();
  await ui.pay.tap({ force: true });
  await expect.poll(() => page.evaluate(() => window.__opens)).toBe(1);
  expect(steps(signals)).toEqual(['launch']);
  await page.evaluate(() => window.__close(null));
  await expect(ui.status).toHaveText(/se cerró sin confirmar el pago/);
  await expect(page.locator('#bsc-wompi-review')).toBeVisible();
  await expectExit(ui);
});

test('estado desconocido: Wompi no responde y se consulta el pedido en vez de cobrar otra vez', async ({ page }) => {
  const { signals, ui } = await openPayment(page, { widgetJs: 'open' });
  await expect.poll(() => page.evaluate(() => window.__opens)).toBe(1);
  await page.clock.runFor(20000);
  await expect(ui.pay).toHaveText('Consultar estado del pedido');
  await expectExit(ui);
  await ui.pay.tap();
  await expect(page).toHaveURL(STATUS);
  expect(steps(signals)).toEqual(['launch', 'check_status']);
});

test('con el conteo apagado no se envía ninguna señal sin consentimiento', async ({ page }) => {
  const { signals, ui } = await openPayment(page, { count: false });
  await expect(ui.status).toHaveText(/No pudimos conectar con Wompi/);
  await expectExit(ui);
  expect(signals).toEqual([]);
});
