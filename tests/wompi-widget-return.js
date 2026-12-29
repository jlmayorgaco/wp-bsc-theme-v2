// Run: PHP_BIN=/path/to/php node --test tests/wompi-widget-return.js
// Executes the PHP-generated widget script with an isolated browser and gateway.
const { execFileSync } = require('node:child_process');
const { test } = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const path = require('node:path');

const script = execFileSync(process.env.PHP_BIN || 'php', [
  '-n', path.join(__dirname, 'order-payment-status.php'), '--widget-script',
], { encoding: 'utf8' });

function openWidget({ failFirstOpen = false, missing = false, failConstructor = false, blocked = false } = {}) {
  const callbacks = [];
  let openAttempts = 0;
  const buttonEvents = {};
  const button = { addEventListener: (name, callback) => { buttonEvents[name] = callback; } };
  const status = { dataset: {} };
  const states = [];
  const scripts = [];
  let timeout;
  const paymentUrl = 'https://shop.example.test/checkout/order-pay/69087/?key=test';
  const window = {
    setTimeout: fn => { timeout = fn; },
    clearTimeout: () => { timeout = null; },
    location: { href: paymentUrl },
    bscWompiData: {
      reference: '69087',
      redirectUrl: 'https://shop.example.test/checkout/order-received/69087/?key=test',
      statusUrl: 'https://shop.example.test/checkout/order-received/69087/?key=test&bsc_wompi_check=1',
    },
    WidgetCheckout: function (options) {
      if (failConstructor) throw new Error('Constructor failed');
      assert.equal(options.reference, '69087');
      this.open = callback => {
        openAttempts += 1;
        if (failFirstOpen && openAttempts === 1) throw new Error('Temporary widget error');
        callbacks.push(callback);
      };
    },
  };
  const document = {
    readyState: 'complete',
    querySelectorAll: () => [button],
    getElementById: () => status,
    createElement: () => ({ remove() { this.removed = true; } }),
    head: { appendChild: tag => {
      if (blocked) throw new Error('Script injection blocked');
      scripts.push(tag);
    } },
    dispatchEvent: event => states.push(event.detail.state),
  };
  const widget = window.WidgetCheckout;
  if (missing) delete window.WidgetCheckout;
  vm.runInNewContext(script, { window, document, URL, CustomEvent });
  return { window, callbacks, buttonEvents, paymentUrl, status, button, scripts, states, widget, expire: () => timeout() };
}

test('loading failures provide a working retry, ignoring late loads from earlier attempts', () => {
  for (const reason of ['timeout', 'load_error', 'unavailable']) {
    const ui = openWidget({ missing: true });
    assert.equal(ui.button.disabled, true);
    const stale = ui.scripts[0].onload;
    assert.equal(ui.scripts[0].src, 'https://checkout.wompi.co/widget.js');
    if (reason === 'timeout') ui.expire();
    if (reason === 'load_error') ui.scripts[0].onerror();
    if (reason === 'unavailable') stale();
    assert.equal(ui.button.disabled, false);
    assert.equal(ui.status.dataset.state, reason);
    assert.match(ui.status.textContent, /reintenta/);
    ui.buttonEvents.click({ preventDefault() {} });
    assert.equal(ui.scripts.length, 2);
    ui.window.WidgetCheckout = ui.widget;
    stale();
    assert.equal(ui.callbacks.length, 0);
    ui.scripts[1].onload();
    assert.equal(ui.callbacks.length, 1);
    assert.deepEqual(ui.states, ['loading', reason, 'loading', 'opening', 'waiting']);
  }
});

test('a broken constructor gives the customer a visible error', () => {
  const ui = openWidget({ failConstructor: true });
  assert.equal(ui.button.disabled, false);
  assert.match(ui.status.textContent, /reintentar/);
  assert.equal(ui.status.dataset.state, 'open_error');
});

