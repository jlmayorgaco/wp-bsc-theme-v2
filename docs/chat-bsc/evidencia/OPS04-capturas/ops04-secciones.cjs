// OPS04: recorre las secciones de la app contra https://bsc.local y falla si alguna petición REST del chat responde 4xx/5xx.
// Uso: NODE_PATH=<tema>/node_modules node ops04-secciones.cjs <archivo-cookie> <carpeta-de-capturas>
const { chromium } = require('@playwright/test');
const fs = require('fs');
(async () => {
  const raw = fs.readFileSync(process.argv[2], 'utf8').trim();
  const out = process.argv[3];
  const b = await chromium.launch();
  const ctx = await b.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1440, height: 900 } });
  await ctx.addCookies(raw.split('; ').map((kv) => { const i = kv.indexOf('='); return { name: kv.slice(0, i), value: kv.slice(i + 1), domain: 'bsc.local', path: '/', secure: true }; }));
  const p = await ctx.newPage();
  const bad = []; const errs = [];
  p.on('response', (r) => { if (r.url().includes('/wp-json/bsc-chat/v1') && r.status() >= 400) bad.push(r.request().method() + ' ' + r.url().split('/v1')[1] + ' ' + r.status()); });
  p.on('pageerror', (e) => errs.push(e.message));
  const sections = ['asistente/pruebas', 'asistente/conocimiento', 'asistente/personalidad', 'asistente/guias', 'asistente/autonomia', 'ajustes/canales', 'ajustes/privacidad', 'ajustes/proveedores', 'automatizaciones/seguimiento', 'automatizaciones/acciones', 'conversaciones', 'inicio'];
  for (const s of sections) {
    const before = bad.length;
    await p.goto('https://bsc.local/wp-admin/admin.php?page=bsc-chat#/' + s);
    await p.waitForTimeout(2500);
    const text = (await p.locator('#bsc-chat-app').innerText()).replace(/\s+/g, ' ').slice(0, 160);
    await p.screenshot({ path: out + '/' + s.replace(/\//g, '_') + '.png' });
    console.log(s.padEnd(32), bad.length === before ? 'sin 4xx/5xx' : 'ERRORES ' + bad.slice(before).join(' | '), '::', text);
  }
  console.log('pageerrors', JSON.stringify(errs.slice(0, 5)));
  console.log('respuestas con error', JSON.stringify(bad));
  await b.close();
})();
