'use strict';
const assert = require('node:assert/strict');
const { test } = require('node:test');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { compare, windows, pacificToday, InputError } = require('../tools/bsc-search-console.js');
const { viewer } = require('../tools/bsc-search-console.cjs');

const end = '2026-12-26';
const today = '2026-12-29';
const ranges = windows(end, today);
function chart(range, values = () => [2, 50, 10]) {
  const rows = ['Fecha,Clics,Impresiones,CTR,Posición'];
  for (let i = 0; i < 28; i++) {
    const date = new Date(Date.parse(range.inicio) + i * 86400000).toISOString().slice(0, 10);
    const [clicks, impressions, position] = values(i);
    rows.push([date, clicks, impressions, '4%', position].join(','));
  }
  return rows.join('\n');
}
const old = chart(ranges.anterior);
const current = chart(ranges.actual);
const queries = 'Top queries,Clicks,Impressions,CTR,Position\n';
const pages = 'Top pages,Clicks,Impressions,CTR,Position\n';
const filters = 'Filter,Value\nSearch type,Web\nDate,Custom';
const url = 'https://bubblesskincare.com';
const report = (a = [], b = []) => compare([old, ...a], [current, ...b], end, today);
const run = (...args) => spawnSync(process.execPath, [path.join(__dirname, '../tools/bsc-search-console.cjs'), ...args], { encoding: 'utf8' });

test('calendar includes two contiguous 28-day periods and the next cut', () => {
  assert.deepEqual(ranges, {
    anterior: { inicio: '2026-11-01', fin: '2026-11-28' },
    actual: { inicio: '2026-11-29', fin: end },
    proximoCorte: '2027-01-23',
  });
  assert.equal(windows('2024-03-10', today).actual.inicio, '2024-02-12');
  assert.equal(windows('2026-01-01', today).actual.inicio, '2025-12-05');
});

test('Pacific day boundary handles winter and summer, no partial days', () => {
  assert.equal(pacificToday(new Date('2026-12-29T07:30:00Z')), '2026-12-28');
  assert.equal(pacificToday(new Date('2026-07-29T07:30:00Z')), '2026-07-29');
  for (const d of ['2026-02-29', today, '2027-01-01', '12/25/2026']) assert.throws(() => windows(d, today), InputError);
});

test('the graph is the source of totals, never the sum of tables', () => {
  const a = report([queries + 'bsc,10,100,10%,3'], [pages + url + '/,50,2600,2%,1']);
  assert.deepEqual(a.actual.total, { clics: 56, impresiones: 1400, ctr: 4, posicion: 10 });
  assert.equal(a.cambio.clics, 0);
  assert.equal(a.actual.paginas.Portada.impresiones, 2600);
});

test('CTR uses underlying totals, rank uses impression weights and deltas use points', () => {
  const mixed = chart(ranges.actual, i => i % 2 ? [3, 10, 2] : [6, 90, 12]);
  const data = compare([old], [mixed], end, today);
  assert.equal(data.actual.total.ctr, 9);
  assert.equal(data.actual.total.posicion, 11);
  assert.deepEqual(data.cambio, { clics: 70, impresiones: 0, ctrPuntos: 5, posicion: 1 });
});

test('descending daily exports map to the same four calendar weeks', () => {
  const [first, ...body] = current.split('\n');
  const result = compare([old], [[first, ...body.reverse()].join('\r\n')], end, today);
  assert.equal(result.actual.semanas.length, 4);
  assert.equal(result.actual.semanas.at(-1).fin, end);
  assert.deepEqual(result.actual.semanas[0].total, { clics: 14, impresiones: 350, ctr: 4, posicion: 10 });
});

test('one missing day stops the comparison rather than manufacturing a zero', () => {
  const data = compare([old], [current.slice(0, current.lastIndexOf('\n'))], end, today);
  assert.deepEqual(data.actual.faltantes, [end]);
  assert.equal(data.actual.total, null);
  assert.equal(data.actual.dias, 27);
  assert.equal(data.cambio, null);
  assert.deepEqual(data.paginasConCaida, []);
});

