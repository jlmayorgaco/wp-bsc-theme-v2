#!/usr/bin/env node
// Read-only view of the commercial roadmap and its dependencies on Chat BSC.
'use strict';
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8').replace(/\r\n/g, '\n');
const chat = JSON.parse(read('docs/chat-bsc/plan/estado.json'));
const backlog = new Map(JSON.parse(read('docs/chat-bsc/plan/backlog.json')).map(t => [t.id,t]));

function parse(markdown) {
  const parts = markdown.split(/<!-- bsc-plan:(?:start|end) -->/);
  if (parts.length !== 3 || !parts[1].includes('###### ')) throw Error('Bloque del plan ausente o duplicado.');
  const tickets = new Map();
  let phase;
  for (const block of parts[1].trim().split(/\n+(?=^#####)/m)) {
    const lines = block.trim().split('\n');
    if (lines[0].startsWith('##### Fase ')) {
      phase = lines[0].slice(6);
      continue;
    }
    const title = /^###### ([A-Z]+-\d{2}) · (.+)$/.exec(lines[0]);
    const fields = /^- \[([ x])\] (P[012]) · (.+) · (\d+(?:–\d+)?) d · Depende de (.+)$/m.exec(block);
    if (!title || !phase || !fields || !block.includes('- **Aceptación.** ')) throw Error('Ficha inválida en ' + lines[0]);
    const [,id,name] = title;
    if (tickets.has(id)) throw Error('Identificador duplicado ' + id);
    const done = fields[1] === 'x';
    if (done && !/^- Evidencia · \S.+/m.test(block)) throw Error('Falta evidencia de ' + id);
    const deps = fields[5] === '-' ? [] : fields[5].split(', ');
    const progress = /^- Avance · (.+)$/m.exec(block)?.[1];
    const blocker = /^- Bloqueo · (.+)$/m.exec(block)?.[1];
    if (done && blocker) throw Error('Queda un bloqueo registrado en ' + id);
    tickets.set(id, {id, name, done, progress, blocker, phase, priority:fields[2], deps, text:block.trim()});
  }
  return tickets;
}

function validate(tickets) {
  const visited = new Set();
  const active = new Set();
  function visit(id) {
    if (visited.has(id)) return;
    if (active.has(id)) throw Error('Ciclo en ' + id);
    const item = tickets.get(id);
    if (!item) {
      if (!backlog.has(id) || !fs.existsSync(path.join(root,'docs/chat-bsc/plan/tickets', id+'.md'))) {
        throw Error('Dependencia desconocida ' + id);
      }
      return;
    }
    active.add(id);
    for (const d of item.deps) visit(d);
    active.delete(id);
    visited.add(id);
    item.pending = item.deps.filter(d => tickets.has(d) ? !tickets.get(d).done : chat[d]?.status !== 'done');
    if (item.done && item.pending.length) throw Error(id + ' cerrado antes de ' + item.pending.join(', '));
  }
  for (const id of tickets.keys()) visit(id);
}

function summarizeProgress(tickets) {
  const all = [...tickets.values()];
  const done = all.filter(t => t.done).length;
  const partial = all.filter(t => !t.done && t.progress).length;
  return {
    total: all.length, done, partial, remaining: all.length - done - partial,
    percent: all.length ? Math.round(1000 * done / all.length) / 10 : 0,
    bar: all.map(t => t.done ? '█' : t.progress ? '▒' : '·').join('')
  };
}

function main(action) {
  const tickets = parse(read('ROADMAP_BSC.md'));
  validate(tickets);
  const all = [...tickets.values()];
  const open = all.filter(t => !t.done);
  const ready = open.filter(t => !t.pending.length);
  const active = open.filter(t => t.progress);
  const blocked = open.filter(t => t.blocker);
  const summary = all.length+' tickets · '+(all.length-open.length)+' cerrados · '+active.length+' con avances · '+ready.length+' sin tickets previos · '+blocked.length+' con bloqueo externo';
  if (action === 'check') return console.log(summary);
  if (action === 'bloqueos') {
    for (const t of open) {
      const blockers = [t.blocker, t.pending.length ? 'Depende de '+t.pending.join(', ') : ''].filter(Boolean);
      if (blockers.length) console.log(t.id+' · '+blockers.join(' · '));
    }
    return;
  }
  if (action === 'barra' && !process.argv.includes('--local')) {
    const update = process.argv.includes('--actualizar-78');
    return require('./bsc-plan-github.cjs').githubBar(tickets, update).catch(error => {
      console.error('Sin sincronización con GitHub · '+error.message);
      process.exitCode = 1;
      if (!update) {
        console.error('Referencia local, sin confirmar en GitHub');
        console.log(summarizeProgress(tickets));
      }
    });
  }
  if (action === 'barra') {
    const {total, done, partial, remaining, percent, bar} = summarizeProgress(tickets);
    console.log(`[${bar}] ${done}/${total} cerrados (${percent} %)`);
    console.log(`█ ${done} con evidencia · ▒ ${partial} con avances · · ${remaining} sin avance registrado`);
    return;
  }
  if (action === 'progress') {
    console.log(summary);
    for (const t of active) console.log(t.id+' · '+t.progress);
    return;
  }
  if (action === 'next' || action === 'list') {
    console.log(summary);
    for (const t of action === 'next' ? ready : all) {
      const suffix = t.done ? ' · cerrado' : t.pending.length ? ' · espera '+t.pending.join(', ') : '';
      const blocker = t.blocker ? ' · Bloqueo · '+t.blocker : '';
      console.log(t.id+' · '+t.priority+' · '+t.name+(t.progress && !t.done ? ' · avance registrado' : '')+suffix+blocker);
    }
    return;
  }
  const t = tickets.get(action.toUpperCase());
  if (!t) throw Error('Usa check, barra, bloqueos, progress, next, list o el identificador de una ficha.');
  console.log(t.phase+'\n'+t.text);
  for (const id of t.pending) {
    const origin = tickets.get(id) || backlog.get(id);
    console.log('Pendiente · '+id+' · '+(origin.name || origin.title)+(origin.external ? ' · externo' : ''));
  }
}

if (require.main === module) {
  try { main(process.argv[2] || 'next'); }
  catch (e) { console.error(e.message); process.exitCode = 1; }
}
module.exports = {parse, validate, summarizeProgress};
