'use strict';

// Coordinador local. No cambia ramas, archivos del producto, credenciales ni redes.
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const assert = require('node:assert/strict');

const cards = require('./backlog.json');
const byId = new Map(cards.map(t => [t.id, t]));
// El orden de reparto sigue el hito del roadmap. El orden del archivo desempata.
const queue = cards.map((t, i) => [t, i]).sort((a, b) => String(a[0].hito).localeCompare(String(b[0].hito)) || a[1] - b[1]).map(x => x[0]);
const file = id => path.join(__dirname, 'tickets', id + '.md');
const read = name => fs.readFileSync(name, 'utf8');
const expect = (condition, message) => { if (!condition) throw new Error(message); };
const owned = (a, b) => a.files.some(x => b.files.some(y => x.toLowerCase() === y.toLowerCase()));
const active = record => ['claimed','review'].includes(record?.status);
function validate() {
  expect(byId.size === cards.length, 'Hay IDs repetidos');
  const names = fs.readdirSync(path.join(__dirname,'tickets')).filter(n => n.endsWith('.md'));
  expect(names.length === cards.length, 'Hay fichas de más o de menos');
  const index = read(path.join(__dirname,'INDICE.md'));
  const contract = read(path.join(__dirname,'..','openapi.yaml'));
  const actual = Array.from(contract.matchAll(/^\s*operationId:\s*(\w+)\s*$/gm), m => m[1]);
  assert.deepEqual(cards.flatMap(t => t.operations).sort(), actual.sort(), 'Cobertura de OpenAPI incorrecta');
  for (const t of cards) {
    const id = t.id;
    expect(/^[A-Z]+\d{2}$/.test(id) && t.files.length, 'Identificador o alcance incorrecto '+id);
    expect(/^H[0-8]$/.test(t.hito), 'Hito incorrecto '+id);
    const text = read(file(id));
    expect(text.startsWith('# '+id+' · '+t.title) && index.includes('tickets/'+id+'.md'), 'Índice incoherente '+id);
    expect(text.includes('ola '+t.wave+' ·') && text.includes(t.phase+' ·') && text.includes(t.review), 'Metadatos '+id);
    expect(text.includes('## Resultado') && text.includes('## Verificación') && text.split('- [ ]').length >= 4, 'Criterios '+id);
    const deps = text.split('## Entradas')[1].split('##')[0];
    assert.deepEqual(Array.from(deps.matchAll(/^- \[([A-Z]+\d+)\]/gm),m=>m[1]), t.depends,'Dependencias '+id);
    const paths = text.split('## Archivos propios')[1].split('##')[0];
    assert.deepEqual(Array.from(paths.matchAll(/^- \x60([^\x60]+)\x60/gm),m=>m[1]),t.files,'Alcance '+id);
    expect(new Set(t.files).size === t.files.length && t.files.every(f => !f.includes('..') && /^[\w./-]+$/.test(f) && !f.startsWith('/')), 'Ruta inválida '+id);
    for (const op of t.operations) expect(text.includes(op), 'Falta '+op);
    for (const d of t.depends) expect(byId.has(d) && byId.get(d).wave < t.wave && byId.get(d).phase <= t.phase && byId.get(d).hito <= t.hito,'Ciclo o dependencia inválida '+id+' '+d);
    expect(t.wave===1+Math.max(0,...t.depends.map(d=>byId.get(d).wave)), 'Ola incorrecta '+id);
  }
}
function reason(t, state, external) {
  if (state[t.id]) return state[t.id].status;
  const blocked = t.depends.filter(id=>state[id]?.status!=='done');
  if (blocked.length) return 'espera '+blocked.join(',');
  if (t.external && !external) return 'requiere autorización externa';
  const other = cards.find(x=>active(state[x.id]) && owned(t,x));
  return other ? 'archivo reservado por '+other.id : '';
}
function available(state, external=false) {
  const batch=[];
  for (const t of queue) {
    if (!reason(t,state,external) && !batch.some(x=>owned(t,x))) batch.push(t);
  }
  return batch;
}
function transition(state, command, id, user, evidence, external=false) {
  const task=byId.get(id), old=state[id];
  expect(task && /^[a-zA-Z0-9_-]{1,48}$/.test(user||''),'ID de ticket o alias de agente inválido');
  const now=new Date().toISOString();
  if (command==='claim') {
    const block=reason(task,state,external);
    expect(!block, id+' bloqueado · '+block);
    state[id]={status:'claimed',owner:user,updated:now};
    return;
  }
  expect(active(old),'El ticket no está reservado');
  if (command==='release') {
    expect(old.owner===user,'Solo quien reservó puede liberar');
    delete state[id];
    return;
  }
  expect(/^[\w./-]{3,120}$/.test(evidence||''),'Indicar una referencia de evidencia sin texto privado');
  if (command==='review') {
    expect(old.owner===user && old.status==='claimed','Reserva ajena o en revisión');
    state[id]={...old,status:'review',evidence,updated:now};
  } else if (command==='done') {
    expect(old.status==='review' && old.owner!==user,'Se exige revisión por otro responsable');
    state[id]={...old,status:'done',reviewer:user,integrated:evidence,updated:now};
  } else throw new Error('Comando desconocido');
}
function selftest(){
  const s={};
  assert.throws(()=>transition(s,'claim','DB02','a'));
  transition(s,'claim','F01','a');
  assert.throws(()=>transition(s,'claim','F01','b'));
  assert.throws(()=>transition(s,'release','F01','b'));
  transition(s,'review','F01','a','prueba-1');
  assert.throws(()=>transition(s,'done','F01','a','abc123'));
  transition(s,'release','F01','a');
  let waves=0;
  while (Object.keys(s).length<cards.length) {
    const batch=available(s,true);
    expect(batch.length && ++waves<=cards.length,'Grafo detenido');
    for (const t of batch) {
      if(t.external) assert.throws(()=>transition(s,'claim',t.id,'test'));
      transition(s,'claim',t.id,'test',null,true);
    }
    for (const t of batch) {
      transition(s,'review',t.id,'test','prueba-'+t.id);
      transition(s,'done',t.id,'reviewer','base-'+t.id);
    }
  }
  assert.equal(Object.values(s).filter(v=>v.status==='done').length,cards.length);
  console.log('Validación correcta · '+cards.length+' fichas · '+waves+' olas · '+cards.flatMap(t=>t.operations).length+' operaciones');
}
function main() {
  const args=process.argv.slice(2);
  const [command='next',id,user,evidence]=args.filter(a=>a!=='--external');
  const external=args.includes('--external');
  validate();
  if(command==='check')return selftest();
  if(command==='show'){
    expect(byId.has(id),'Ticket desconocido');
    return console.log(read(file(id)));
  }
  if(command==='plan')return console.log(cards.map(t=>[t.wave,t.id,t.title,t.depends.join(',')].join(' | ')).join('\n'));
  const common=execFileSync('git',['rev-parse','--path-format=absolute','--git-common-dir'],{encoding:'utf8',cwd:__dirname}).trim();
  const folder=path.join(common,'bsc-chat-local');
  const ledger=path.join(folder,'board.json');
  const lock=path.join(folder,'write.lock');
  const write=['claim','release','review','done'].includes(command);
  if(write){
    fs.mkdirSync(folder,{recursive:true});
    fs.writeFileSync(lock,String(process.pid),{flag:'wx'});
  }
  try {
    const state=fs.existsSync(ledger)?JSON.parse(read(ledger)):{};
    for(const [k,v] of Object.entries(state))expect(byId.has(k) && (active(v)||v.status==='done'),'Estado inválido '+k);
    if (command==='next'||command==='json'){
      const batch=available(state,external);
      if(command==='json')return console.log(JSON.stringify(batch,null,2));
      console.log(batch.map(t=>t.hito+' · '+t.id+' · '+t.title+' · '+t.review).join('\n')||'Sin tareas locales libres. Consultar status.');
      return;
    }
    if(command==='status'){
      for (const t of queue) console.log(t.hito,t.id,reason(t,state,external)||'libre',state[t.id]?.owner||'',state[t.id]?.updated||'');
      return;
    }
    if(command==='hitos'){
      for (const h of [...new Set(queue.map(t=>t.hito))]) {
        const group=queue.filter(t=>t.hito===h), done=group.filter(t=>state[t.id]?.status==='done');
        const open=group.filter(t=>state[t.id]?.status!=='done').map(t=>t.id+(active(state[t.id])?'*':''));
        console.log(h+' · '+done.length+'/'+group.length+(open.length?' · '+open.join(' '):''));
      }
      return;
    }
    if(command==='export')return console.log(JSON.stringify(state,null,2));
    expect(write,'Usar check, plan, next, json, status, hitos, export, show, claim, review, done o release');
    transition(state,command,id,user,evidence,external);
    const tmp=ledger+'.'+process.pid+'.tmp';
    fs.writeFileSync(tmp,JSON.stringify(state,null,2)+'\n',{flag:'wx'});
    fs.renameSync(tmp,ledger);
    console.log(id,state[id]?.status||'liberado');
  } finally {
    if(write)fs.unlinkSync(lock);
  }
}
try{main();}catch(error){console.error(error.message);process.exitCode=1;}
