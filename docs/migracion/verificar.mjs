// Validación local del contrato documental. Nunca abre la base de la tienda.
import { DatabaseSync } from 'node:sqlite';
import { readFileSync, writeFileSync, existsSync, readdirSync } from 'node:fs';
import { strict as assert } from 'node:assert';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
const dir = dirname(fileURLToPath(import.meta.url));
const read = path => readFileSync(resolve(dir, path), 'utf8').replaceAll('\r\n', '\n');
const db = new DatabaseSync(':memory:');
db.exec(read('modelo.sql'));
const rows = sql => db.prepare(sql).all();
const names = rows("SELECT name FROM sqlite_schema WHERE type='table' ORDER BY name");
const exceptions = {
  addresses:'Address', order_addresses:'OrderAddress', stock_balances:'StockBalance',
  challenges:'Challenge', purchases:'Purchase', order_history:'OrderHistory',
  audit_log:'AuditRecord', legacy_ids:'LegacyId', product_assets:'ProductAsset',
  business_inputs:'BusinessInput', quiz_runs:'QuizRun', crm_notes:'CrmNote'
};
const model = n => exceptions[n] ?? n.replace(/ies$/, 'y').replace(/s$/, '').split('_')
  .map(s => s[0].toUpperCase() + s.slice(1)).join('');
let relations = 0;
const lines = names.map(({name}) => {
  const pk = rows("SELECT name FROM pragma_table_info('" + name + "') WHERE pk>0 ORDER BY pk").map(f => f.name);
  const fks = rows("SELECT * FROM pragma_foreign_key_list('" + name + "') ORDER BY id,seq");
  const grouped = new Map();
  for (const fk of fks) {
    if (!grouped.has(fk.id)) grouped.set(fk.id, {target:fk.table, source:[]});
    grouped.get(fk.id).source.push(fk.from);
    assert(names.some(t => t.name === fk.table), 'Referencia desconocida en '+name);
  }
  relations += grouped.size;
  const parents = [...grouped.values()].map(f => f.source.join(' + ') + ' → ' + model(f.target));
  return '| ' + [model(name),name,pk.join(' + '),parents.join(' · ') || '—'].join(' | ') + ' |';
});
const catalog = [
  '# Relaciones del núcleo propuesto', '',
  '[Modelo y fuentes](datos.md) · [DDL completo](modelo.sql) · [Generador](verificar.mjs)', '',
  names.length + ' tablas y ' + relations + ' relaciones por clave foránea. Cada flecha une columnas hijas con la PK del padre. La relación inversa suele ser uno a muchos. Una FK única restringe a uno y NULL permite ausencia. Revisar UNIQUE, CHECK e índices en el SQL. Los nombres son propuestas de entidades o registros de persistencia. Las tablas puente no exigen una clase de dominio independiente.', '',
  '| Modelo | Tabla | Clave primaria | Referencias |', '|---|---|---|---|', ...lines, ''
].join('\n');
if (process.argv.includes('--generar')) writeFileSync(join(dir,'relaciones.md'),catalog);
else assert(read('relaciones.md') === catalog, 'Regenerar relaciones.md con --generar');

