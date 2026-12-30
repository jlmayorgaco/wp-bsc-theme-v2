'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');
const fs = require('node:fs');
const os = require('node:os');
const {parse,validate,summarizeProgress} = require('../tools/bsc-plan.cjs');
const {summarize,parseChat,episodes,run} = require('../tools/bsc-wa-resumen.cjs');
const plan = fs.readFileSync(path.join(__dirname,'..','ROADMAP_BSC.md'),'utf8');
const team = new Set(['tienda']);
const sample = n => [
  '20/11/26, 6:01 p. m. - Mensaje del sistema',
  '20/11/26, 6:02 p. m. - Persona '+n+': ¿Precio del artículo?',
  '¿Hacen envíos? 3000000000 contacto@example.invalid',
  '20/11/26, 6:07 p. m. - Tienda: respuesta de prueba',
  '24/11/26, 09:45 - Persona '+n+': ¿Hay cupos para el taller?'
].join('\r\n');
const batch = Array.from({length:5}, (_,i)=>sample(i));

test('plan comercial con referencias locales y del chat resolubles', () => {
  const map = parse(plan);
  validate(map);
  for (const id of ['DW-01','BI-01','CAP-01','WEB-01','BOT-01','LOG-01','RET-01','OPS-01']) assert.ok(map.has(id));
  assert.throws(()=>validate(new Map([['A',{deps:['B']}],['B',{deps:['A']}]])),/Ciclo/);
  assert.throws(()=>validate(new Map([['A',{deps:['NO-999']}]])),/desconocida/);
});

test('los avances técnicos no sustituyen las evidencias de cierre', () => {
  const samplePlan = [
    '<!-- bsc-plan:start -->', '##### Fase 1',
    '###### DW-01 · Contrato', '- [ ] P0 · Finanzas · 1 d · Depende de -',
    '- **Aceptación.** Conciliar.', '- Avance · Ensayo local.',
    '###### DW-02 · Datos', '- [ ] P0 · Equipo · 1 d · Depende de DW-01',
    '- **Aceptación.** Recuperación.', '<!-- bsc-plan:end -->'
  ].join('\n');
  const map = parse(samplePlan);
  validate(map);
  assert.equal(map.get('DW-01').progress, 'Ensayo local.');
  assert.deepEqual(summarizeProgress(map), {total:2,done:0,partial:1,remaining:1,percent:0,bar:'▒·'});
  const closed = parse(samplePlan.replace('[ ]', '[x]').replace('Ensayo local.', 'Ensayo local.\n- Evidencia · Prueba verificada por QA.'));
  validate(closed);
  assert.deepEqual(summarizeProgress(closed), {total:2,done:1,partial:0,remaining:1,percent:50,bar:'█·'});
  assert.deepEqual(map.get('DW-02').pending, ['DW-01']);
  assert.throws(()=>parse(samplePlan.replace('[ ]', '[x]')), /Falta evidencia/);
});

test('una falta de acceso no suma avance y debe resolverse antes de cerrar', () => {
  const blocked = [
    '<!-- bsc-plan:start -->','##### Fase 1','###### MED-01 · Verificar propiedad',
    '- [ ] P0 · Datos · 1 d · Depende de -','- **Aceptación.** Verificar acceso.',
    '- Bloqueo · Falta acceso a GA4.','- Evidencia · Captura local.','<!-- bsc-plan:end -->'
  ].join('\n');
  const map = parse(blocked);
  assert.equal(map.get('MED-01').blocker,'Falta acceso a GA4.');
  assert.equal(summarizeProgress(map).partial,0);
  assert.throws(()=>parse(blocked.replace('[ ]','[x]')),/bloqueo/);
});

test('Android, aliases, duplicado exacto, varias líneas y exclusión de datos originales', () => {
  const report = summarize([...batch,sample(4)],team,'dmy');
  assert.equal(report.aceptados,5);
  assert.equal(report.descartados.duplicado,1);
  assert.deepEqual(report.meses,[{
    mes:'2026-11',archivosConConsulta:5,episodios:10,conReplicaEn24h:5,medianaMinHastaReplica:5,
    episodiosConMencion:{precio:5,envio:5,stock:null,pago:null,taller:5}
  }]);
  assert.doesNotMatch(JSON.stringify(report),/Persona|3000000000|contacto@|artículo|Tienda/i);
});

test('iOS, reloj de doce horas, mes/día, cambio de mes y mensajes internos', () => {
  const a = '[12/31/2026, 11:48:34 PM] Tienda: saludo\n[12/31/2026, 11:59:20 PM] Persona: stock\n[1/1/2027, 12:01:20 AM] Tienda: respuesta';
  const items = episodes(parseChat('\u200e'+a, team, 'mdy'));
  assert.equal(items.length,1);
  assert.equal(items[0].reply,2);
  assert.equal(new Date(items[0].start).getUTCMonth(),11);
  assert.equal(parseChat(a,team,'dmy'),'fecha');
});

test('ignora grupos detectables, formatos desconocidos, fechas inválidas y chats sin contraparte', () => {
  const report = summarize([
    'ningún chat',sample(1)+'\n24/11/26, 10:10 - Otra: mensaje',
    '01/03/26, 09:00 - Persona: pregunta','31/02/26, 09:30 - Tienda: mensaje'
  ],team,'dmy');
  assert.deepEqual(report.descartados,{duplicado:0,formato:1,variosRemitentes:1,sinAmbosRoles:1,fecha:1});
  assert.equal(report.aceptados,0);
  assert.throws(()=>run(__dirname,'dmy'));
});

test('suprime meses y temas con menos de cinco archivos', () => {
  const small = summarize(batch.slice(1),team,'dmy');
  assert.equal(small.mesesOmitidos,1);
  assert.deepEqual(small.meses,[]);
  const report = summarize([...batch.slice(1),sample(0).replace('Precio','Marca')], team, 'dmy');
  assert.equal(report.meses[0].episodiosConMencion.precio,null);
});

test('lectura local con archivo de alias, TXT individuales e informe sin rutas', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(),'bsc-wa-test-'));
  const files = [];
  const write = (name,content) => {
    const file = path.join(dir,name);
    fs.writeFileSync(file,content,{flag:'wx'});
    files.push(file);
  };
  try {
    write('equipo.txt','\ufeffTIENDA\n');
    batch.forEach((chat,i)=>write('privado'+i+'.txt',chat));
    write('otros.csv','sin importar');
    const report = run(dir);
    assert.equal(report.aceptados,5);
    assert.equal(report.meses[0].episodios,10);
    assert.doesNotMatch(JSON.stringify(report),/privado|Persona|\.txt|Tienda/i);
  } finally {
    for (const f of files) fs.unlinkSync(f);
    fs.rmdirSync(dir);
  }
});
