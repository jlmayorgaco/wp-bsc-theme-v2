// OPS04: interacción real en https://bsc.local: un turno del campo de pruebas, guardarlo como caso y crear/borrar un borrador de conocimiento.
// Uso: NODE_PATH=<tema>/node_modules node ops04-interaccion.cjs <archivo-cookie> <carpeta-de-capturas>
const { chromium } = require('@playwright/test');
const fs = require('fs');
(async () => {
  const raw = fs.readFileSync(process.argv[2], 'utf8').trim();
  const out = process.argv[3];
  const b = await chromium.launch();
  const ctx = await b.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1440, height: 1000 } });
  await ctx.addCookies(raw.split('; ').map((kv) => { const i = kv.indexOf('='); return { name: kv.slice(0, i), value: kv.slice(i + 1), domain: 'bsc.local', path: '/', secure: true }; }));
  const p = await ctx.newPage();
  const calls = [];
  p.on('response', (r) => { if (r.url().includes('/wp-json/bsc-chat/v1') && r.request().method() !== 'GET') calls.push(r.request().method() + ' ' + r.url().split('/v1')[1] + ' ' + r.status()); });
  await p.goto('https://bsc.local/wp-admin/admin.php?page=bsc-chat#/asistente/pruebas');
  await p.waitForTimeout(2500);
  await p.locator('textarea').last().fill('hola, tienen super cica toner?');
  await p.locator('[data-send]').click();
  await p.waitForTimeout(2500);
  await p.screenshot({ path: out + '/pruebas_turno.png' });
  await p.locator('[data-save]').click();
  await p.waitForTimeout(800);
  await p.screenshot({ path: out + '/pruebas_guardar_caso.png' });
  await p.goto('https://bsc.local/wp-admin/admin.php?page=bsc-chat#/asistente/conocimiento');
  await p.waitForTimeout(2000);
  await p.locator('[data-new]').click();
  await p.locator('#bsc-knowledge-title').fill('Prueba OPS04 (borrar)');
  await p.locator('#bsc-knowledge-body').fill('Texto de prueba del ticket OPS04.');
  await p.screenshot({ path: out + '/conocimiento_editor.png' });
  const saves = await p.locator('button').allInnerTexts();
  console.log('botones del editor:', JSON.stringify(saves.filter((t) => /guardar|borrador|publicar/i.test(t))));
  await p.locator('button', { hasText: /borrador/i }).first().click();
  await p.waitForTimeout(2000);
  await p.screenshot({ path: out + '/conocimiento_guardado.png' });
  console.log(JSON.stringify(calls, null, 1));
  await b.close();
})();
