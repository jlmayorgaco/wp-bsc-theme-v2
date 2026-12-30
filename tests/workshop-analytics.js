const assert = require('node:assert/strict');
const fs = require('node:fs');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(require.resolve('../plugins/talleres/analytics.js'), 'utf8');
const lead = { event: 'generate_lead', data: { workshop_id: '345', lead_source: 'workshop_waitlist' }, ga: true, meta: true };

function visit({ receipt, consent = true, enabled = true } = {}) {
  const meta = [], ga = [], handlers = {};
  const input = { value: 'morning', matches: () => true };
  const form = {
    elements: { workshop: { value: '345' } },
    addEventListener(event, fn) { handlers[event] = fn; },
    querySelector: () => input,
  };
  let removed = 0;
  const document = {
    cookie: consent ? 'session=abc; bsc_meta_consent=granted' : 'bsc_meta_consent=denied',
    querySelectorAll: () => [form],
    getElementById: () => receipt && { textContent: JSON.stringify(receipt), remove() { removed++; } },
  };
  const window = {
    bsc_analytics: { meta_tracking: enabled ? '1' : '0' },
    fbq: (...args) => meta.push(args),
    bscPushEcommerceEvent: (...args) => { if (consent) ga.push(args); },
  };
  vm.runInNewContext(source, { document, window });
  if (receipt) assert.equal(removed, 1);
  return { ga, meta, handlers, input };
}

test('A confirmed waitlist receipt sends the expected fields to each platform', () => {
  const { ga, meta } = visit({ receipt: lead });
  assert.deepEqual(JSON.parse(JSON.stringify(ga)), [['generate_lead', lead.data]]);
  assert.deepEqual(JSON.parse(JSON.stringify(meta)), [['track', 'Lead', lead.data]]);
});

test('Respect consent at submission and after redirect, and the Meta setting', () => {
  for (const opts of [{ receipt: { ...lead, ga: false, meta: false } }, { receipt: lead, consent: false }, {}]) {
    const { ga, meta } = visit(opts);
    assert.equal(ga.length + meta.length, 0);
  }
  assert.equal(visit({ receipt: lead, enabled: false }).meta.length, 0);
  assert.equal(visit({ receipt: { ...lead, meta: false } }).ga.length, 1);
  assert.equal(visit({ receipt: { ...lead, ga: false } }).meta.length, 1);
});

test('Click, change and submit count one selection per slot change', () => {
  const { ga, meta, handlers, input } = visit();
  handlers.click({ target: input });
  handlers.change({ target: input });
  handlers.submit();
  input.value = 'afternoon';
  handlers.change({ target: input });
  handlers.submit();
  assert.deepEqual(ga.map(e => e[1].slot_id), ['morning', 'afternoon']);
  assert.deepEqual(meta.map(e => e[1]), ['WorkshopSlotSelected', 'WorkshopSlotSelected']);
});

test('Selecting the default time works and the native cart event is not duplicated on Meta', () => {
  const { ga, meta, handlers } = visit({ receipt: { ...lead, event: 'add_to_cart' } });
  assert.equal(meta.length, 0);
  handlers.submit();
  assert.deepEqual(ga.map(e => e[0]), ['add_to_cart', 'workshop_select_slot']);
});