test('zero impressions and missing positions stay undefined', () => {
  const data = compare([chart(ranges.anterior, () => [0, 0, '—'])],
    [chart(ranges.actual, i => [2, 50, i ? 7 : ''])], end, today);
  assert.equal(data.anterior.total.ctr, null);
  assert.equal(data.anterior.total.posicion, null);
  assert.equal(data.actual.total.posicion, null);
  assert.equal(data.cambio.ctrPuntos, null);
  assert.equal(data.cambio.posicion, null);
});

test('Spanish date rows and English metric tables support BOM, quoted fields and separators', () => {
  const es = current.replace(/(\d{4})-(\d\d)-(\d\d)/g, '$3/$2/$1').replaceAll(',', ';');
  const table = '\ufeff"Dispositivo";Clics;Impresiones;CTR;Posición media\r\nMóvil;56;1.400;4%;"10,25"\r\n';
  const data = compare([old], [es, table], end, today);
  assert.deepEqual(data.actual.dispositivos['Móvil'], { clics: 56, impresiones: 1400, ctr: 4, posicion: 10.25 });
  assert.equal(report([], ['Device\tClicks\tImpressions\tPosition\nDesktop\t56\t1400\t10']).actual.dispositivos.Escritorio.clics, 56);
});

test('query groups distinguish store, ambiguous terms and supplier searches', () => {
  const names = ['bubblesskincare.com', 'Búbbles Skin Care', 'BUBBLE skinCare Colombia', 'BSC', 'bubbles', 'bscare', 'Medicube PDRN'];
  const input = queries + names.map(n => n + ',2,20,10%,2').join('\n');
  const r = report([], [input]);
  assert.equal(r.actual.consultas['Marca BSC'].clics, 6);
  assert.equal(r.actual.consultas['Marca ambigua'].clics, 4);
  assert.equal(r.actual.consultas['Sin mención de BSC'].clics, 4);
  assert.deepEqual(r.actual.coberturaConsultas, { clics: 25, impresiones: 10 });
});

test('no literal queries, email addresses, URLs, tracking parameters or private filters in output', () => {
  const sensitive = 'interna@example.invalid';
  const data = JSON.stringify(report([], [
    queries + '"con ""comillas"",\n' + sensitive + '",1,20,5%,1',
    pages + url + '/product/private-product/?key=redaction,8,50,16%,2',
    filters + '\nQuery,' + sensitive,
  ]));
  for (const value of [sensitive, 'comillas', 'private-product', 'redaction', url]) assert.ok(!data.includes(value));
});

test('missing dimensions and conflicting device totals remain explicit', () => {
  const r = report([], ['Device,Clicks,Impressions,Position\nMobile,50,1300,8']);
  assert.ok(r.actual.avisos.some(x => x.includes('difiere')));
  assert.ok(r.actual.avisos.some(x => x.includes('Consultas')));
  assert.equal(r.actual.coberturaConsultas.clics, null);
  assert.equal(r.actual.total.clics, 56);
});

test('omitted and overreported queries have separate coverage warnings', () => {
  const q = queries + Array.from({ length: 1000 }, (_, i) => 'q' + i + ',0,1,0%,1').join('\n');
  const r = report([q], [queries + 'ejemplo,80,80,100%,1']);
  assert.ok(r.anterior.avisos.some(x => x.includes('1.000')));
  assert.ok(r.actual.avisos.some(x => x.includes('supera')));
  assert.equal(r.actual.coberturaConsultas.clics, null);
});

test('page types cover listing, pagination, product, store and alternate address', () => {
  const paths = ['/product-category/skin/', '/product-category/skin/page/2/', '/product/abc/', '/shop/'];
  const data = report([], [pages + paths.map(p => url + p + ',1,50,2%,9').join('\n') +
    '\nhttp://www.bubblesskincare.com/,1,10,10%,1']).actual.paginas;
  for (const key of ['Categoría', 'Paginación', 'Producto', 'Tienda', 'Otro host o protocolo']) assert.equal(data[key].clics, 1);
});

test('falling pages require both rows and use stable record references without repeating a URL', () => {
  const prev = pages + url + '/product/other/,30,100,30%,1\n' + url + '/shop/,14,100,14%,4';
  const next = pages + url + '/shop/,7,120,6%,5\n' + url + '/product/new/,5,30,17%,1';
  const rows = report([prev], [next]).paginasConCaida;
  assert.equal(rows.length, 1);
  assert.equal(rows[0].registroAnterior, 3);
  assert.equal(rows[0].registroActual, 2);
  assert.equal(rows[0].cambioClics, -7);
});

