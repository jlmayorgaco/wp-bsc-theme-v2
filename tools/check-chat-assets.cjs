#!/usr/bin/env node
'use strict';

/**
 * Comprueba en un solo comando que los compilados versionados de Chat BSC coinciden con sus fuentes:
 *   - app:  plugins/bsc-chat/assets/app/{app.js, app.js.map, app.asset.php} frente a app/src (esbuild)
 *   - css:  plugins/bsc-chat/assets/css/*.css y *.css.map frente a sass/plugins/bsc-chat/assets/css (sass)
 *   - copy: plugins/bsc-chat/generated/copy.php frente a messages/ (tools/build-bsc-chat-copy.cjs)
 *   - git:  fuentes o compilados sin seguimiento (un archivo nuevo que nadie añade rompe una copia limpia;
 *           falla salvo con --allow-untracked, que lo deja en aviso)
 *
 * No escribe nada. No depende de la ruta del árbol: sirve en un worktree con HEAD separado.
 *
 *   node tools/check-chat-assets.cjs [--root <tema>] [--allow-untracked]
 *
 * Sale con 0 si todo coincide, 1 si algo no, 2 si no puede ejecutarse (p. ej. falta esbuild).
 * Regenerar: npm run build:app · sass sass/plugins/bsc-chat/assets/css:plugins/bsc-chat/assets/css
 * --source-map --style=expanded · npm run build:chat-copy.
 *
 * Sin node_modules en el worktree: NODE_PATH="C:/ruta/del/tema/node_modules" (barras `C:/...`;
 * la forma `/c/...` no la entiende Node en Windows y da "Cannot find module 'esbuild'").
 */

const fs = require('node:fs');
const path = require('node:path');
const { createHash } = require('node:crypto');
const { execFileSync } = require('node:child_process');

const APP_DIR = 'plugins/bsc-chat/assets/app';
const APP_SRC = 'plugins/bsc-chat/app/src';
const CSS_OUT = 'plugins/bsc-chat/assets/css';
const SCSS_SRC = 'sass/plugins/bsc-chat/assets/css';
const COPY_FILE = 'plugins/bsc-chat/generated/copy.php';

function parseArgs(argv) {
  const options = { root: path.resolve(__dirname, '..'), allowUntracked: false };
  for (let i = 0; i < argv.length; i += 1) {
    if (argv[i] === '--root' && argv[i + 1]) options.root = path.resolve(argv[++i]);
    else if (argv[i] === '--allow-untracked') options.allowUntracked = true;
    else throw new Error('Uso: node tools/check-chat-assets.cjs [--root <tema>] [--allow-untracked]');
  }
  return options;
}

const lf = (text) => String(text).replace(/\r\n/g, '\n');
const posix = (value) => value.replace(/\\/g, '/');
const sha = (text) => createHash('sha256').update(text).digest('hex').slice(0, 12);

function walk(dir, accept) {
  if (!fs.existsSync(dir)) return [];
  const found = [];
  for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
    const full = path.join(dir, entry.name);
    if (entry.isDirectory()) found.push(...walk(full, accept));
    else if (accept(entry.name)) found.push(full);
  }
  return found.sort();
}

/** Primera diferencia entre dos textos, legible: línea y fragmento. */
function firstDifference(expected, actual) {
  const a = expected.split('\n');
  const b = actual.split('\n');
  const limit = Math.max(a.length, b.length);
  for (let i = 0; i < limit; i += 1) {
    if (a[i] !== b[i]) {
      if (a[i] === undefined || b[i] === undefined) return `línea ${i + 1}: ${a[i] === undefined ? 'sobra contenido en lo versionado' : 'falta contenido en lo versionado'}`;
      let col = 0;
      while (col < a[i].length && a[i][col] === b[i][col]) col += 1;
      const cut = (line) => `…${line.slice(Math.max(0, col - 20), col + 40)}…`;
      return `línea ${i + 1}, columna ${col + 1}: esperado «${cut(a[i])}», versionado «${cut(b[i])}»`;
    }
  }
  return 'sin diferencia de líneas';
}

function createReport() {
  const lines = [];
  let failures = 0;
  let warnings = 0;
  return {
    pass: (area, text) => lines.push(`  ok     [${area}] ${text}`),
    fail: (area, text) => { failures += 1; lines.push(`  FALLA  [${area}] ${text}`); },
    warn: (area, text) => { warnings += 1; lines.push(`  aviso  [${area}] ${text}`); },
    lines,
    get failures() { return failures; },
    get warnings() { return warnings; },
  };
}

function readDisk(root, relative) {
  const file = path.join(root, relative);
  return fs.existsSync(file) ? lf(fs.readFileSync(file, 'utf8')) : null;
}

