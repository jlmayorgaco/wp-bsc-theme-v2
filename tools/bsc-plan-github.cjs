'use strict';
// One commercial ticket can require more than one completed GitHub issue.
function reconcilePlan(rows, links, issues) {
  const found = new Map(), expected = new Set(Object.values(links).flat());
  if (rows.length !== Object.keys(links).length || !rows.length || !Array.isArray(issues)) throw Error('Mapa comercial incompleto.');
  if (expected.size !== Object.values(links).flat().length) throw Error('Issue repetido en el mapa.');
  for (const issue of issues) {
    if (!expected.has(issue.number)) continue;
    if (issue.pull_request || found.has(issue.number) || !['open', 'closed'].includes(issue.state)) throw Error('Respuesta de GitHub inválida.');
    found.set(issue.number, issue);
  }
  const state = new Map(rows.map(row => {
    const ids = links[row.id];
    if (!ids?.length) throw Error('Falta el vínculo de '+row.id);
    const tasks = ids.map(n => found.get(n));
    if (tasks.some(t => !t || !t.body?.includes('<!-- bsc-plan '+row.id+' -->'))) throw Error('Comprobar vínculos de '+row.id);
    const done = tasks.every(t => t.state === 'closed' && t.state_reason === 'completed');
    return [row.id, {done, issues:ids, updated:done ? tasks.map(t => t.closed_at).sort().at(-1) : null}];
  }));
  return rows.map(row => ({
    ...row, ...state.get(row.id),
    pending:row.deps.filter(id => state.has(id) ? !state.get(id).done : row.pending.includes(id))
  }));
}

const apiRoot = 'https://api.github.com/repos/jlmayorgaco/wp-bsc-theme-v2/issues';
async function fetchPlanIssues(headers = {}) {
  const items = [];
  for (let page=1; page<=10; page++) {
    const url = apiRoot+'?state=all&labels=plan%20comercial&per_page=100&page='+page;
    const response = await fetch(url, {headers, credentials:'omit', referrerPolicy:'no-referrer', redirect:'error', cache:'no-store', signal:AbortSignal.timeout(12000)});
    if (!response.ok) throw Error('GitHub HTTP '+response.status);
    const batch = await response.json();
    if (!Array.isArray(batch)) throw Error('GitHub no devolvió una lista.');
    items.push(...batch);
    if (batch.length<100) return items;
  }
  throw Error('Paginación incompleta.');
}

function liveBar(rows) {
  const closed = rows.filter(r=>r.done).length;
  const line = rows.map(r=>r.done ? '█' : r.progress ? '▒' : '·').join('');
  return '['+line+'] '+closed+'/'+rows.length+' cerrados ('+(100*closed/rows.length).toFixed(1).replace('.',',')+' %) · '+(rows.length-closed)+' pendientes';
}

function replaceProgress(body, rows) {
  const start='<!-- bsc:progress:start -->', end='<!-- bsc:progress:end -->';
  if (body.split(start).length !== 2 || body.split(end).length !== 2 || body.indexOf(start)>body.indexOf(end)) throw Error('Marcadores de #78 inválidos.');
  return body.slice(0,body.indexOf(start)+start.length)+'\n\n~~~text\n'+liveBar(rows)+'\n~~~\n\n'+body.slice(body.indexOf(end));
}

async function githubBar(tickets, update=false) {
  const headers = {Accept:'application/vnd.github+json'};
  if (update) {
    if (!process.env.GITHUB_TOKEN || process.env.GITHUB_REPOSITORY !== 'jlmayorgaco/wp-bsc-theme-v2') throw Error('Se requiere el entorno del repositorio.');
    headers.Authorization='Bearer '+process.env.GITHUB_TOKEN;
  }
  const rows = reconcilePlan([...tickets.values()],require('./bsc-plan-issues.json'),await fetchPlanIssues(headers));
  console.log('GitHub · '+liveBar(rows));
  if (!update) return;
  const response = await fetch(apiRoot+'/78',{headers,redirect:'error'});
  if (!response.ok) throw Error('Lectura de #78 fallida.');
  const root = await response.json();
  const body = replaceProgress(root.body,rows);
  if (body===root.body) return;
  const patch = await fetch(apiRoot+'/78',{method:'PATCH',headers:{...headers,'Content-Type':'application/json'},body:JSON.stringify({body}),redirect:'error'});
  if (!patch.ok || (await patch.json()).body!==body) throw Error('Actualización de #78 fallida.');
}
module.exports = {reconcilePlan,fetchPlanIssues,liveBar,replaceProgress,githubBar};
