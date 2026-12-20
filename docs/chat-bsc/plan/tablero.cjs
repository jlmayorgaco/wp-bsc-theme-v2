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
const overlaps = (a,b) => a===b || a.startsWith(b+'/') || b.startsWith(a+'/');
const normalized = f => f.toLowerCase().replace(/\/$/,'');
const owned = (a,b) => a.files.some(x=>b.files.some(y=>overlaps(normalized(x),normalized(y))));
const snapshot = JSON.parse(read(path.join(__dirname,'estado.json')).replace(/^\uFEFF/,''));
function stateFromDisk(ledger) {
  const local=fs.existsSync(ledger)?JSON.parse(read(ledger)):{};
  return {...snapshot,...local};
}
function ancestry(id, ids=new Set()){
  if(!ids.has(id)){
    ids.add(id);
    for(const dep of byId.get(id).depends) ancestry(dep,ids);
  }
  return ids;
}
const active = record => ['claimed','review'].includes(record?.status);
function validate() {
  expect(byId.size === cards.length, 'Hay IDs repetidos');
  const names = fs.readdirSync(path.join(__dirname,'tickets')).filter(n => n.endsWith('.md'));
  expect(names.length === cards.length, 'Hay fichas de más o de menos');
  const index = read(path.join(__dirname,'INDICE.md'));
  const rows = new Set(index.split(/\r?\n/).filter(line=>line.startsWith('| [')));
  expect(rows.size===cards.length,'Comparar las filas de INDICE.md con backlog.json');
  const roadmap = read(path.join(__dirname,'ROADMAP-PRODUCCION.md'));
  for(const hito of new Set(cards.map(t=>t.hito))){
    const group = cards.filter(t=>t.hito===hito);
    const label = hito.startsWith('R') ? group[0].group : 'Base histórica';
    expect(index.includes('## '+hito+' · '+label+' ('+group.length+')'),'Recuento de índice incorrecto '+hito);
    if(hito.startsWith('R')){
      const section = roadmap.split('### '+hito+' · ')[1]?.split('### ')[0] || '';
      const ids = [...section.matchAll(/\]\(tickets\/([A-Z]+\d{2})\.md\)/g)].map(match=>match[1]);
      assert.deepEqual(ids.sort(),group.map(t=>t.id).sort(),'Revisar alcance en ROADMAP-PRODUCCION.md · '+hito);
    }
  }
  const contract = read(path.join(__dirname,'..','openapi.yaml'));
  const actual = Array.from(contract.matchAll(/^\s*operationId:\s*(\w+)\s*$/gm), m => m[1]);
  assert.deepEqual(cards.flatMap(t => t.operations).sort(), actual.sort(), 'Cobertura de OpenAPI incorrecta');
  for (const t of cards) {
    const id = t.id;
    expect(/^[A-Z]+\d{2}$/.test(id) && t.files.length, 'Identificador o alcance incorrecto '+id);
    expect(/^(H[0-8]|R[0-5])$/.test(t.hito), 'Hito incorrecto '+id);
    if(t.hito.startsWith('R')){
      expect(t.phase===t.hito && ['Luna','Sonnet','Haiku'].includes(t.agent),'Asignación incorrecta '+id);
      expect(t.files.includes(t.evidence) && t.evidence.endsWith('/'+id+'.md'),'Falta evidencia '+id);
      expect(t.baseline.every(k=>byId.get(k)?.hito.startsWith('H')),'Base incorrecta '+id);
      expect(t.external||t.depends.every(d=>!byId.get(d)?.external),'Bloqueo externo en tarea local '+id);
    } else {
      expect(t.followUp?.length && t.followUp.every(k=>byId.get(k)?.hito.startsWith('R') && (byId.get(k).baseline.includes(id)||byId.get(k).depends.includes(id))),'Falta continuidad '+id);
    }
    expect(new Set(t.depends).size===t.depends.length,'Dependencia repetida '+id);
    const text = read(file(id));
    if(t.agent){
      expect(t.regression?.length>0 && text.includes('## Referencias de implementación y pruebas de base'),'Falta prueba base '+id);
      for(const ref of t.regression){
        expect(/^(plugins\/bsc-chat\/tests\/(unit|integration)\/[A-Z]+\d{2}\.php|tests\/e2e\/smoke\/[\w.-]+\.spec\.js)$/.test(ref),'Referencia de prueba inválida '+id+' '+ref);
        const command=ref.endsWith('.php')?'tools/chat-test.sh '+path.basename(ref,'.php'):ref;
        expect(text.includes(command),'Falta comando de prueba '+id+' '+ref);
      }
    }
    const scope = !t.agent ? 'Histórico' : t.external ? 'Autorizado' : 'Local';
    const row = '| ['+id+'](tickets/'+id+'.md) | '+t.title+' | '+scope+' | '+(t.agent||'—')+' | '+t.depends.join(', ')+' |';
    expect(text.startsWith('# '+id+' · '+t.title) && rows.has(row), 'Índice incoherente '+id);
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
function available(state, external=false, model, goal) {
  const batch=[];
  const scope=goal ? ancestry(goal) : null;
  for (const t of queue) {
    if (scope && !scope.has(t.id)) continue;
    if ((!model||model===t.agent) && !reason(t,state,external) && !batch.some(x=>owned(t,x))) batch.push(t);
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
  assert.equal(owned({files:['ui/src/']},{files:['UI/src/a.jsx']}),true);
  assert.equal(owned({files:['ui/src']},{files:['ui/src2/a.jsx']}),false);
  const local=ancestry('FIN01'),full=ancestry('FIN02');
  const baseline=cards.filter(t=>t.hito.startsWith('H'));
  for(const t of baseline) expect(snapshot[t.id]?.status==='done','Falta cierre histórico '+t.id);
  for(const [id,entry] of Object.entries(snapshot)){
    expect(byId.has(id)&&entry.status==='done','Instantánea solo admite cierres revisados '+id);
    expect(byId.get(id).depends.every(d=>snapshot[d]?.status==='done'),'Cierre sin dependencias '+id);
  }
  const demo=ancestry('SIM03');
  for(const t of available(snapshot,false,null,'SIM03')){
    expect(demo.has(t.id) && !t.external,'Fuera del objetivo SIM03 '+t.id);
  }
  const working={...snapshot};
  let localWaves=0;
  for(const t of cards.filter(t=>t.hito.startsWith('R'))){
    expect(full.has(t.id),'Fuera del cierre completo '+t.id);
    expect(local.has(t.id)===!t.external,'Alcance local incorrecto '+t.id);
  }
  for(let batch=available(working);batch.length;batch=available(working)){
    localWaves++;
    for(const t of batch) transition(working,'claim',t.id,'local');
    for(const t of batch){
      transition(working,'review',t.id,'local',t.evidence);
      transition(working,'done',t.id,'reviewer','evidence-'+t.id);
    }
  }
  expect(working.FIN01?.status==='done' && cards.every(t=>t.external||working[t.id]?.status==='done'),'Trabajo local bloqueado');
  console.log('Desde la instantánea · '+localWaves+' tandas locales hasta FIN01 · '+cards.filter(t=>t.external&&!snapshot[t.id]).length+' externas pendientes');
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
  console.log('Validación correcta · '+cards.length+' fichas · '+waves+' tandas desde cero · '+cards.flatMap(t=>t.operations).length+' operaciones de la API base');
}
function main() {
  const args=process.argv.slice(2);
  const [command='next',id,user,evidence]=args.filter(a=>!a.startsWith('--'));
  const model=args.find(a=>a.startsWith('--agent='))?.slice(8);
  const goal=args.find(a=>a.startsWith('--objetivo='))?.slice('--objetivo='.length);
  expect(goal===undefined || (['next','json'].includes(command) && byId.get(goal)?.agent),'Usar --objetivo=ID con next o json e indicar una ficha R');
  const limit=Number(args.find(a=>a.startsWith('--limit='))?.slice(8)??cards.length);
  expect(!model||['Luna','Haiku','Sonnet'].includes(model),'Agente desconocido');
  expect(Number.isInteger(limit)&&limit>0,'Límite de tareas inválido');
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
    const state=stateFromDisk(ledger);
    for(const [k,v] of Object.entries(state))expect(byId.has(k) && (active(v)||v.status==='done'),'Estado inválido '+k);
    if(command==='resumen'){
      const pending=cards.filter(t=>state[t.id]?.status!=='done');
      const outside=pending.filter(t=>t.external).length;
      console.log(cards.length+' fichas · '+(cards.length-pending.length)+' cierres · '+pending.length+' por aceptar');
      console.log((pending.length-outside)+' locales · '+outside+' con autorización externa');
      for(const task of pending.filter(t=>active(state[t.id]))) console.log(task.id,state[task.id].status,state[task.id].owner);
      return;
    }
    if(command==='brief'){
      const t=byId.get(id);
      expect(t?.agent,'Indicar una ficha vigente de R0 a R5');
      const root=path.resolve(__dirname,'../../..');
      const exists=name=>fs.existsSync(path.join(root,name));
      const missing=t.regression.filter(f=>!exists(f));
      expect(!missing.length,'No está la prueba de base en esta copia · '+missing.join(', '));
      return console.log(JSON.stringify({
        ticket:t,
        status:reason(t,state,external)||'libre',
        owner:state[id]?.owner||null,
        editable:t.files.filter(exists),
        planned:t.files.filter(f=>!exists(f)),
        prerequisites:t.depends.map(key=>({id:key,title:byId.get(key).title,status:state[key]?.status||'pendiente'})),
        instructions:read(path.join(__dirname,'AGENTES.md')).split('## Mensaje para quien implementa')[1].split('## Mensaje para quien revisa')[0].trim().replace('{ID}',id).replace('{ALIAS}',state[id]?.owner||'{ALIAS}'),
        specification:read(file(id))
      },null,2));
    }
    if (command==='next'||command==='json'){
      const batch=available(state,external,model,goal).slice(0,limit);
      if(command==='json')return console.log(JSON.stringify(batch,null,2));
      console.log(batch.map(t=>t.hito+' · '+t.id+' · '+t.title+' · '+t.agent+' · '+t.review+(t.external?' · externo':'')).join('\n')||'Sin tareas locales libres. Consultar status.');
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
    if(command==='export')return console.log(JSON.stringify(Object.fromEntries(Object.entries(state).filter(([,entry])=>entry.status==='done')),null,2));
    expect(write,'Usar check, plan, next, json, brief, resumen, status, hitos, export, show, claim, review, done o release');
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