function compareText(report, area, relative, expected, actual) {
  if (actual === null) report.fail(area, `${relative} no existe. Regenerar y añadirlo al paquete.`);
  else if (actual !== expected) report.fail(area, `${relative} no coincide con sus fuentes (${firstDifference(expected, actual)}).`);
  else report.pass(area, `${relative} coincide (${Buffer.byteLength(expected)} B, sha256 ${sha(expected)}).`);
}

async function checkApp(root, report) {
  const { build, findAbsolutePath } = require('./build-bsc-chat-app.cjs');
  let first;
  try {
    first = await build(root);
  } catch (error) {
    report.fail('app', `la compilación falla: ${error.message}`);
    return;
  }
  const second = await build(root);
  const same = Object.keys(first).every((key) => first[key] === second[key]) && Object.keys(first).length === Object.keys(second).length;
  if (same) report.pass('app', `dos compilaciones seguidas dan los mismos bytes (${Object.keys(first).length} archivos).`);
  else report.fail('app', 'dos compilaciones seguidas difieren: la salida no es determinista.');

  for (const [relative, expected] of Object.entries(first)) compareText(report, 'app', relative, expected, readDisk(root, relative));

  // Versión: el hash de app.asset.php debe corresponder al app.js que está en disco, no solo al recompilado.
  const diskJs = readDisk(root, `${APP_DIR}/app.js`);
  const diskAsset = readDisk(root, `${APP_DIR}/app.asset.php`);
  if (diskJs !== null && diskAsset !== null) {
    const version = createHash('sha256').update(diskJs).digest('hex').slice(0, 20);
    const declared = /'version'\s*=>\s*'([0-9a-f]+)'/.exec(diskAsset);
    if (declared && declared[1] === version) report.pass('app', `app.asset.php declara la versión ${version} del app.js servido.`);
    else report.fail('app', `app.asset.php declara ${declared ? declared[1] : 'ninguna versión'} y app.js tiene ${version}.`);
  }

  // Mapa: fuentes existentes, sin rutas absolutas, y todo archivo importado presente.
  const diskMapText = readDisk(root, `${APP_DIR}/app.js.map`);
  if (diskMapText !== null) {
    let map;
    try { map = JSON.parse(diskMapText); } catch { map = null; }
    if (!map) {
      report.fail('app', 'app.js.map no es JSON válido.');
    } else {
      const real = (map.sources || []).filter((source) => !source.startsWith('wp-global:'));
      const missing = real.filter((source) => !fs.existsSync(path.resolve(root, APP_DIR, source)));
      if (missing.length) report.fail('app', `app.js.map apunta a fuentes inexistentes: ${missing.join(', ')}.`);
      else report.pass('app', `app.js.map: ${real.length} fuentes, todas existen.`);
      if (findAbsolutePath(diskMapText, root) || findAbsolutePath(diskJs || '', root)) report.fail('app', 'app.js o su mapa contienen rutas absolutas de la máquina.');
      const mapped = new Set(real.map((source) => posix(path.relative(root, path.resolve(root, APP_DIR, source)))));
      const orphans = walk(path.join(root, APP_SRC), (name) => /\.(jsx?|mjs)$/.test(name))
        .map((file) => posix(path.relative(root, file)))
        .filter((file) => !mapped.has(file));
      if (orphans.length) report.warn('app', `fuentes de app/src que el bundle no importa: ${orphans.join(', ')}.`);
    }
  }
}

