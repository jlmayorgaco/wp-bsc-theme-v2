const { open, OUT, URL } = require('./app04-lib.cjs');
(async () => {
  const w = Number(process.argv[2] || 1440);
  const { b, p, errs, reqs } = await open(w, w === 390 ? 844 : 900);
  const routes = { canales: '#/ajustes/canales', proveedores: '#/ajustes/proveedores', privacidad: '#/ajustes/privacidad', equipo: '#/equipo/horarios' };
  for (const [name, hash] of Object.entries(routes)) {
    await p.goto('about:blank'); await p.goto(URL + hash); await p.waitForTimeout(3500);
    const h1 = await p.locator('h1').first().innerText().catch(() => '(sin h1)');
    const status = await p.locator('[data-status]').first().innerText().catch(() => '');
    const over = await p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    console.log(name, '| h1:', h1, '| status:', status, '| overflow:', over);
    await p.screenshot({ path: `${OUT}/real-${w}-${name}.png`, fullPage: true });
  }
  console.log('REQS', JSON.stringify(reqs)); console.log('ERRS', JSON.stringify(errs.slice(0, 8)));
  await b.close();
})();
