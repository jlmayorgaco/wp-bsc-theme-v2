#!/usr/bin/env node
'use strict';

// The source list is also the per-template placeholder allowlist.
const fs = require('node:fs');
const path = require('node:path');
const { createHash, randomBytes } = require('node:crypto');
const { TextDecoder } = require('node:util');

const sources = Object.freeze({
  'prompts/classify.md': [],
  'prompts/recommend.md': [],
  'prompts/extract-cart.md': [],
  'prompts/reply.md': [],
  'prompts/report-intent.md': [],
  'prompts/campaign-copy.md': [],
  'messages/es_CO/greeting.md': ['name'],
  'messages/es_CO/available.md': ['product', 'price'],
  'messages/es_CO/sold-out.md': ['product'],
  'messages/es_CO/clarify.md': [],
  'messages/es_CO/reminder.md': ['total', 'previous', 'url'],
  'messages/es_CO/cod-confirm.md': ['order'],
  'messages/es_CO/birthday.md': ['code', 'expires', 'date'],
  'messages/es_CO/reorder.md': ['items', 'total', 'skipped', 'date', 'product'],
  'messages/es_CO/reactivation.md': [],
  'messages/es_CO/care.md': ['order', 'product', 'step', 'usage', 'url'],
  'messages/es_CO/workshop-booking.md': ['workshop', 'slot', 'seats', 'order', 'expires'],
  'messages/es_CO/workshop.md': ['workshop', 'slot', 'seats', 'venue', 'url'],
  'messages/es_CO/replenish.md': ['items', 'total', 'date'],
  'messages/es_CO/review-ask.md': ['order', 'product', 'code', 'benefit'],
  'messages/es_CO/interest-available.md': ['product', 'url'],
  'messages/es_CO/sequence-second.md': [],
  'messages/es_CO/campaign-mail.md': ['url'],
  'messages/es_CO/recovery-coupon.md': ['code', 'benefit', 'expires'],
  'messages/es_CO/scope.md': [],
  'messages/es_CO/handoff.md': [],
  'messages/es_CO/quote.md': ['product', 'price', 'quantity', 'total'],
  'messages/es_CO/checkout.md': [],
  'messages/es_CO/paid.md': ['order'],
  'messages/es_CO/tracking.md': ['tracking', 'order'],
  'messages/es_CO/shipping.md': [],
  'messages/es_CO/returns.md': [],
  'messages/es_CO/price-concern.md': [],
  'messages/es_CO/compare-sizes.md': ['best', 'price', 'unit', 'other', 'other_price', 'other_unit', 'volume'],
  'messages/es_CO/lower-spend.md': ['best', 'price', 'other', 'other_price'],
  'messages/es_CO/pause.md': [],
  'messages/es_CO/decline-offer.md': [],
  'messages/es_CO/explore.md': [],
  'messages/es_CO/buy.md': [],
  'messages/es_CO/delivery.md': ['order'],
  'messages/es_CO/media-image.md': [],
  'messages/es_CO/media-voice.md': [],
  'messages/es_CO/media-consent.md': ['what'],
  'messages/es_CO/media-declined.md': [],
  'messages/es_CO/media-confirm.md': ['item'],
  'messages/es_CO/media-choose.md': ['first', 'second'],
  'messages/es_CO/media-unclear.md': [],
  'messages/es_CO/media-health.md': [],
  'messages/es_CO/rating.md': [],
  'messages/es_CO/showroom.md': ['product', 'until'],
  'messages/es_CO/order-status.md': ['order', 'tracking', 'url'],
  'messages/es_CO/routine-question.md': ['question'],
  'messages/es_CO/routine-proposal.md': ['options'],
  'messages/es_CO/routine-consent.md': [],
  'messages/es_CO/compatibility.md': ['first', 'second', 'indication'],
  'messages/es_CO/compatibility-order.md': ['first', 'first_step', 'second', 'second_step'],
  'messages/es_CO/compatibility-tie.md': ['step'],
  'messages/es_CO/compatibility-separate.md': [],
  'messages/es_CO/compatibility-pending.md': [],
  'messages/es_CO/substitute.md': ['product', 'options'],
  'messages/es_CO/substitute-restock.md': ['product'],
  'messages/es_CO/bot-disclosure.md': [],
  'messages/es_CO/wait-estimate.md': ['ahead', 'minutes', 'day', 'time'],
  'messages/es_CO/web-offline.md': ['code'],
  'messages/es_CO/web-hold.md': [],
  'messages/es_CO/nudge-free-shipping.md': ['amount'],
  'messages/es_CO/free-shipping-gap.md': ['gap'],
  'messages/es_CO/complete-routine.md': ['step', 'product'],
  'messages/es_CO/points.md': ['points', 'value', 'date', 'redeem_points', 'redeem_value', 'rest', 'missing'],
  'messages/es_CO/special-order.md': ['product', 'quantity', 'deposit', 'days', 'id'],
  'messages/es_CO/gift.md': ['occasion', 'options'],
  'messages/es_CO/confirm-selection.md': ['options'],
});
Object.values(sources).forEach(markers => Object.freeze(markers));