test('a blocked script insertion leaves the same order available for retry', () => {
  const ui = openWidget({ missing: true, blocked: true });
  assert.equal(ui.status.dataset.state, 'load_error');
  assert.equal(ui.button.disabled, false);
  assert.equal(ui.callbacks.length, 0);
  ui.window.WidgetCheckout = ui.widget;
  ui.buttonEvents.click({ preventDefault() {} });
  assert.equal(ui.callbacks.length, 1);
});

test('a silent widget offers a status check instead of launching a second payment', () => {
  const ui = openWidget();
  ui.expire();
  assert.equal(ui.status.dataset.state, 'check_status');
  assert.equal(ui.button.disabled, false);
  assert.match(ui.button.textContent, /Consultar estado/);
  ui.buttonEvents.click({ preventDefault() {} });
  assert.equal(ui.window.location.href, ui.window.bscWompiData.statusUrl);
  assert.equal(ui.callbacks.length, 1);
});

test('a late widget callback overrides the status option and keeps payment locked', () => {
  const ui = openWidget();
  ui.expire();
  ui.callbacks[0]({ transaction: { id: 'late' } });
  ui.buttonEvents.click({ preventDefault() {} });
  assert.equal(new URL(ui.window.location.href).searchParams.get('bsc_wompi_transaction_id'), 'late');
  assert.equal(ui.button.disabled, true);
  assert.equal(ui.callbacks.length, 1);
});

test('a delayed payment callback locks further attempts until the server verifies the transaction', () => {
  const ui = openWidget();
  ui.callbacks[0]({ transaction: { id: 'verified-on-server' } });
  ui.callbacks[0](null);
  ui.buttonEvents.click({ preventDefault() {} });
  assert.equal(ui.callbacks.length, 1);
  assert.equal(ui.status.dataset.state, 'return');
  assert.equal(ui.button.disabled, true);
});

test('closing without a transaction stays on payment and permits retry of the same order', () => {
  for (const result of [undefined, null, {}, { transaction: null }, { transaction: {} }]) {
    const ui = openWidget();
    assert.equal(ui.callbacks.length, 1);
    ui.callbacks[0](result);
    assert.equal(ui.window.location.href, ui.paymentUrl);
    ui.buttonEvents.click({ preventDefault() {} });
    assert.equal(ui.callbacks.length, 2);
    assert.equal(ui.window.location.href, ui.paymentUrl);
  }
});

test('real transactions retain the order key and send their ID to server verification', () => {
  for (const status of ['APPROVED', 'PENDING', 'DECLINED']) {
    const ui = openWidget();
    ui.callbacks[0]({ transaction: { id: 'test-transaction', status } });
    const target = new URL(ui.window.location.href);
    assert.equal(target.pathname, '/checkout/order-received/69087/');
    assert.equal(target.searchParams.get('key'), 'test');
    assert.equal(target.searchParams.get('bsc_wompi_return'), '1');
    assert.equal(target.searchParams.get('bsc_wompi_transaction_id'), 'test-transaction');
    assert.equal(target.searchParams.get('bsc_wompi_status'), status);
  }
});

test('repeated clicks do not open overlapping payment widgets', () => {
  const ui = openWidget();
  ui.buttonEvents.click({ preventDefault() {} });
  ui.buttonEvents.click({ preventDefault() {} });
  assert.equal(ui.callbacks.length, 1);
  ui.callbacks[0](null);
  ui.buttonEvents.click({ preventDefault() {} });
  assert.equal(ui.callbacks.length, 2);
});

test('the callback cannot replace the configured order return URL', () => {
  const ui = openWidget();
  ui.callbacks[0]({ transaction: {
    id: 'test-transaction', status: 'APPROVED', redirectUrl: 'https://other.example.test/',
  } });
  const target = new URL(ui.window.location.href);
  assert.equal(target.origin, 'https://shop.example.test');
  assert.equal(target.pathname, '/checkout/order-received/69087/');
  assert.equal(target.searchParams.get('key'), 'test');
});

test('a widget error releases the button for another attempt', () => {
  const ui = openWidget({ failFirstOpen: true });
  assert.equal(ui.callbacks.length, 0);
  ui.buttonEvents.click({ preventDefault() {} });
  assert.equal(ui.callbacks.length, 1);
});
