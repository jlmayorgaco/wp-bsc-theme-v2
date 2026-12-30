'use strict';
const {test} = require('node:test');
const assert = require('node:assert/strict');
const {transition,permitted,record} = require('../tools/bsc-storefront-probe.cjs');
const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const live = 'https://bubblesskincare.com';
const local = 'http://127.0.0.1:18717';

test('sold out samples neither raise nor resolve an incident, only transitions notify operations', t=>{
  const dir = fs.mkdtempSync(path.join(os.tmpdir(),'bsc-probe-'));
  const file = path.join(dir,'state.json');
  t.after(()=>{ fs.unlinkSync(file); fs.unlinkSync(file+'.events.ndjson'); fs.rmdirSync(dir); });
  const outcomes = ['stock','stock','shipping','shipping','stock','payment',null,null];
  const signals = outcomes.map(f=>record('local',file,f).signal);
  assert.deepEqual(signals,[null,null,null,'alert',null,null,'recovered',null]);
  const events = fs.readFileSync(file+'.events.ndjson','utf8').trim().split('\n').map(line=>JSON.parse(line));
  assert.deepEqual(events.map(e=>[e.signal,e.stage]),[['alert','shipping'],['recovered','shipping']]);
  assert.throws(()=>record('public',file,null),/separate/);
});

test('two consecutive errors open one incident until the journey recovers',()=>{
  let state = {};
  const signals = ['home',null,'home','payment','cart',null,null].map(failure=>{
    state=transition(state,failure);
    return state.signal;
  });
  assert.deepEqual(signals,[null,null,null,'alert',null,'recovered',null]);
  assert.equal(state.incident,null);
  assert.equal(state.failures,0);
});

test('public browsing cannot add to cart or place an order',()=>{
  assert.ok(permitted('GET',live+'/product/example/',null,live));
  for (const base of [live,local]) {
    for (const url of ['/?add-to-cart=1','/?remove_item=1','/checkout/order-pay/2/','/?wc-ajax=checkout','/wp-json/wc/store/v1/checkout']) {
      for(const method of ['GET','POST']) assert.equal(permitted(method,base+url,'',base),false);
    }
    assert.equal(permitted('GET','https://example.invalid/','',base),false);
  }
  assert.equal(permitted('POST',live+'/wp-admin/admin-ajax.php','action=bsc_add_to_cart',live),false);
  assert.equal(permitted('POST',local+'/wp-admin/admin-ajax.php','action=bsc_add_to_cart',local),true);
  assert.equal(permitted('POST',local+'/?wc-ajax=update_order_review','',local),true);
  assert.equal(permitted('POST',local+'/checkout/','action=bsc_add_to_cart',local),false);
});
