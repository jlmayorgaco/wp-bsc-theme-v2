#!/usr/bin/env node

const fs = require('fs');
const path = require('path');

const root = process.cwd();
// These private pages use no external resources. Their only style block
// must carry the random nonce declared by the response's CSP.
const privatePages = new Set([
  'plugins/bsc-chat/src/Admin/ConsultationPdf.php',
  'plugins/bsc-chat/src/Http/GuestProfileRoute.php',
  'plugins/bsc-chat/src/Http/WhatsAppVerificationRoute.php',
]);

function isPrivatePageStyle(file, text, match) {
  return privatePages.has(file)
    && match.startsWith('<style nonce="<?php echo esc_attr( $key ); ?>">')
    && !match.slice(match.indexOf('?>') + 2).includes('<?')
    && text.includes('$key = bin2hex( random_bytes( 16 ) );')
    && text.includes('header( "Content-Security-Policy: default-src \'none\';')
    && text.includes("style-src 'nonce-$key';");
}

const allowed = new Map([
  ['admin/order-label-print.php', ['<style id="bsc-label-dynamic-size"></style>']],
  ['inc/custom-header.php', ['wp_add_inline_style']],
  ['inc/woocommerce.php', ['wp_add_inline_style']],
]);

function toPosix(filePath) {
  return filePath.split(path.sep).join('/');
}

function walk(dir, files = []) {
  for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
    if (entry.name === '.git' || entry.name === 'node_modules' || entry.name === 'vendor' || entry.name === 'php-vendor') {
      continue;
    }

    const fullPath = path.join(dir, entry.name);

    if (entry.isDirectory()) {
      walk(fullPath, files);
      continue;
    }

    if (entry.isFile() && entry.name.endsWith('.php')) {
      files.push(fullPath);
    }
  }

  return files;
}

const findings = [];

for (const file of walk(root)) {
  const relative = toPosix(path.relative(root, file));

  if (relative.startsWith('emails/')) {
    continue;
  }

  const text = fs.readFileSync(file, 'utf8');
  const fileAllowlist = allowed.get(relative) || [];
  const patterns = [
    { label: '<style>', regex: /<style\b[^>]*>[\s\S]*?<\/style>/gi },
    { label: 'style=', regex: /\sstyle=(["']).*?\1/gi },
    { label: 'wp_add_inline_style', regex: /wp_add_inline_style\s*\(/g },
  ];

  for (const { label, regex } of patterns) {
    const matches = text.match(regex) || [];

    for (const match of matches) {
      const isAllowed = fileAllowlist.some((token) => match.includes(token));

      if (!isAllowed && !(label === '<style>' && matches.length === 1 && isPrivatePageStyle(relative, text, match))) {
        findings.push(`${relative}: static inline style found (${label})`);
      }
    }
  }
}

if (findings.length > 0) {
  console.error('Inline style check failed:');
  for (const finding of findings) {
    console.error(`- ${finding}`);
  }
  process.exit(1);
}

console.log('Inline style check passed: no static PHP inline styles outside emails.');