function checkCss(root, report) {
  const sass = require('sass');
  const sassDir = path.join(root, SCSS_SRC);
  const entries = walk(sassDir, (name) => name.endsWith('.scss') && !name.startsWith('_'));
  if (!entries.length) {
    report.fail('css', `no hay entradas Sass en ${SCSS_SRC}.`);
    return;
  }
  const expectedOutputs = new Set();
  for (const entry of entries) {
    const name = path.basename(entry, '.scss');
    const cssRel = `${CSS_OUT}/${name}.css`;
    const mapRel = `${cssRel}.map`;
    expectedOutputs.add(cssRel).add(mapRel);
    let compiled;
    try {
      compiled = sass.compile(entry, { style: 'expanded', sourceMap: true, loadPaths: [sassDir] });
    } catch (error) {
      report.fail('css', `${posix(path.relative(root, entry))} no compila: ${String(error.message).split('\n')[0]}`);
      continue;
    }
    // El CLI de sass añade este comentario al escribir el archivo; la API no.
    const expectedCss = `${lf(compiled.css)}\n\n/*# sourceMappingURL=${name}.css.map */\n`;
    const diskCss = readDisk(root, cssRel);
    if (diskCss !== null && diskCss.replace(/\s+$/, '') === expectedCss.replace(/\s+$/, '')) report.pass('css', `${cssRel} coincide (sha256 ${sha(diskCss)}).`);
    else compareText(report, 'css', cssRel, expectedCss, diskCss);

    const diskMapText = readDisk(root, mapRel);
    if (diskMapText === null) {
      report.fail('css', `${mapRel} no existe.`);
      continue;
    }
    let diskMap;
    try { diskMap = JSON.parse(diskMapText); } catch { diskMap = null; }
    if (!diskMap) {
      report.fail('css', `${mapRel} no es JSON válido.`);
      continue;
    }
    const wanted = compiled.sourceMap.sources
      .map((url) => posix(path.relative(root, decodeURIComponent(new URL(url).pathname).replace(/^\/([A-Za-z]:\/)/, '$1'))))
      .sort();
    const have = (diskMap.sources || []).map((source) => posix(path.relative(root, path.resolve(root, CSS_OUT, source)))).sort();
    const sourcesOk = wanted.join('\n') === have.join('\n');
    const mappingsOk = diskMap.mappings === compiled.sourceMap.mappings;
    const absolute = (diskMap.sources || []).some((source) => /^([A-Za-z]:|\/|file:)/.test(source));
    if (sourcesOk && mappingsOk && !absolute) report.pass('css', `${mapRel} coincide (${have.length} fuentes, incluye parciales).`);
    else if (absolute) report.fail('css', `${mapRel} contiene rutas absolutas.`);
    else if (!sourcesOk) report.fail('css', `${mapRel} lista fuentes distintas (esperado: ${wanted.join(', ')}; versionado: ${have.join(', ')}).`);
    else report.fail('css', `${mapRel} tiene mappings distintos: el CSS o un parcial cambió sin recompilar.`);
  }
  const stale = walk(path.join(root, CSS_OUT), (name) => /\.css(\.map)?$/.test(name))
    .map((file) => posix(path.relative(root, file)))
    .filter((file) => !expectedOutputs.has(file));
  if (stale.length) report.fail('css', `CSS sin fuente Sass: ${stale.join(', ')}.`);
}

function checkCopy(root, report) {
  const { compile } = require('./build-bsc-chat-copy.cjs');
  let expected;
  try {
    expected = compile(path.join(root, 'plugins/bsc-chat'));
  } catch (error) {
    report.fail('copy', `el catálogo no compila: ${error.message}`);
    return;
  }
  compareText(report, 'copy', COPY_FILE, lf(expected), readDisk(root, COPY_FILE));
}

function checkGit(root, report, allowUntracked) {
  let output;
  try {
    output = execFileSync('git', ['-C', root, 'status', '--porcelain', '--untracked-files=all', '--', APP_SRC, SCSS_SRC, 'plugins/bsc-chat/messages', 'plugins/bsc-chat/assets', COPY_FILE], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] });
  } catch {
    report.warn('git', 'no hay repositorio git accesible; se omite el estado de las fuentes.');
    return;
  }
  const rows = output.split('\n').filter(Boolean);
  const untracked = rows.filter((row) => row.startsWith('??')).map((row) => row.slice(3));
  const modified = rows.filter((row) => !row.startsWith('??')).map((row) => row.slice(3));
  if (!untracked.length) report.pass('git', 'ninguna fuente o compilado queda sin seguimiento.');
  else (allowUntracked ? report.warn : report.fail)('git', `sin seguimiento (una copia limpia los perdería): ${untracked.join(', ')}.`);
  if (modified.length) report.warn('git', `con cambios sin confirmar: ${modified.join(', ')}.`);
}

async function main() {
  const options = parseArgs(process.argv.slice(2));
  const report = createReport();
  try {
    require('esbuild');
    require('sass');
  } catch (error) {
    process.stderr.write(`No se puede comprobar: ${error.message.split('\n')[0]}\nEn un worktree sin node_modules define NODE_PATH="C:/ruta/del/tema/node_modules".\n`);
    process.exit(2);
  }
  process.stdout.write(`Chat BSC · coherencia de compilados\nárbol: ${path.basename(options.root)}\n`);
  await checkApp(options.root, report);
  checkCss(options.root, report);
  checkCopy(options.root, report);
  checkGit(options.root, report, options.allowUntracked);
  process.stdout.write(`${report.lines.join('\n')}\n`);
  process.stdout.write(report.failures
    ? `\nRESULTADO: FALLA (${report.failures} fallo(s), ${report.warnings} aviso(s)). Regenerar los compilados desde las fuentes y añadirlos al mismo paquete.\n`
    : `\nRESULTADO: OK (${report.warnings} aviso(s)).\n`);
  process.exit(report.failures ? 1 : 0);
}

main().catch((error) => {
  process.stderr.write(`${error.stack || error.message}\n`);
  process.exit(2);
});
