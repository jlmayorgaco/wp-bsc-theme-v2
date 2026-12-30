'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { parse, validate } = require('../tools/bsc-plan.cjs');
const { reconcilePlan, liveBar, replaceProgress, checkoutBatch, checkoutBar } = require('../tools/bsc-plan-github.cjs');
const mapping = require('../tools/bsc-plan-issues.json');
const issue = (number,id,done=false) => ({
  number, body:'<!-- bsc-plan '+id+' -->',
  state:done?'closed':'open', state_reason:done?'completed':null
});

test('el mapa asigna un propietario comercial a cada issue vinculado', () => {
  const tickets = parse(readFileSync(join(__dirname,'../ROADMAP_BSC.md'),'utf8').replace(/\r\n/g,'\n'));
  validate(tickets);
  const issues = Object.entries(mapping).flatMap(([id,ns])=>ns.map(n=>issue(n,id,tickets.get(id).done)));
  const rows = reconcilePlan([...tickets.values()],mapping,issues);
  assert.deepEqual(rows.map(t=>t.id),Object.keys(mapping));
  assert.deepEqual(rows.map(t=>t.pending),[...tickets.values()].map(t=>t.pending));
});

const source = [{id:'a',deps:[],pending:[]},{id:'b',deps:['a','ext'],pending:['ext']}];
const links = {a:[91,92],b:[99]};
test('la recuperación exige ambos cierres y respeta el plan externo al reabrir', () => {
  const data = [issue(91,'a',true),issue(92,'a',true),issue(99,'b')];
  assert.deepEqual(reconcilePlan(source,links,data)[1].pending,['ext']);
  for (const changed of [issue(92,'a'),{...data[1],state_reason:'not_planned'},{...data[1],state_reason:'duplicate'}]) {
    const rows = reconcilePlan(source,links,[data[0],changed,data[2]]);
    assert.equal(rows[0].done,false);
    assert.deepEqual(rows[1].pending,['a','ext']);
    assert.match(liveBar(rows),/0\/2 cerrados/);
  }
});

test('una lectura incompleta, ambigua o cruzada no puede reemplazar el progreso', () => {
  const data = [issue(91,'a',true),issue(92,'a',true),issue(99,'b')];
  for (const bad of [data.slice(1),data.concat(data[0]),[...data.slice(0,2),issue(99,'a')]]) {
    assert.throws(()=>reconcilePlan(source,links,bad));
  }
  assert.throws(()=>reconcilePlan(source,{a:[91,92],b:[92]},data));
});

test('actualizar la barra es idempotente y conserva el resto del issue', () => {
  const start='<!-- bsc:progress:start -->',end='<!-- bsc:progress:end -->';
  const initial = 'Inicio\n'+start+'anterior'+end+'\nHistorial';
  const body = replaceProgress(initial, source);
  assert.ok(body.startsWith('Inicio\n'+start));
  assert.ok(body.endsWith(end+'\nHistorial'));
  assert.equal(replaceProgress(body,source),body);
  for (const bad of ['sin sección',initial+start,end+start]) assert.throws(()=>replaceProgress(bad,source));
});

test('el lote de compra separa pruebas de cierres sin contar dos veces ni sumar otros P0', () => {
  const data = checkoutBatch.map(n=>issue(n,'test'));
  assert.equal(new Set(checkoutBatch).size,15);
  const labels = [{name:'probado en MVP2'}];
  data[0] = {...issue(79,'test',true),labels};
  data[1].labels = labels;
  data[2] = {...issue(81,'test',true),state_reason:'not_planned',labels};
  const batch = checkoutBar([...data,issue(1000,'other',true)]);
  assert.match(batch,/█▒·{13}/);
  assert.match(batch,/1\/15 \(6,7 %\)/);
  assert.match(batch,/2\/15 \(13,3 %\)/);
  assert.doesNotMatch(batch,/#1000/);
  for (const bad of [data.slice(1),data.concat(data[0]),[{...data[0],pull_request:{}},...data.slice(1)]]) {
    assert.throws(()=>checkoutBar(bad));
  }
  const base = '<!-- bsc:progress:start --><!-- bsc:progress:end -->';
  assert.throws(()=>replaceProgress(base,source,batch));
  const initial = '<!-- bsc:checkout:start --><!-- bsc:checkout:end -->\nNotas\n'+base;
  const updated = replaceProgress(initial,source,batch);
  assert.ok(updated.includes(batch) && updated.includes('Notas') && updated.includes(liveBar(source)));
  assert.equal(replaceProgress(updated,source,batch),updated);
  data[0] = issue(79,'test');
  assert.match(checkoutBar(data),/0\/15/);
});
