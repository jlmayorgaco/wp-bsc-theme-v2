const { chromium } = require('@playwright/test');
const fs = require('fs');
const path = require('path');
const dir = __dirname;
const OUT = 'C:/Users/walla/Local Sites/bsc/app/public/wp-content/themes/wp-bsc-theme-v2/docs/chat-bsc/evidencia/APP04-capturas';
async function open(width = 1440, height = 900) {
  const raw = fs.readFileSync(path.join(dir, 'cookie.txt'), 'utf8').trim();
  const b = await chromium.launch();
  const ctx = await b.newContext({ ignoreHTTPSErrors: true, viewport: { width, height } });
  await ctx.addCookies(raw.split('; ').map((kv) => { const i = kv.indexOf('='); return { name: kv.slice(0, i), value: kv.slice(i + 1), domain: 'bsc.local', path: '/', secure: true }; }));
  const p = await ctx.newPage();
  const errs = []; const reqs = [];
  p.on('pageerror', (e) => errs.push('pageerror ' + e.message));
  p.on('console', (m) => { if (m.type() === 'error') errs.push('console ' + m.text()); });
  p.on('response', (r) => { if (r.url().includes('bsc-chat/v1')) reqs.push(r.request().method() + ' ' + r.status() + ' ' + r.url().split('bsc-chat/v1/')[1].split('?')[0]); });
  return { b, ctx, p, errs, reqs };
}
const URL = 'https://bsc.local/wp-admin/admin.php?page=bsc-chat';
module.exports = { open, OUT, URL };
