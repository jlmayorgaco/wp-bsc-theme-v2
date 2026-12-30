#!/usr/bin/env node
// Procesa exportaciones individuales de WhatsApp sin red ni archivos de salida.
// El informe solo contiene conteos, meses y tiempos. Nunca imprimir excepciones con rutas.
'use strict';
const fs = require('node:fs');
const path = require('node:path');
const {createHash} = require('node:crypto');

const day = 86400000;
const minimum = 5;
const clean = s => s.replace(/[\u200e\u200f\u202a-\u202e\u2066-\u2069\ufeff]/gu, '').replace(/[\u00a0\u202f]/gu, ' ');
const alias = s => clean(s).trim().toLowerCase().normalize('NFC');
const stamp = /^\[?(\d{1,2})[./-](\d{1,2})[./-](\d{2}|\d{4})[,\s]+(\d{1,2}):(\d\d)(?::(\d\d))?\s*([ap]\.?\s*m\.?)?\]?\s*(?:[-–]\s*)?(.+)$/i;
const topics = {
  precio: /\b(precios?|cuanto (?:vale|cuesta|sale)|car[oa]s?|descuentos?|promocion|presupuesto)\b/,
  envio: /\b(envios?|fletes?|despachos?|entregas?|domicilio|guia|transportadora)\b/,
  stock: /\b(stock|agotad[oa]s?|disponib(?:le|les|ilidad)|existencias?|reposicion|tienen)\b/,
  pago: /\b(pag[oa]s?|pagar|transferencia|wompi|tarjeta|pse|nequi)\b/,
  taller: /\b(taller(?:es)?|cupos?|inscripcion|entradas?)\b/
};

// Use UTC as a neutral clock for dates already expressed in the phone's local time.
function time(match, format) {
  const [,a,b,y,h,m,s,meridian] = match;
  const [d,month] = format === 'dmy' ? [+a,+b] : [+b,+a];
  const year = y.length === 2 ? 2000 + Number(y) : Number(y);
  let hour = Number(h);
  if (meridian) {
    if (!hour || hour > 12) return NaN;
    hour = hour % 12 + (/^p/i.test(meridian) ? 12 : 0);
  }
  if (year < 2009 || year > 2099 || hour > 23 || +m > 59 || +s > 59 || month < 1 || month > 12) return NaN;
  const t = Date.UTC(year,month-1,d,hour,+m,Number(s || 0));
  return new Date(t).getUTCDate() === d ? t : NaN;
}

function parseChat(txt, team, format) {
  const events = [];
  const speakers = new Set();
  let contacts = 0, agents = 0, current;
  for (const line of clean(txt).split(/\r?\n/)) {
    const match = stamp.exec(line.trim());
    if (!match) {
      if (current && !current.out) current.text += ' ' + line;
      continue;
    }
    current = null;
    const pair = /^(.{1,160}?):\s+(.*)/.exec(match[8]);
    if (!pair) continue; // avisos del sistema
    const when = time(match, format);
    if (!Number.isFinite(when) || (events.length && when < events.at(-1).when)) return 'fecha';
    const name = alias(pair[1]);
    const out = team.has(name);
    if (!speakers.has(name)) {
      speakers.add(name);
      if (out) agents++;
      else contacts++;
    }
    if (contacts > 1 || agents > 1) return 'variosRemitentes';
    current = {when, out, text:out ? '' : pair[2]};
    events.push(current);
  }
  if (!events.length) return 'formato';
  if (agents !== 1 || contacts !== 1) return 'sinAmbosRoles';
  return events;
}

function episodes(events) {
  const results = [];
  let last = -Infinity, active;
  for (const {when,out,text} of events) {
    if (when-last > day) active = null;
    last = when;
    if (out) {
      if (active && active.reply == null && when-active.start <= day) active.reply = (when-active.start)/60000;
      continue;
    }
    if (!active) {
      active = {start:when, tags:new Set()};
      results.push(active);
    }
    const plain = text.toLowerCase().normalize('NFD').replace(/\p{M}/gu,'');
    for (const [key, pattern] of Object.entries(topics)) if (pattern.test(plain)) active.tags.add(key);
  }
  return results;
}

function median(arr) {
  const sorted = [...arr].sort((a,b) => a-b);
  const i = Math.floor(sorted.length/2);
  return Math.round(sorted.length%2 ? sorted[i] : (sorted[i-1]+sorted[i])/2);
}

function summarize(entries, team, format) {
  const seen = new Set(), months = new Map();
  const excluded = {duplicado:0, formato:0, variosRemitentes:0, sinAmbosRoles:0, fecha:0};
  let accepted = 0;
  for (const txt of entries) {
    const signature = createHash('sha256').update(clean(txt).replace(/\r\n/g,'\n').trim()).digest('hex');
    if (seen.has(signature)) { excluded.duplicado++; continue; }
    seen.add(signature);
    const events = parseChat(txt,team,format);
    if (typeof events === 'string') { excluded[events]++; continue; }
    const id = ++accepted;
    for (const e of episodes(events)) {
      const key = new Date(e.start).toISOString().slice(0,7);
      if (!months.has(key)) months.set(key, []);
      months.get(key).push({id,...e});
    }
  }
  const stats = {aceptados:accepted,descartados:excluded,mesesOmitidos:0,meses:[]};
  const count = rows => new Set(rows.map(r=>r.id)).size;
  for (const key of [...months.keys()].sort()) {
    const rows = months.get(key);
    if (count(rows) < minimum) {stats.mesesOmitidos++; continue;}
    const replies = rows.filter(e => e.reply != null);
    const tags = {};
    for (const k of Object.keys(topics)) {
      const subset = rows.filter(e=>e.tags.has(k));
      tags[k] = count(subset) >= minimum ? subset.length : null;
    }
    stats.meses.push({
      mes:key, archivosConConsulta:count(rows), episodios:rows.length,
      conReplicaEn24h:replies.length,
      medianaMinHastaReplica:count(replies) >= minimum ? median(replies.map(e=>e.reply)) : null,
      episodiosConMencion:tags
    });
  }
  return stats;
}

function run(folder, format = 'dmy') {
  if (!folder || !['dmy','mdy'].includes(format)) throw Error();
  const real = fs.realpathSync(folder);
  const web = path.resolve(__dirname,'../../../..');
  const rel = path.relative(web,real);
  if (!path.isAbsolute(rel) && rel !== '..' && !rel.startsWith('..'+path.sep)) throw Error();
  const files = fs.readdirSync(real,{withFileTypes:true}).filter(f=>f.isFile() && /\.txt$/i.test(f.name));
  const own = files.find(f=>f.name.toLowerCase() === 'equipo.txt');
  if (!own || files.length < 2) throw Error();
  const read = f => fs.readFileSync(path.join(real,f.name),'utf8');
  const team = new Set(read(own).split(/\r?\n/).map(alias).filter(Boolean));
  if (!team.size) throw Error();
  function* chats() { for (const f of files) if (f !== own) yield read(f); }
  return summarize(chats(),team,format);
}

if (require.main === module) {
  try {
    console.log(JSON.stringify(run(...process.argv.slice(2)),null,2));
  } catch {
    console.error('Revisa la carpeta privada fuera de la web, equipo.txt, los TXT individuales UTF-8 y el formato dmy o mdy.');
    process.exitCode=1;
  }
}
module.exports = {parseChat,episodes,summarize,run};
