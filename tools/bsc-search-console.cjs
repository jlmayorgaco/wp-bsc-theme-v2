#!/usr/bin/env node
'use strict';

// Private CSV exports stay outside the theme. Never echo an input path or row.
const fs = require('node:fs');
const path = require('node:path');
const { compare, windows, limits, InputError } = require('./bsc-search-console.js');

function readFolder(directory) {
  const files = fs.readdirSync(directory, { withFileTypes: true }).filter(f => f.isFile() && /\.csv$/i.test(f.name));
  if (!files.length || files.length > limits.files) {
    throw new InputError('Selecciona una carpeta descomprimida de CSV por periodo.');
  }
  let bytes = 0;
  return files.map(file => {
    const name = path.join(directory, file.name);
    bytes += fs.statSync(name).size;
    if (bytes > limits.bytes) throw new InputError('Cada exportación debe ocupar 16 MB o menos.');
    return fs.readFileSync(name, 'utf8');
  });
}

function viewer() {
  const html = fs.readFileSync(path.join(__dirname, 'search-console-view.html'), 'utf8');
  const source = fs.readFileSync(path.join(__dirname, 'bsc-search-console.js'), 'utf8');
  return html.replace('<script src="bsc-search-console.js"></script>', () => '<script>\n' + source + '</script>');
}

function main(args) {
  if (args.length === 1 && args[0] === '--visor') return viewer();
  if (args.length === 2 && args[0] === '--fechas') return JSON.stringify(windows(args[1]), null, 2);
  if (args.length !== 4 || args[0] !== '--fin') {
    throw new InputError('Usa --fechas AAAA-MM-DD, --visor o --fin AAAA-MM-DD carpeta-anterior carpeta-actual.');
  }
  const result = compare(readFolder(args[2]), readFolder(args[3]), args[1]);
  return JSON.stringify(result, null, 2);
}

if (require.main === module) {
  try {
    process.stdout.write(main(process.argv.slice(2)) + '\n');
  } catch (error) {
    process.stderr.write((error instanceof InputError ? error.message : 'No se pudieron leer los archivos locales.') + '\n');
    process.exitCode = 1;
  }
}

module.exports = { viewer };