// Reject links in every component, including Windows junctions.
function checkedPath(root, relative) {
  if (typeof relative !== 'string' ||
      relative.split('/').some(part => !/^[a-zA-Z0-9_-]+(?:\.[a-z]+)?$/.test(part))) {
    throw new Error('Ruta inválida');
  }
  if (fs.lstatSync(root).isSymbolicLink()) throw new Error('Directorio de origen enlazado');
  const base = fs.realpathSync(root);
  let current = base;
  for (const part of relative.split('/')) {
    current = path.join(current, part);
    if (fs.lstatSync(current).isSymbolicLink()) throw new Error('Enlace no permitido');
  }
  const actual = fs.realpathSync(current);
  const rel = path.relative(base, actual);
  if (rel.startsWith('..' + path.sep) || rel === '..' || path.isAbsolute(rel)) {
    throw new Error('Ruta fuera del directorio');
  }
  return actual;
}

function readSource(root, relative, allowed) {
  const file = checkedPath(root, relative);
  if (!fs.statSync(file).isFile()) throw new Error('Fuente no regular');
  const bytes = fs.readFileSync(file);
  const text = new TextDecoder('utf-8', { fatal: true, ignoreBOM: true }).decode(bytes);
  if (!text.trim() || text.includes('\0')) throw new Error('Fuente vacía o inválida');
  // Double braces are reserved for named placeholders. JSON may use single braces.
  const remainder = text.replace(/(?<!\{)\{\{([a-z][a-z0-9_]*)\}\}(?!\})/g, (_, marker) => {
    if (!allowed.includes(marker)) throw new Error('Marcador ajeno: ' + relative);
    return '';
  });
  if (/\{\{|\}\}/.test(remainder)) throw new Error('Marcador inválido: ' + relative);
  return { text, sha256: createHash('sha256').update(bytes).digest('hex') };
}

function phpString(value) {
  return "'" + value.replace(/\\/g, '\\\\').replace(/'/g, "\\'") + "'";
}

function compile(root) {
  const lines = [
    '<?php', '/**', ' * Catálogo generado de textos del chat.', ' *',
    ' * @package BSC\\Chat', ' */', '', 'declare(strict_types=1);', '',
    "defined( 'ABSPATH' ) || exit;", '', 'return array(',
  ];
  for (const relative of Object.keys(sources).sort()) {
    const entry = readSource(root, relative, sources[relative]);
    lines.push('\t' + phpString(relative) + ' => array(',
      "\t\t'sha256' => " + phpString(entry.sha256) + ',',
      "\t\t'text' => " + phpString(entry.text) + ',',
      '\t),');
  }
  lines.push(');', '');
  return lines.join('\n');
}

function main(args) {
  if (args.length > 1 || (args.length === 1 && args[0] !== '--check')) {
    throw new Error('Uso: node tools/build-bsc-chat-copy.cjs [--check]');
  }
  const root = path.resolve(__dirname, '../plugins/bsc-chat');
  const result = compile(root);
  const output = path.join(checkedPath(root, 'generated'), 'copy.php');
  try {
    checkedPath(root, 'generated/copy.php');
  } catch (error) {
    if (error.code !== 'ENOENT') throw error;
  }
  if (args[0] === '--check') {
    if (fs.readFileSync(output, 'utf8') !== result) throw new Error('Catálogo desactualizado');
    return;
  }
  const temp = output + '.' + randomBytes(12).toString('hex') + '.tmp';
  try {
    fs.writeFileSync(temp, result, { flag: 'wx' });
    fs.renameSync(temp, output);
  } finally {
    if (fs.existsSync(temp)) fs.unlinkSync(temp);
  }
}

module.exports = { sources, readSource, compile };
if (require.main === module) {
  try {
    main(process.argv.slice(2));
  } catch (error) {
    process.stderr.write(error.message + '\n');
    process.exitCode = 1;
  }
}
