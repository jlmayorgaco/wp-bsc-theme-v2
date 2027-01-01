#!/usr/bin/env node

const fs = require('fs');
const path = require('path');

const root = process.cwd();
const ignoredDirs = new Set([
  '.git',
  'node_modules',
  'vendor',
  'php-vendor',
  'test-results',
  'playwright-report',
  'Videos',
  'tests',
]);
// Raíz del tema que no viaja en el paquete (ver tools/bundle-theme.js): documentación, herramientas de desarrollo y datos locales.
const ignoredRootDirs = new Set(['docs', 'tools', '.Codex', '.claude']);
const ignoredFiles = new Set([
  'ROADMAP_BSC.md',
  'composer.lock',
  'package-lock.json',
  'playwright.config.js',
  'playwright.checkout.config.js',
  'scripts/backup-config.sh.example',
]);
const scannedExtensions = new Set([
  '.css',
  '.html',
  '.js',
  '.php',
  '.scss',
  '.svg',
  '.txt',
]);
const blockedPatterns = [
  /\bbsc\.local\b/i,
  /\blocalhost\b/i,
  /\b127\.0\.0\.1\b/,
];
const allowedReferences = new Map([
  [
    'emails/bsc-email-helpers.php',
    new Set(['bsc-email-local-host-rewrite']),
  ],
  [
    'inc/routing/frontend-routing.php',
    new Set(['bsc-local-host-exception']),
  ],
]);

// Remove only the known comparisons. A real URL elsewhere on the same
// minified line must still fail the check.
function withoutHostChecks(file, line) {
  if (file === 'plugins/bsc-business/warehouse/Database.php') {
    return line.replace("! in_array( $host, [ '127.0.0.1', 'localhost' ], true )", '');
  }
  if (file === 'plugins/bsc-chat/assets/app/app.js') {
    return line.replace(
      /\/\(\?:\\\.local\|\\\.invalid\|\\\.test\|localhost\|127\\\.0\\\.0\\\.1\)\$\/\.test\([\w$]+\.hostname\)/g,
      '',
    );
  }
  return line;
}

function toPosix(filePath) {
  return filePath.split(path.sep).join('/');
}

function collectFiles(dir, files = []) {
  for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
    if (entry.isDirectory()) {
      const isRootIgnored = dir === root && ignoredRootDirs.has(entry.name);

      if (!ignoredDirs.has(entry.name) && !isRootIgnored) {
        collectFiles(path.join(dir, entry.name), files);
      }
      continue;
    }

    if (!entry.isFile()) {
      continue;
    }

    const fullPath = path.join(dir, entry.name);
    const relativePath = toPosix(path.relative(root, fullPath));

    if (ignoredFiles.has(relativePath)) {
      continue;
    }

    if (scannedExtensions.has(path.extname(entry.name))) {
      files.push(fullPath);
    }
  }

  return files;
}

const findings = [];

for (const file of collectFiles(root)) {
  const relativePath = toPosix(path.relative(root, file));
  const lines = fs.readFileSync(file, 'utf8').split(/\r?\n/);

  lines.forEach((line, index) => {
    const isApprovedReference = [...(allowedReferences.get(relativePath) || [])].some(
      (marker) => line.includes(marker),
    );

    const remaining = withoutHostChecks(relativePath, line);
    if (!isApprovedReference && blockedPatterns.some((pattern) => pattern.test(remaining))) {
      findings.push({
        file: relativePath,
        line: index + 1,
        text: line.trim().slice(0, 180),
      });
    }
  });
}

if (!findings.length) {
  console.log('Local URL check passed: no local dev hosts found in production files.');
  process.exit(0);
}

console.error(`Local URL check failed: ${findings.length} local dev host reference(s) found.`);
for (const finding of findings.slice(0, 40)) {
  console.error(`${finding.file}:${finding.line}: ${finding.text}`);
}

if (findings.length > 40) {
  console.error(`...and ${findings.length - 40} more.`);
}

process.exit(1);
