const { test } = require('node:test');
const assert = require('node:assert/strict');
const { chromium, webkit } = require('playwright');
const { pathToFileURL } = require('node:url');
const { join } = require('node:path');

for (const engine of [chromium, webkit]) {
  test(engine.name() + ' · estudio local sin tráfico ni resultados ficticios', async () => {
    const browser = await engine.launch();
    try {
      const page = await browser.newPage({ viewport: { width: 360, height: 740 } });
      const errors = [];
      page.on('pageerror', e => errors.push(e.message));
      page.on('request', r => { if (/^http/.test(r.url())) errors.push('External request'); });
      await page.goto(pathToFileURL(join(__dirname, 'compra-sin-ayuda.html')).href);
      assert.match(await page.innerText('#metrics'), /0 \/ 5/);
      assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
      await page.evaluate(() => {
        for (let i=0;i<5;i++) {
          document.querySelectorAll('#person button')[i].click();
          for (const s of document.querySelectorAll('select')) {
            s.selectedIndex = 1;
            s.dispatchEvent(new Event('change'));
          }
        }
      });
      assert.match(await page.innerText('#metrics'), /Cumple el objetivo/);
      await page.locator('select').nth(4).selectOption('2');
      assert.match(await page.innerText('#metrics'), /Revisar antes/);
      await page.locator('#round button').last().click();
      assert.match(await page.innerText('#metrics'), /Ronda incompleta/);
      const [file] = await Promise.all([page.waitForEvent('download'),page.click('#export')]);
      const summary = JSON.parse(require('node:fs').readFileSync(await file.path(),'utf8'));
      assert.equal(summary[0].erroresImporte, 1);
      assert.equal(summary[1].completas, 0);
      assert.deepEqual(errors, []);
    } finally { await browser.close(); }
  });
}
