const { open, OUT, URL } = require('./app04-lib.cjs');
const log = (...a) => console.log(...a);
(async () => {
  const { b, p, errs, reqs } = await open(1440, 900);
  const go = async (h) => { await p.goto('about:blank'); await p.goto(URL + h); await p.waitForSelector('#bsc-chat-app h1', { timeout: 15000 }); await p.waitForTimeout(1500); };
  // ---- Equipo: horario reversible de «uwoi7s» (usuario 1) ----
  await go('#/equipo/horarios');
  await p.getByRole('button', { name: 'Editar horario de uwoi7s' }).click();
  await p.getByRole('button', { name: 'Agregar tramo' }).click();
  await p.getByRole('button', { name: 'Agregar tramo' }).click();
  // Dos tramos que se cruzan: no sale ninguna petición.
  const before = reqs.length;
  await p.getByRole('button', { name: 'Guardar horario' }).click();
  log('cruce ->', await p.locator('[data-dialog-error]').innerText(), '| peticiones nuevas:', reqs.slice(before).filter((r) => r.startsWith('POST')).length);
  await p.screenshot({ path: `${OUT}/real-1440-equipo-cruce.png` });
  // Corrige: segundo tramo martes.
  await p.locator('[data-window]').nth(1).locator('select').selectOption('2');
  await p.locator('[data-available]').check();
  await p.getByRole('button', { name: 'Guardar horario' }).click();
  await p.waitForSelector('[data-status]:has-text("guardado")', { timeout: 8000 });
  log('estado ->', await p.locator('[data-status]').first().innerText());
  log('fila ->', (await p.locator('[data-member="1"]').innerText()).replace(/\n/g, ' | '));
  await p.screenshot({ path: `${OUT}/real-1440-equipo-guardado.png`, fullPage: true });
  // ---- Reparto: cambia y se restaura ----
  await p.locator('[data-auto]').check();
  await p.locator('[data-wait]').fill('20');
  await p.locator('[data-settings-save]').click();
  await p.waitForSelector('[data-settings-status]:has-text("Reparto guardado")', { timeout: 8000 });
  log('reparto ->', await p.locator('[data-settings-status]').innerText(), '| auto:', await p.locator('[data-auto]').isChecked(), '| min:', await p.locator('[data-wait]').inputValue());
  await p.screenshot({ path: `${OUT}/real-1440-equipo-reparto.png` });
  // ---- Proveedores: solo navegar y probar el formato, sin guardar ----
  await go('#/ajustes/proveedores');
  const input = p.locator('[data-provider="deepseek"] [data-input]');
  log('campo ->', await input.getAttribute('type'), await input.getAttribute('autocomplete'), 'valor inicial vacío:', (await input.inputValue()) === '');
  const w0 = reqs.filter((r) => r.startsWith('PUT') || r.startsWith('POST') && r.includes('providers')).length;
  await input.fill('corta');
  await p.locator('[data-provider="deepseek"] [data-save]').click();
  log('formato ->', await p.locator('[data-notice-text]').innerText(), '| campo vacío:', (await input.inputValue()) === '', '| escrituras a providers:', reqs.filter((r) => /providers/.test(r) && !r.startsWith('GET')).length - w0);
  await p.screenshot({ path: `${OUT}/real-1440-proveedores-formato.png` });
  const html = await p.content();
  log('HTML sin valores de clave (input value attrs):', !/<input[^>]*type="password"[^>]*value=/.test(html));
  // ---- Canales y auditoría (404 del servidor) ----
  await go('#/ajustes/canales'); await p.screenshot({ path: `${OUT}/real-1440-canales-404.png` });
  log('canales ->', await p.locator('[data-load-text]').innerText());
  await go('#/ajustes/privacidad'); await p.screenshot({ path: `${OUT}/real-1440-privacidad-404.png` });
  log('privacidad ->', await p.locator('[data-load-text]').innerText(), '| bloque privacidad:', await p.locator('[data-privacy-block]').count());
  // Redirecciones de las páginas antiguas
  for (const [pg, hash] of [['bsc-chat-channels', '#/ajustes/canales'], ['bsc-chat-providers', '#/ajustes/proveedores'], ['bsc-chat-privacy', '#/ajustes/privacidad'], ['bsc-chat-team', '#/equipo/horarios']]) {
    await p.goto('about:blank'); await p.goto('https://bsc.local/wp-admin/admin.php?page=' + pg); await p.waitForTimeout(1200);
    log('redirige', pg, '->', p.url().replace('https://bsc.local/wp-admin/', ''), p.url().endsWith(hash));
  }
  log('REQS', JSON.stringify(reqs.filter((r) => !/ control$/.test(r))));
  log('ERRS', JSON.stringify(errs.filter((e) => !/404/.test(e)).slice(0, 5)));
  await b.close();
})().catch((e) => { console.error('FALLÓ', e.message); process.exit(1); });
