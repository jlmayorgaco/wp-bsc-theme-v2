// Demostración local de CON02: escribe en la burbuja «Chat con BSC» de https://bsc.local y guarda una captura por pregunta.
// Una sola conversación: el sitio limita las aperturas de chat por IP y el widget espera unos segundos entre envíos.
// Uso (desde la raíz del tema): node docs/chat-bsc/evidencia/CON02-capturas/con02-demo.cjs
const { chromium } = require('@playwright/test');
const path = require('node:path');
const fs = require('node:fs');

const OUT = __dirname;
const QUESTIONS = [
  ['01-hola', 'hola'],
  ['02-producto', 'tienen protector solar?'],
  ['03-envio', 'cuánto cuesta el envío a Cali?'],
  ['04-puntos', 'cuántos puntos tengo?'],
  ['05-asesora', 'quiero hablar con una asesora'],
];

(async () => {
  const browser = await chromium.launch();
  const context = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 420, height: 760 } });
  const page = await context.newPage();
  await page.goto('https://bsc.local/', { waitUntil: 'domcontentloaded' });
  await page.getByRole('button', { name: /Abrir chat con BSC/ }).click();
  const log = [];
  for (const [name, text] of QUESTIONS) {
    const before = await page.locator('.bsc-web__msg--bsc, .bsc-web__msg--bot, .bsc-web__msg:not(.bsc-web__msg--me)').count();
    // El widget espera unos segundos entre envíos: se reintenta hasta que el texto queda enviado.
    let sentAt = Date.now();
    for (let attempt = 0; attempt < 6; attempt++) {
      await page.locator('#bsc-web-input').fill(text);
      await page.locator('.bsc-web__send').click();
      sentAt = Date.now();
      await page.waitForTimeout(1500);
      if ((await page.locator('.bsc-web__input').inputValue()) === '') break;
      await page.waitForTimeout(8000);
    }
    let reply = '';
    while (Date.now() - sentAt < 45000) {
      const count = await page.locator('.bsc-web__msg:not(.bsc-web__msg--me)').count();
      if (count > before) {
        reply = (await page.locator('.bsc-web__msg:not(.bsc-web__msg--me) .bsc-web__bubble').last().innerText()).replace(/^BSC:\s*/, '');
        break;
      }
      await page.waitForTimeout(1500);
    }
    await page.screenshot({ path: path.join(OUT, name + '.png') });
    log.push({ pregunta: text, respuesta: reply, segundos: Math.round((Date.now() - sentAt) / 100) / 10 });
    console.log(JSON.stringify(log[log.length - 1]));
  }
  fs.writeFileSync(path.join(OUT, 'respuestas.json'), JSON.stringify(log, null, 2));
  await browser.close();
})();
