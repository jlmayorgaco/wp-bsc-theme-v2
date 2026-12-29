const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const { pathToFileURL } = require('node:url');
const { viewer } = require('../../../tools/bsc-search-console.cjs');

const csv = (name, lines) => ({ name: name + '.csv', mimeType: 'text/csv', buffer: Buffer.from(lines, 'utf8') });
function period(start, clicks, length = 28) {
  const dates = ['Date,Clicks,Impressions,CTR,Position'];
  for (let i = 0; i < length; i++) {
    const date = new Date(Date.parse(start) + i * 86400000).toISOString().slice(0, 10);
    dates.push([date, clicks, 100, '2%', 5].join(','));
  }
  return [
    csv('Chart', dates.join('\n')),
    csv('Queries', 'Top queries,Clicks,Impressions,CTR,Position\nbubbles skincare,2,50,4%,5\n"private@example.invalid",1,10,10%,2'),
    csv('Pages', 'Top pages,Clicks,Impressions,CTR,Position\nhttps://bubblesskincare.com/product/privacy-trap/,' + (10 - clicks) + ',500,1%,4'),
    csv('Devices', 'Device,Clicks,Impressions,CTR,Position\nMobile,' + (28 * clicks) + ',2800,2%,5'),
    csv('Filters', 'Filter,Value\nSearch type,Web\nDate,Custom'),
  ];
}

async function openViewer(page, info) {
  const target = info.outputPath('visor.html');
  fs.mkdirSync(info.outputDir, { recursive: true });
  fs.writeFileSync(target, viewer());
  const traffic = [], errors = [];
  page.on('request', req => { if (!req.url().startsWith('file:')) traffic.push(req.method()); });
  page.on('pageerror', error => errors.push(error.name));
  await page.route(/^https?:/, route => route.abort());
  await page.goto(pathToFileURL(target).href);
  return { traffic, errors };
}

test('@webkit organic report compares local CSVs without requests or private values', async ({ page }, info) => {
  const { traffic, errors } = await openViewer(page, info);
  await page.locator('#end').fill('2025-02-25');
  await expect(page.locator('#oldRange')).toHaveText('01/01/2025 al 28/01/2025');
  await page.locator('#previous').setInputFiles(period('2025-01-01', 2));
  await page.locator('#current').setInputFiles(period('2025-01-29', 4));
  await expect(page.locator('#currentCount')).toHaveText('5 archivos');
  await page.locator('#compare').click();
  const report = page.locator('#output');
  await expect(report).toBeVisible();
  await expect(report).toBeFocused();
  await expect(report).not.toContainText(/simulad|privacy-trap|example\.invalid/);
  const summary = page.locator('table[aria-label="Resumen de los dos periodos"]');
  await expect(summary.locator('tbody tr').first().locator('th,td')).toHaveText(['Clics', '56', '112', '+56']);
  await expect(report.locator('.week')).toHaveCount(4);
  await expect(report.locator('table[aria-label="Mayores caídas de clics"]')).toContainText('-2');
  await report.locator('select').selectOption('ctr');
  await expect(report.locator('table[aria-label="Dispositivo"]')).toContainText('+2 pp');
  await expect(report.locator('table[aria-label="Consultas visibles"]')).toContainText('Marca BSC');
  await page.locator('#clear').click();
  await expect(report).toBeHidden();
  await expect(page.locator('#current')).toHaveValue('');
  await expect(page.locator('#previousCount')).toHaveText('Sin archivos');
  expect(traffic).toEqual([]);
  expect(errors).toEqual([]);
});

test('@webkit organic report distinguishes missing days, invalid input and example data', async ({ page }, info) => {
  const { traffic, errors } = await openViewer(page, info);
  await page.locator('#demo').click();
  await expect(page.locator('#output .demo')).toContainText('simuladas');
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
  await page.locator('#end').fill('2025-02-25');
  await expect(page.locator('#output')).toBeHidden();
  await page.locator('#previous').setInputFiles(period('2025-01-01', 2));
  await page.locator('#current').setInputFiles(period('2025-01-29', 4, 27));
  await page.locator('#compare').click();
  await expect(page.locator('#output')).toContainText('Comparación pendiente');
  await expect(page.locator('#output')).toContainText('27 de 28');
  await expect(page.locator('#output .week')).toHaveCount(0);
  await page.locator('#current').setInputFiles([csv('private-name', 'Columna privada,Total\nsecreto,2')]);
  await page.locator('#compare').click();
  await expect(page.locator('#status')).toContainText('No se reconoce');
  await expect(page.locator('#status')).not.toContainText(/privada|secreto|private-name/);
  await expect(page.locator('#output')).toBeHidden();
  expect(traffic).toEqual([]);
  expect(errors).toEqual([]);
});
