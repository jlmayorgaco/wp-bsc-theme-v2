// WEB-11: the product-page quote removes the previous answer before every
// request or destination change, and a failure leaves a retry button.
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '..', 'js', 'shipping-quote.js'), 'utf8');

function element(tag, props = {}) {
  const listeners = {};
  const classes = new Set();
  const node = {
    tagName: tag, hidden: false, disabled: false, textContent: '', value: '', children: [], attributes: {},
    classList: {
      toggle: (name, on) => (on ? classes.add(name) : classes.delete(name)),
      remove: name => classes.delete(name),
      contains: name => classes.has(name),
    },
    addEventListener: (type, fn) => { listeners[type] = fn; },
    dispatch: (type, event = {}) => listeners[type]({ preventDefault() {}, ...event }),
    replaceChildren: (...kids) => { node.children = kids; },
    setAttribute: (name, value) => { node.attributes[name] = value; },
    removeAttribute: name => { delete node.attributes[name]; },
    focus() {},
    get text() { return node.children.map(kid => kid.textContent).join(' '); },
    ...props,
  };
  return node;
}

function setup(responses) {
  const select = element('select');
  const button = element('button', { textContent: 'Calcular' });
  const result = element('div', { hidden: true });
  const form = element('form', {
    querySelector: selector => ({
      'select[name="bsc_quote_state"]': select,
      '.bsc-shipping-quote__submit': button,
      '.bsc-shipping-quote__result': result,
    })[selector],
  });
  const seen = [];
  const context = {
    window: { bsc_ajax: { ajax_url: '/wp-admin/admin-ajax.php', nonce: 'n' } },
    document: {
      querySelectorAll: () => [form],
      createElement: tag => element(tag),
    },
    FormData: class { constructor() { this.data = {}; } set(k, v) { this.data[k] = v; } },
    fetch: async (_url, options) => {
      seen.push({ options, hiddenAtRequest: result.hidden, childrenAtRequest: result.children.length });
      const next = await responses.shift();
      if (next instanceof Error) throw next;
      return { ok: next.ok !== false, json: async () => next.body };
    },
  };
  vm.runInNewContext(source, context);
  return { select, button, result, form, seen };
}

const flush = () => new Promise(resolve => setImmediate(resolve));

test('a failed quote removes the previous answer and allows a retry', async () => {
  const ui = setup([
    { body: { success: true, data: { lines: ['Bogotá y Cundinamarca: Envío $10.000 COP'] } } },
    new Error('offline'),
    { body: { success: true, data: { lines: ['Bogotá y Cundinamarca: Envío $10.000 COP'] } } },
  ]);
  ui.select.value = 'Cundinamarca';
  await ui.form.dispatch('submit');
  await flush();
  assert.match(ui.result.text, /10\.000/);
  assert.equal(ui.result.hidden, false);

  await ui.form.dispatch('submit');
  await flush();
  assert.equal(ui.seen[1].childrenAtRequest, 0, 'previous amount removed before the request');
  assert.equal(ui.seen[1].hiddenAtRequest, true);
  assert.doesNotMatch(ui.result.text, /10\.000/);
  assert.ok(ui.result.classList.contains('is-error'));
  assert.equal(ui.button.disabled, false);
  assert.equal(ui.button.textContent, 'Reintentar');

  await ui.form.dispatch('submit');
  await flush();
  assert.match(ui.result.text, /10\.000/);
  assert.equal(ui.button.textContent, 'Calcular');
});

test('a server error shows its message without an amount', async () => {
  const ui = setup([{ ok: false, body: { success: false, data: { message: 'No pudimos calcular el envío a este destino.' } } }]);
  ui.select.value = 'Antioquia';
  await ui.form.dispatch('submit');
  await flush();
  assert.equal(ui.result.text, 'No pudimos calcular el envío a este destino.');
});

test('changing the department removes the previous answer and ignores a late reply', async () => {
  let release;
  const late = new Promise(resolve => { release = resolve; });
  const ui = setup([
    { body: { success: true, data: { lines: ['Bogotá y Cundinamarca: Envío $10.000 COP'] } } },
    late,
  ]);
  ui.select.value = 'Cundinamarca';
  await ui.form.dispatch('submit');
  await flush();
  assert.match(ui.result.text, /10\.000/);
  ui.select.value = 'Antioquia';
  ui.form.dispatch('submit');
  ui.select.value = 'San Andres y Providencia';
  ui.select.dispatch('change');
  assert.equal(ui.result.hidden, true);
  assert.equal(ui.result.children.length, 0);
  assert.equal(ui.button.disabled, false);
  release({ body: { success: true, data: { lines: ['Resto del país: Envío $18.000 COP'] } } });
  await flush();
  await flush();
  assert.equal(ui.result.children.length, 0, 'late answer for the old department is ignored');
});

test('no request without a department', async () => {
  const ui = setup([]);
  await ui.form.dispatch('submit');
  assert.equal(ui.seen.length, 0);
  assert.match(ui.result.text, /departamento/);
});
