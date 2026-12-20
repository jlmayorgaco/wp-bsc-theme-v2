// OPS05: recorre campañas, calendario, reportes y automatizaciones contra https://bsc.local, crea un borrador desde la interfaz,
// arma su audiencia, abre sus resultados y falla si alguna petición REST del chat responde 4xx/5xx o la página lanza un error.
// Uso: NODE_PATH=<tema>/node_modules node ops05-secciones.cjs <archivo-cookie> <carpeta-de-capturas>
const { chromium } = require('@playwright/test');
const fs = require('fs');
(async () => {
  const raw = fs.readFileSync(process.argv[2], 'utf8').trim();
  const out = process.argv[3];
  const b = await chromium.launch();
  const ctx = await b.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1440, height: 900 } });
  await ctx.addCookies(raw.split('; ').map((kv) => { const i = kv.indexOf('='); return { name: kv.slice(0, i), value: kv.slice(i + 1), domain: 'bsc.local', path: '/', secure: true }; }));
  const p = await ctx.newPage();
  const bad = []; const errs = []; const seen = [];
  p.on('response', (r) => { if (r.url().includes('/wp-json/bsc-chat/v1')) { const line = r.request().method() + ' ' + decodeURIComponent(r.url().split('/v1')[1]).slice(0, 90) + ' ' + r.status(); seen.push(line); if (r.status() >= 400) bad.push(line); } });
  p.on('pageerror', (e) => errs.push(e.message));
  const open = async (hash) => { await p.goto('https://bsc.local/wp-admin/admin.php?page=bsc-chat#/' + hash); await p.waitForTimeout(2500); };
  const text = async () => (await p.locator('#bsc-chat-app').innerText()).replace(/\s+/g, ' ').slice(0, 170);
  const sections = ['campanas', 'campanas/calendario', 'reportes', 'reportes/demanda', 'automatizaciones/seguimiento/automatizaciones'];
  for (const s of sections) {
    const before = bad.length;
    await open(s);
    await p.screenshot({ path: out + '/' + s.replace(/\//g, '_') + '.png' });
    console.log(s.padEnd(48), bad.length === before ? 'sin 4xx/5xx' : 'ERRORES ' + bad.slice(before).join(' | '), '::', await text());
  }
  // Reportes: los cinco tipos y el filtro por canal.
  await open('reportes');
  for (const kind of ['campaigns', 'service', 'products', 'hours', 'comments']) {
    const before = bad.length;
    await p.locator('[data-kind="' + kind + '"]').first().click();
    await p.waitForTimeout(1500);
    await p.screenshot({ path: out + '/reportes_' + kind + '.png' });
    console.log(('reportes/' + kind).padEnd(48), bad.length === before ? 'sin 4xx/5xx' : 'ERRORES ' + bad.slice(before).join(' | '));
  }
  // Borrador desde la interfaz.
  const before = bad.length;
  await open('campanas/nueva');
  await p.locator('input[name="recipe"][value="lapsed"]').check();
  await p.locator('[data-name]').fill('OPS05 borrador sintetico');
  const d = new Date(Date.now() + 5 * 86400000); const day = d.toISOString().slice(0, 10);
  await p.locator('[data-date]').fill(day);
  await p.locator('[data-time]').fill('10:00');
  for (let i = 0; i < 3; i++) { await p.locator('[data-next]').click(); await p.waitForTimeout(300); }
  await p.screenshot({ path: out + '/campanas_nueva_resumen.png' });
  await p.locator('[data-create]').click();
  try { await p.waitForSelector('[data-created]', { timeout: 15000 }); } catch (e) { await p.screenshot({ path: out + '/campanas_crear_fallo.png' }); console.log('NO SE CREO', bad.join(' | '), '::', await text(), await p.locator('[role=alert]').allInnerTexts()); throw e; }
  await p.screenshot({ path: out + '/campanas_borrador_creado.png' });
  await p.locator('[data-audience]').click();
  await p.waitForTimeout(2500);
  await p.screenshot({ path: out + '/campanas_audiencia.png' });
  console.log('borrador: crear y armar audiencia'.padEnd(48), bad.length === before ? 'sin 4xx/5xx' : 'ERRORES ' + bad.slice(before).join(' | '), '::', await text());
  await open('campanas');
  const rows = await p.locator('[data-results]').count();
  console.log('lista con borradores:', rows);
  const beforeRes = bad.length;
  await p.locator('[data-results]').first().click();
  await p.waitForTimeout(2500);
  await p.screenshot({ path: out + '/campanas_resultados.png' });
  console.log('resultados de la campaña'.padEnd(48), bad.length === beforeRes ? 'sin 4xx/5xx' : 'ERRORES ' + bad.slice(beforeRes).join(' | '), '::', await text());
  console.log('pageerrors', JSON.stringify(errs.slice(0, 5)));
  console.log('respuestas con error', JSON.stringify(bad));
  console.log('peticiones:', seen.length);
  fs.writeFileSync(out + '/peticiones.txt', seen.join('\n') + '\n');
  await b.close();
  process.exit(bad.length || errs.length ? 1 : 0);
})();