test('Spanish text-based Web exports accept Filtrar but never silently mix search types', () => {
  const textWeb = 'Filtrar,Valor\nTipo de búsqueda,Web (basada en texto)\nFecha,Personalizado';
  assert.doesNotThrow(() => report([textWeb], [textWeb]));
  assert.throws(() => report([filters], [textWeb]), /filtros difieren/);
  assert.throws(() => report([textWeb], [textWeb.replace('Web (basada en texto)', 'Imágenes')]), /búsqueda Web/);
});

test('country and appearance tables are ignored, changing filters are rejected', () => {
  const data = report([filters], ['Country,Clicks\nColombia,2', 'Search appearance,Clicks\nProducts,9',
    'Filtro,Valor\nFecha,Personalizado\nTipo de búsqueda,Web']);
  assert.equal(data.actual.total.clics, 56);
  assert.throws(() => report([filters], [filters + '\nCountry,Canada']), /filtros difieren/);
  assert.throws(() => report([], [filters.replace('Web', 'Image')]), /búsqueda Web/);
});

test('unrecognized domains and CSV errors cannot echo a URL or a secret', () => {
  for (const s of ['https://bubblesskincare.com.private.invalid/x', 'https://private@bubblesskincare.com/', 'private-invalid']) {
    assert.throws(() => report([], [pages + s + ',1,1,100%,1']), e => e instanceof InputError && !e.message.includes('private'));
  }
});

test('mixed intervals, duplicate tables and duplicate dates fail closed', () => {
  assert.throws(() => compare([current], [old], end, today), /fuera/);
  assert.throws(() => report([], [current]), /dos tablas/);
  assert.throws(() => compare([old], [current + '\n' + current.split('\n')[1]], end, today), /duplicados/);
  assert.throws(() => compare([old], [pages], end, today), /fechas/);
});

test('malformed, truncated, ambiguous or overlarge inputs cannot produce totals', () => {
  for (const row of ['"sin cierre,2,50,4%,2', 'a,10,-5,0%,2', 'b,2,0,0%,1', 'a,2,6', 'c,1.2,6,1%,2',
    'd,4,100,4%,1e400', 'd,9007199254740992,3,1%,1', 'e,4,100,4%,2"']) {
    assert.throws(() => report([], [queries + row]), InputError);
  }
  assert.throws(() => report([], ['Query,Clicks,Impressions,Clicks,Impressions\nq,1,1,1,1']), InputError);
  assert.throws(() => report([], ['\u0000fechas,abc']), /UTF-8/);
  assert.throws(() => report([], ['Date,Clicks,Impressions\n' + '9'.repeat(16400)]), /larga/);
});

test('CLI accepts two private directories without creating output files or printing paths', t => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'bsc-gsc-'));
  const names = ['before', 'after'].map(n => path.join(dir, n));
  t.after(() => {
    for (const f of names) {
      fs.unlinkSync(path.join(f, 'Chart.csv'));
      fs.rmdirSync(f);
    }
    fs.rmdirSync(dir);
  });
  for (const [i, name] of names.entries()) {
    fs.mkdirSync(name);
    fs.writeFileSync(path.join(name, 'Chart.csv'), i ? current : old);
  }
  const r = run('--fin', end, ...names);
  assert.equal(r.status, 0);
  assert.equal(JSON.parse(r.stdout).actual.total.clics, 56);
  assert.equal(r.stderr, '');
  assert.deepEqual(fs.readdirSync(names[1]), ['Chart.csv']);
  const err = run('--fin', end, names[0], path.join(dir, 'missing-private'));
  assert.equal(err.status, 1);
  assert.equal(err.stdout, '');
  assert.ok(!err.stderr.includes(dir) && !err.stderr.includes('private'));
});

test('the downloadable viewer is independent from the theme and collectors', () => {
  const source = viewer();
  assert.ok(source.includes('const BSCSearchConsole ='));
  assert.ok(!/<script\s+src=|localStorage|sessionStorage|sendBeacon|fetch\(|XMLHttpRequest|document\.cookie/i.test(source));
  assert.ok(source.includes("default-src 'none'"));
});
