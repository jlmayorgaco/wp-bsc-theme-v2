#!/usr/bin/env node
'use strict';
// Compare the versioned requirements with GitHub without changing either source.
const { execFileSync } = require('node:child_process');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { parse, validate } = require('./bsc-plan.cjs');
const { reconcilePlan } = require('./bsc-plan-github.cjs');
const commercial = require('./bsc-plan-issues.json');
const chat = require('../docs/chat-bsc/plan/backlog.json');
const reviews = require('../docs/chat-bsc/plan/estado.json');

function fetchIssues() {
  const query = 'query($cursor:String){repository(owner:"jlmayorgaco",name:"wp-bsc-theme-v2"){' +
    'issues(first:50,after:$cursor,orderBy:{field:CREATED_AT,direction:ASC}){' +
    'pageInfo{hasNextPage endCursor} nodes{number title body state stateReason closedAt ' +
    'parent{number} blockedBy(first:100){nodes{number} pageInfo{hasNextPage}}}}}}';
  const issues = [];
  let cursor = null;
  do {
    const raw = execFileSync('gh', ['api', 'graphql', '--input', '-'], {
      encoding: 'utf8', input: JSON.stringify({ query, variables: { cursor } }),
      maxBuffer: 16 * 1024 * 1024, windowsHide: true
    });
    const page = JSON.parse(raw).data.repository.issues;
    for (const item of page.nodes) {
      if (item.blockedBy.pageInfo.hasNextPage) throw Error('Bloqueos incompletos en #' + item.number);
      issues.push({
        ...item, state: item.state.toLowerCase(), state_reason: item.stateReason?.toLowerCase(),
        closed_at: item.closedAt, blocks: item.blockedBy.nodes.map(n => n.number)
      });
    }
    cursor = page.pageInfo.hasNextPage ? page.pageInfo.endCursor : null;
  } while (cursor);
  return issues;
}

function audit(issues) {
  const roadmap = readFileSync(join(__dirname, '..', 'ROADMAP_BSC.md'), 'utf8').replace(/\r\n/g, '\n');
  const plan = parse(roadmap);
  validate(plan);
  const rows = reconcilePlan([...plan.values()], commercial, issues);
  const byNumber = new Map(issues.map(i => [i.number, i]));
  const byCode = new Map(), errors = [];
  const completed = i => i.state === 'closed' && i.state_reason === 'completed';
  for (const item of issues) {
    const code = /^\[Chat BSC · ([A-Z]+\d{2,})\]/.exec(item.title)?.[1];
    if (code) {
      if (byCode.has(code)) errors.push('Código duplicado ' + code);
      byCode.set(code, item);
    }
    if (item.number === 219) continue;
    const seen = new Set();
    let parent = item;
    while (parent && parent.number !== 219 && !seen.has(parent.number)) {
      seen.add(parent.number);
      parent = byNumber.get(parent.parent?.number);
    }
    if (parent?.number !== 219) errors.push('#' + item.number + ' fuera de la jerarquía de #219');
  }
  const history = issues.filter(i => i.parent?.number === 286 && completed(i));
  const checkBlock = (item, n) => {
    if (!item.blocks.includes(n)) errors.push('Falta la dependencia #' + item.number + ' de #' + n);
  };
  for (const t of chat) {
    const item = byCode.get(t.id);
    const done = reviews[t.id]?.status === 'done';
    if (!item) {
      if (!done || !history.some(h => h.body.includes('/tickets/' + t.id + '.md)'))) {
        errors.push('Sin issue ni cierre histórico para ' + t.id);
      }
      continue;
    }
    const parent = byNumber.get(item.parent?.number);
    if (!parent?.title.startsWith('[Chat BSC · ' + t.hito + ']')) errors.push('Hito incorrecto en ' + t.id);
    if (done !== completed(item) || (!done && item.state !== 'open')) errors.push('Revisar cierre de ' + t.id);
    for (const dep of t.depends) {
      if (!reviews[dep] && byCode.has(dep)) checkBlock(item, byCode.get(dep).number);
    }
  }
  for (const row of rows) {
    if (row.done !== plan.get(row.id).done) errors.push('Revisar estado comercial de ' + row.id);
    for (const dep of row.deps) {
      if (!reviews[dep] && byCode.has(dep)) {
        for (const n of row.issues) checkBlock(byNumber.get(n), byCode.get(dep).number);
      }
    }
  }
  const store = byNumber.get(301)?.body || '';
  const reviewsById = new Map();
  for (const child of issues.filter(i => i.parent?.number === 301)) {
    for (const [, id] of child.body.matchAll(/^- \[[ xX]\] \[(BSC-RM-\d+)\]\(/gm)) {
      if (reviewsById.has(id)) errors.push('Revisión duplicada de ' + id);
      reviewsById.set(id, child.number);
    }
  }
  for (const [, id] of roadmap.matchAll(/^## (BSC-RM-\d+) - /gm)) {
    const rows = store.split('\n').filter(line => line.startsWith('| [' + id + ']('));
    if (rows.length !== 1) {
      errors.push('Se esperaba una fila para ' + id + ' en #301');
    } else if (rows[0].includes('Revisar evidencia por criterio')) {
      const review = reviewsById.get(id);
      const references = [...rows[0].matchAll(/#(\d+)\b/g)].map(match => Number(match[1]));
      if (!review || !references.includes(review)) errors.push('Revisar seguimiento de ' + id + ' en #301');
    }
  }
  return errors;
}

if (require.main === module) {
  try {
    const issues = fetchIssues();
    const errors = audit(issues);
    console.log(issues.length + ' issues · ' + Object.keys(commercial).length +
      ' fichas comerciales · ' + chat.length + ' fichas de Chat · ' + errors.length + ' diferencias');
    if (errors.length) throw Error(errors.join('\n'));
  } catch (error) {
    console.error(error.message);
    process.exitCode = 1;
  }
}
module.exports = { audit, fetchIssues };
