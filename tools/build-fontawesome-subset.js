#!/usr/bin/env node
/**
 * Builds vendor/fontawesome/bsc-icons.min.css from the full Font Awesome 6.5.0 stylesheet.
 *
 * Keeps every utility rule (sizes, fixed width, spin...) and only the glyph rules
 * (".fa-name:before") of the icons the theme and its plugins use. The webfont files
 * stay untouched in vendor/webfonts; the @font-face blocks drop the TTF fallbacks and
 * the Font Awesome 5 / v4 compatibility families, which nothing references.
 *
 * Usage: node tools/build-fontawesome-subset.js [--check]
 * A new icon only needs to be written in a template: rerun this tool and commit the result.
 */
const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..');
const source = path.join(root, 'vendor/fontawesome/all.min.css');
const target = path.join(root, 'vendor/fontawesome/bsc-icons.min.css');
const scanDirs = ['components', 'inc', 'js', 'plugins', 'scripts', 'template-parts', 'woocommerce', 'emails', 'includes', 'helpers', 'admin', 'sass'];
const scanRootFiles = /^(?:.*\.php|header\.php|footer\.php)$/;
const scanExt = new Set(['.php', '.js', '.scss', '.html']);
const skipDirs = new Set(['node_modules', 'vendor', 'php-vendor', 'tests', 'output', 'docs', '.git']);
// Non-glyph classes that look like icon names and must not be treated as such.
const notIcons = new Set(['fa-solid-900', 'fa-regular-400', 'fa-brands-400', 'fa-v4compatibility']);

function walk(dir, files) {
  for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
    if (entry.isDirectory()) {
      if (!skipDirs.has(entry.name)) walk(path.join(dir, entry.name), files);
    } else if (scanExt.has(path.extname(entry.name))) {
      files.push(path.join(dir, entry.name));
    }
  }
}

function usedIcons() {
  const files = [];
  for (const dir of scanDirs) {
    const full = path.join(root, dir);
    if (fs.existsSync(full)) walk(full, files);
  }
  for (const name of fs.readdirSync(root)) {
    if (scanRootFiles.test(name)) files.push(path.join(root, name));
  }
  const icons = new Set();
  for (const file of files) {
    const text = fs.readFileSync(file, 'utf8');
    for (const match of text.matchAll(/(?<![\w-])fa-([a-z][a-z0-9-]*)/g)) {
      const name = 'fa-' + match[1];
      if (!notIcons.has(name)) icons.add(name);
    }
  }
  return icons;
}

function splitBlocks(css) {
  const blocks = [];
  let depth = 0;
  let start = 0;
  for (let i = 0; i < css.length; i++) {
    if (css[i] === '{') depth++;
    else if (css[i] === '}' && --depth === 0) {
      blocks.push(css.slice(start, i + 1));
      start = i + 1;
    }
  }
  return blocks;
}

function build() {
  const full = fs.readFileSync(source, 'utf8');
  const header = full.match(/^\/\*![\s\S]*?\*\//)[0];
  const used = usedIcons();
  const glyph = /^\.(fa-[a-z0-9-]+):(?:before|after)$/;
  const out = [];
  const kept = new Set();

  for (const block of splitBlocks(full.replace(header, ''))) {
    const open = block.indexOf('{');
    const selector = block.slice(0, open).trim();
    const body = block.slice(open);
    if (selector.startsWith('@font-face')) {
      const family = body.match(/font-family:"([^"]+)"/)[1];
      if (family !== 'Font Awesome 6 Brands' && family !== 'Font Awesome 6 Free') continue;
      out.push(selector + body.replace(/,url\([^)]*\.ttf\) format\("truetype"\)/, ''));
      continue;
    }
    if (selector.startsWith('@')) {
      out.push(block);
      continue;
    }
    const selectors = selector.split(',');
    const keep = selectors.filter((item) => {
      const match = glyph.exec(item.trim());
      if (!match) return true;
      if (!used.has(match[1])) return false;
      kept.add(match[1]);
      return true;
    });
    if (keep.length) out.push(keep.join(',') + body);
  }
  const missing = [...used].filter((name) => !kept.has(name) && !new RegExp('\\.' + name + '[^a-z0-9-]').test(full));
  return { css: header + '\n' + out.join('') + '\n', used, kept, missing };
}

const result = build();
if (process.argv.includes('--check')) {
  const current = fs.existsSync(target) ? fs.readFileSync(target, 'utf8') : '';
  if (current !== result.css) {
    console.error('vendor/fontawesome/bsc-icons.min.css is out of date: run node tools/build-fontawesome-subset.js');
    process.exit(1);
  }
  console.log('bsc-icons.min.css is up to date (' + result.kept.size + ' icons).');
} else {
  fs.writeFileSync(target, result.css);
  console.log('Wrote ' + path.relative(root, target) + ': ' + Buffer.byteLength(result.css) + ' bytes, ' + result.kept.size + ' icons.');
}
if (result.missing.length) {
  console.warn('Classes that look like icons but are not defined by Font Awesome: ' + result.missing.join(', '));
}
