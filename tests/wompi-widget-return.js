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

function openWidget({ popupBlocked = false, failFirstOpen = false, missing = false, failConstructor = false, blocked = false, control, respond } = {}) {
  const callbacks = [];
  let openAttempts = 0;
  const buttonEvents = {};
  const pageEvents = {};
  const webEvents = {};
  const web = { hidden: true, querySelector: () => ({ addEventListener: (name, fn) => { webEvents[name] = fn; } }) };
  const button = { addEventListener: (name, callback) => { buttonEvents[name] = callback; } };
  const status = { dataset: {} };
  const review = { hidden: true };
  const help = { hidden: true };
  const states = [];
  const scripts = [];
  let timeout;
  const paymentUrl = 'https://shop.example.test/checkout/order-pay/69087/?key=test';
  const window = {
    fetch: respond,
    addEventListener: (name, fn) => { pageEvents[name] = fn; },
    setTimeout: fn => { timeout = fn; },
    clearTimeout: () => { timeout = null; },
    location: { href: paymentUrl },
    bscWompiData: {
      control,
      reference: '69087',
      currency: 'COP',
      publicKey: 'pub_test_fixture',
      amountInCents: 8890000,
      signature: 'fixture-signature',
      redirectUrl: 'https://shop.example.test/checkout/order-received/69087/?key=test',
      statusUrl: 'https://shop.example.test/checkout/order-received/69087/?key=test&bsc_wompi_check=1',
    },
    WidgetCheckout: function (options) {
      if (failConstructor) throw new Error('Constructor failed');
      assert.equal(options.reference, '69087');
      this.open = callback => {
        openAttempts += 1;
        if (failFirstOpen && openAttempts === 1) throw new Error('Temporary widget error');
        if (popupBlocked && openAttempts === 1) throw Object.assign(new Error('Popup blocked'), { name: 'NotAllowedError' });
        callbacks.push(callback);
      };
    },
  };
  const document = {
    readyState: 'complete',
    querySelectorAll: () => [button],
    getElementById: id => id === 'bsc-wompi-web' ? web : id === 'bsc-wompi-review' ? review : id === 'bsc-wompi-help' ? help : status,
    createElement: () => ({ remove() { this.removed = true; } }),
    head: { appendChild: tag => {
      if (blocked) throw new Error('Script injection blocked');
      scripts.push(tag);
    } },
    dispatchEvent: event => states.push(event.detail.state),
  };
  const widget = window.WidgetCheckout;
  if (missing) delete window.WidgetCheckout;
  vm.runInNewContext(script, { window, document, URL, URLSearchParams, CustomEvent });
  return { window, callbacks, buttonEvents, web, webEvents, pageEvents, paymentUrl, status, review, help, button, scripts, states, widget, expire: () => timeout() };
}

const guard = { url: '/admin-ajax.php', page: 1000, nonce: 'one-order', retry: true, measure: false };
const flush = () => new Promise(resolve => setImmediate(resolve));
const reply = state => ({ json: async () => ({ success: true, data: { state } }) });
const clickPay = ui => ui.buttonEvents.click({ preventDefault() {} });

test('a retry requires an explicit click and one authorization even after double clicks', async () => {
  const calls = [];
  const ui = openWidget({ control: guard, respond: async (url, opts) => {
    calls.push([url, Object.fromEntries(opts.body), opts.referrerPolicy]);
    return reply('ok');
  } });
  assert.equal(calls.length, 0);
  clickPay(ui);
  clickPay(ui);
  assert.equal(ui.callbacks.length, 0);
  await flush();
  assert.equal(ui.callbacks.length, 1);
  assert.deepEqual(calls, [[guard.url, {
    action: 'bsc_wompi_control', order: '69087', nonce: guard.nonce, page: '1000', seq: '1', step: 'launch',
  }, 'no-referrer']]);
});

test('failed authorization or a late response offers status only on both payment paths', async () => {
  for (const missing of [false, true]) {
    for (const outcome of ['hold', 'busy', 'outage', 'late']) {
      const ui = openWidget({ missing, control: { ...guard, retry: false }, respond: async () => {
        if (outcome === 'outage') throw new Error('Offline');
        return reply(outcome === 'late' ? 'ok' : outcome);
      } });
      if (missing) {
        ui.scripts[0].onerror();
        ui.webEvents.click();
      }
      if (outcome === 'late') ui.expire();
      await flush();
      assert.equal(ui.window.location.href, ui.paymentUrl);
      assert.equal(ui.callbacks.length, 0);
      assert.equal(ui.status.dataset.state, 'check_status');
      clickPay(ui);
      assert.equal(ui.window.location.href, ui.window.bscWompiData.statusUrl);
    }
  }
});

test('opted-in browser events include only fixed stages and controls', async () => {
  const calls = [];
  const ui = openWidget({ control: { ...guard, retry: false, measure: true }, respond: async (url, opts) => {
    calls.push(Object.fromEntries(opts.body));
    return reply('ok');
  } });
  await flush();
  ui.callbacks[0]({ transaction: { id: 'must-stay-private', status: 'APPROVED' } });
  assert.deepEqual(calls.map(x => x.step), ['launch', 'opening', 'waiting', 'return']);
  assert.deepEqual(calls.map(x => x.seq), ['1', '2', '3', '4']);
  assert.doesNotMatch(JSON.stringify(calls), /must-stay-private|APPROVED|key=|signature|8890000/);
});

