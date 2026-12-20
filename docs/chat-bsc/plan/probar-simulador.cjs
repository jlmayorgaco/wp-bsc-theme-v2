'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { pathToFileURL } = require('node:url');
const { chromium } = require('playwright');

async function verify(browser, width, height) {
  const page = await browser.newPage({ viewport: { width, height } });
  const failures = [];
  page.on('pageerror', error => failures.push(error.message));
  await page.route(/^https?:/, route => {
    failures.push('El simulador intentó acceder a la red');
    return route.abort();
  });
  await page.goto(pathToFileURL(path.join(__dirname, 'simulador.html')).href);
  const picker = page.locator('#story');
  const cases = [6, 4, 3, 4, 4];
  assert.equal(await picker.locator('option').count(), cases.length);
  const role = page.locator('.rolebar button');
  let count = 0;
  const read = id => page.locator('#' + id).textContent();
  const click = id => page.locator('#' + id).click({ timeout: 3000 });
  for (const [index, length] of cases.entries()) {
    await picker.selectOption(String(index));
    for (let i = 0; i < length; i++) {
      for (let n = 0; n < 3; n++) {
        await role.nth(n).click();
        assert.equal(await role.nth(n).getAttribute('aria-pressed'), 'true');
        assert.ok((await read('progress')).includes('Paso '+(i+1)+' de '+length));
        if (n === 0) assert.doesNotMatch(await read('feed'), /Nota privada|Consultar el lote/);
        if (n === 2) assert.match(await read('values'), /Sin conexión/);
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'Desbordamiento horizontal');
        count++;
      }
      for (const href of await page.locator('#refs a').evaluateAll(links => links.map(a => a.getAttribute('href')))) {
        assert.match(href, /^tickets\/[A-Z]+\d{2}\.md$/);
        assert.ok(fs.existsSync(path.join(__dirname,href)),href);
      }
      const action = await read('problem');
      await click('problem');
      assert.ok(await page.locator('#problem').isHidden());
      assert.ok((await read('feed')).includes(action));
      await click('next');
      if (action !== 'Perder respuesta al reanudar') await click('next');
      else assert.equal(await read('status'), 'Activo');
    }
    assert.equal(await picker.inputValue(), String((index+1)%cases.length));
  }
  await click('next');
  await click('restart');
  assert.match(await read('progress'),/Paso 1 de 6/);
  assert.deepEqual(failures, []);
  console.log(width+' × '+height+' · '+count+' vistas de rol y '+cases.reduce((a,b)=>a+b,0)+' alternativas verificadas');
  await page.close();
}

async function main() {
  const browser = await chromium.launch();
  try {
    for (const [w,h] of [[1366,768],[390,844],[320,640]]) await verify(browser,w,h);
  } finally {
    await browser.close();
  }
}

main().catch(error => { console.error(error); process.exitCode=1; });
