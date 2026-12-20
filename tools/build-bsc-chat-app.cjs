#!/usr/bin/env node
'use strict';

/**
 * Compila la aplicación de Chat BSC (plugins/bsc-chat/app/src) con esbuild.
 *
 * Salida versionada, porque producción no compila:
 *   plugins/bsc-chat/assets/app/app.js          bundle IIFE minificado
 *   plugins/bsc-chat/assets/app/app.js.map      mapa de fuentes (rutas relativas, sin contenido)
 *   plugins/bsc-chat/assets/app/app.asset.php   dependencias de WordPress y versión por hash del contenido
 *
 * `@wordpress/*` no se empaqueta: se resuelve a `window.wp.*` y cada paquete usado pasa a `dependencies`.
 * La salida es determinista: mismas fuentes, mismos bytes, desde cualquier ruta del árbol (un worktree
 * limpio produce lo mismo que el árbol principal). `build()` no escribe nada; lo usan también
 * tools/check-app-build-sync.js y tools/check-chat-assets.cjs para recompilar en memoria.
 *
 * Requiere `esbuild` resoluble. En un worktree sin node_modules: NODE_PATH=<ruta del tema>/node_modules
 * (con barras `C:/...`; la forma `/c/...` no la entiende Node en Windows).
 *
 *   node tools/build-bsc-chat-app.cjs
 */

const fs = require('node:fs');
const path = require('node:path');
const zlib = require('node:zlib');
const { createHash } = require('node:crypto');
const esbuild = require('esbuild');

const defaultRoot = path.resolve(__dirname, '..');
const entry = 'plugins/bsc-chat/app/src/index.jsx';
const outDir = 'plugins/bsc-chat/assets/app';

// Paquete de WordPress -> propiedad de `window.wp`. Un paquete fuera de la lista es un error.
const PACKAGES = Object.freeze({
  element: 'element',
  'api-fetch': 'apiFetch',
  i18n: 'i18n',
  'dom-ready': 'domReady',
  a11y: 'a11y',
  url: 'url',
  hooks: 'hooks',
  'html-entities': 'htmlEntities',
  'escape-html': 'escapeHtml',
});

/** Resuelve `@wordpress/*` a `window.wp.*` y recuerda qué paquetes se usaron. */
function wordpressGlobals(used) {
  return {
    name: 'wordpress-globals',
    setup(build) {
      build.onResolve({ filter: /^@wordpress\// }, (args) => {
        const name = args.path.slice('@wordpress/'.length);
        if (!Object.prototype.hasOwnProperty.call(PACKAGES, name)) {
          return { errors: [{ text: `El paquete ${args.path} no está permitido. Añádelo a PACKAGES en tools/build-bsc-chat-app.cjs.` }] };
        }
        used.add(name);
        return { path: name, namespace: 'wp-global' };
      });
      build.onLoad({ filter: /.*/, namespace: 'wp-global' }, (args) => ({
        contents: `module.exports = window.wp.${PACKAGES[args.path]};`,
        loader: 'js',
      }));
    },
  };
}

/** Devuelve el primer indicio de ruta absoluta de la máquina en `text`, o ''. */
function findAbsolutePath(text, root) {
  const posixRoot = root.replace(/\\/g, '/');
  if (text.includes(posixRoot) || text.includes(root)) return 'raíz del tema';
  const match = /(?:file:\/\/|\b[A-Za-z]:[\\/](?:Users|Windows|Program|temp)|\/(?:Users|home)\/[A-Za-z0-9_.-]+\/)/i.exec(text);
  return match ? match[0] : '';
}

function lf(text) {
  return String(text).replace(/\r\n/g, '\n');
}

/**
 * Compila en memoria.
 * Falla si la salida filtra rutas absolutas de la máquina (rompería la reproducibilidad entre copias).
 * @param {string} [root] Raíz del tema; por defecto la del script.
 * @returns {Promise<Record<string, string>>} Ruta relativa a la raíz del tema -> contenido.
 */
async function build(root = defaultRoot) {
  root = path.resolve(root);
  const used = new Set();
  const result = await esbuild.build({
    absWorkingDir: root,
    entryPoints: [entry],
    outfile: `${outDir}/app.js`,
    bundle: true,
    format: 'iife',
    target: 'es2019',
    minify: true,
    charset: 'utf8',
    legalComments: 'none',
    sourcemap: 'external',
    sourcesContent: false,
    jsx: 'transform',
    jsxFactory: 'createElement',
    jsxFragment: 'Fragment',
    define: { 'process.env.NODE_ENV': '"production"' },
    plugins: [wordpressGlobals(used)],
    write: false,
    logLevel: 'silent',
  });
  const files = {};
  for (const file of result.outputFiles) {
    files[path.relative(root, file.path).replace(/\\/g, '/')] = lf(file.text);
  }
  for (const [relative, content] of Object.entries(files)) {
    const leak = findAbsolutePath(content, root);
    if (leak) throw new Error(`${relative} contiene una ruta absoluta (${leak}); la compilación no sería reproducible.`);
  }
  const js = files[`${outDir}/app.js`];
  const dependencies = [...used].map((name) => `wp-${name}`).sort();
  const version = createHash('sha256').update(js).digest('hex').slice(0, 20);
  const list = dependencies.map((handle) => `\t\t'${handle}',\n`).join('');
  files[`${outDir}/app.asset.php`] = `<?php return array(\n\t'dependencies' => array(\n${list}\t),\n\t'version'      => '${version}',\n);\n`;
  return files;
}

async function main() {
  const root = defaultRoot;
  const files = await build(root);
  fs.mkdirSync(path.join(root, outDir), { recursive: true });
  for (const [relative, content] of Object.entries(files)) {
    fs.writeFileSync(path.join(root, relative), content);
  }
  const js = files[`${outDir}/app.js`];
  const bytes = Buffer.byteLength(js);
  const gzip = zlib.gzipSync(js, { level: 9 }).length;
  process.stdout.write(`app.js ${bytes} B, ${gzip} B comprimido (gzip); ${files[`${outDir}/app.asset.php`].match(/'wp-[a-z-]+'/g).join(', ')}\n`);
}

module.exports = { build, outDir, entry, findAbsolutePath };

if (require.main === module) {
  main().catch((error) => {
    process.stderr.write(`${error.message}\n`);
    process.exit(1);
  });
}