test('blocked CDN offers a same-tab checkout for this signed order only, then locks until status is checked', () => {
  const ui = openWidget({ missing: true });
  assert.equal(ui.web.hidden, true);
  const late = ui.scripts[0].onload;
  ui.scripts[0].onerror();
  assert.equal(ui.web.hidden, false);
  ui.webEvents.click();
  const target = new URL(ui.window.location.href);
  assert.equal(target.origin + target.pathname, 'https://checkout.wompi.co/p/');
  assert.deepEqual(Object.fromEntries(target.searchParams), {
    'public-key': 'pub_test_fixture', currency: 'COP', 'amount-in-cents': '8890000',
    reference: '69087', 'signature:integrity': 'fixture-signature',
    'redirect-url': ui.window.bscWompiData.redirectUrl,
  });
  ui.window.WidgetCheckout = ui.widget;
  late();
  ui.buttonEvents.click({ preventDefault() {} });
  assert.equal(ui.callbacks.length, 0);
  assert.equal(ui.web.hidden, true);
  ui.pageEvents.pageshow({ persisted: true });
  ui.buttonEvents.click({ preventDefault() {} });
  assert.equal(ui.window.location.href, ui.window.bscWompiData.statusUrl);
});

test('a widget already in progress or closed does not offer a parallel web checkout', () => {
  const ui = openWidget();
  assert.equal(ui.web.hidden, true);
  ui.webEvents.click();
  ui.callbacks[0](null);
  delete ui.window.WidgetCheckout;
  ui.buttonEvents.click({ preventDefault() {} });
  ui.expire();
  assert.equal(ui.web.hidden, true);
  ui.webEvents.click();
  assert.equal(ui.window.location.href, ui.paymentUrl);
});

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
    assert.equal(ui.web.hidden, false);
    assert.match(ui.status.textContent, /reintenta/);
    ui.buttonEvents.click({ preventDefault() {} });
    assert.equal(ui.web.hidden, true);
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
    assert.equal(ui.review.hidden, false);
    assert.match(ui.status.textContent, /consulta el estado/);
    assert.equal(ui.window.location.href, ui.paymentUrl);
    ui.buttonEvents.click({ preventDefault() {} });
    assert.equal(ui.callbacks.length, 2);
    assert.equal(ui.review.hidden, true);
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

test('every failure to open offers the WhatsApp payment link, hidden again while retrying', () => {
  for (const reason of ['timeout', 'load_error', 'unavailable']) {
    const ui = openWidget({ missing: true });
    assert.equal(ui.help.hidden, true);
    if (reason === 'timeout') ui.expire();
    if (reason === 'load_error') ui.scripts[0].onerror();
    if (reason === 'unavailable') ui.scripts[0].onload();
    assert.equal(ui.help.hidden, false);
    clickPay(ui);
    assert.equal(ui.help.hidden, true);
  }
  const silent = openWidget();
  assert.equal(silent.help.hidden, true);
  silent.expire();
  assert.equal(silent.help.hidden, false);
  const closed = openWidget();
  closed.callbacks[0](null);
  assert.equal(closed.help.hidden, false);
  const paid = openWidget();
  paid.callbacks[0]({ transaction: { id: 'ok' } });
  assert.equal(paid.help.hidden, true);
});

test('a blocked payment window shows a retry on the same order and the WhatsApp exit', async () => {
  const calls = [];
  const ui = openWidget({ popupBlocked: true, control: { ...guard, retry: false }, respond: async (url, opts) => {
    calls.push(Object.fromEntries(opts.body));
    return reply('ok');
  } });
  await flush();
  assert.equal(ui.status.dataset.state, 'open_error');
  assert.equal(ui.button.disabled, false);
  assert.match(ui.button.textContent, /Reintentar pago/);
  assert.equal(ui.help.hidden, false);
  clickPay(ui);
  clickPay(ui);
  await flush();
  assert.equal(ui.callbacks.length, 1);
  assert.deepEqual(calls.map(x => [x.step, x.order]), [['launch', '69087'], ['launch', '69087']]);
});

test('without analytics consent only fixed failure states are sent, and only when counting is enabled', async () => {
  for (const count of [false, true]) {
    const calls = [];
    const ui = openWidget({ missing: true, control: { ...guard, retry: false, count }, respond: async (url, opts) => {
      calls.push(Object.fromEntries(opts.body));
      return reply('ok');
    } });
    ui.scripts[0].onerror();
    ui.window.WidgetCheckout = ui.widget;
    clickPay(ui);
    await flush();
    ui.callbacks[0](null);
    await flush();
    assert.deepEqual(calls.map(x => x.step), count ? ['load_error', 'launch'] : ['launch']);
    for (const call of calls) {
      assert.deepEqual(Object.keys(call).sort(), ['action', 'nonce', 'order', 'page', 'seq', 'step']);
    }
    assert.doesNotMatch(JSON.stringify(calls), /key=|signature|8890000|pub_test/);
  }
});