db.exec(`
  INSERT INTO products(id,slug,title,state,visibility,kind) VALUES(1,'demo','Demo','active','public','simple');
  INSERT INTO variants(id,product_id,variant_key,active,regular_minor,currency,backorder_policy)
    VALUES(1,1,'base',1,100000,'COP','deny');
  INSERT INTO locations VALUES(1,'bodega','Bodega');
  INSERT INTO stock_balances VALUES(1,1,10,3,1);
  INSERT INTO orders(id,public_ref,channel,request_scope,request_key,status,payment_state,currency,
    subtotal_minor,discount_minor,tax_minor,shipping_minor,fees_minor,total_minor,created_at)
    VALUES(1,'demo','showroom','staff-1','request-1','pending','pending','COP',100000,0,0,0,0,100000,'2030-01-01');
  INSERT INTO payments(id,order_id,part,method,amount_minor,accepted_at,event_key)
    VALUES(1,1,'final','cash',100000,'2030-01-01','e1');
  INSERT INTO customers(id) VALUES (1);
  INSERT INTO wallets VALUES(1,1,1,1);
  INSERT INTO points_entries(id,wallet_id,delta,balance_after,event_key,reason,order_id,created_at)
    VALUES(1,1,1,1,'order-1','sale',1,'2030-01-01');
  INSERT INTO inbox_events VALUES(1,'wompi','test','approved-1',NULL,'received','2030-01-01');
`);
const rejects = [
  ["UPDATE stock_balances SET reserved=11", /CHECK/],
  ["INSERT INTO stock_balances VALUES(1,2,1,0,1)", /FOREIGN KEY/],
  ["INSERT INTO stock_balances VALUES(1,1,5,0,1)", /UNIQUE/],
  ["INSERT INTO payments VALUES(2,1,NULL,'final','cash',100000,'2030-01-01',NULL,NULL,'e2')", /UNIQUE.*order_id/],
  ["INSERT INTO points_entries(id,wallet_id,delta,balance_after,event_key,reason,order_id,created_at) VALUES(2,1,1,2,'order-1','sale',1,'2030-01-01')", /UNIQUE.*event_key/],
  ["INSERT INTO inbox_events VALUES(2,'wompi','test','approved-1',NULL,'received','2030-01-01')", /UNIQUE/],
  ["INSERT INTO orders(id,public_ref,channel,request_scope,request_key,status,payment_state,currency,subtotal_minor,discount_minor,tax_minor,shipping_minor,fees_minor,total_minor,created_at) SELECT 2,'demo-2',channel,request_scope,request_key,status,payment_state,currency,subtotal_minor,discount_minor,tax_minor,shipping_minor,fees_minor,total_minor,created_at FROM orders WHERE id=1", /UNIQUE.*request_scope/]
];
for (const [sql,pattern] of rejects) assert.throws(() => db.exec(sql),pattern);
const available = () => rows('SELECT on_hand-reserved AS available FROM stock_balances')[0].available;
assert.equal(available(),7);
db.exec('BEGIN; UPDATE stock_balances SET on_hand=on_hand-3,reserved=reserved-3');
assert.equal(available(),7);
db.exec('ROLLBACK; UPDATE stock_balances SET reserved=reserved-3');
assert.equal(available(),10);
assert.deepEqual(rows('PRAGMA foreign_key_check'),[]);
db.close();
console.log(names.length + ' tablas, ' + relations + ' relaciones y ' + rejects.length + ' rechazos previstos. Reserva pagada y vencida verificadas.');
if (process.argv.includes('--generar')) process.exit(0);

const api = read('api.md');
const actions = [...read('origen/acciones.md').matchAll(/^\| (wp_ajax|admin_post) \| (\w+) \|/gm)];
for (const [,,name] of actions) assert.equal(api.split('| '+name+' |').length-1,1,'Acción sin correspondencia única '+name);
const routeRows = read('origen/chat.md').split('\n').filter(l=>/^\| (?:\w+_\w+|Meta) \|/.test(l));
const tables = [...read('origen/mysql.md').matchAll(/^## wp_bsc_chat_(\w+)$/gm)].map(m => m[1]);
const chat = read('chat.md');
for (const table of tables) assert(chat.includes('`'+table+'`'), 'Falta tabla de chat '+table);
let links = 0;
for (const file of readdirSync(dir,{recursive:true}).filter(f=>f.endsWith('.md'))) {
  for (const [,path] of read(file).matchAll(/\]\(([^)#]+)(?:#[^)]*)?\)/g)) {
    if (/^https?:/.test(path)) continue;
    assert(existsSync(resolve(dir,dirname(file),decodeURIComponent(path))),file+' → '+path);
    links++;
  }
}
console.log(actions.length+' acciones cubiertas, '+routeRows.length+' operaciones HTTP de chat, '+tables.length+' tablas de chat y '+links+' enlaces locales comprobados.');
