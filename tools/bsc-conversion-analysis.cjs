#!/usr/bin/env node
'use strict';

// Offline, aggregate-only descriptive analysis and explicitly assumption-driven scenarios.
const fs = require('node:fs');

function finite(value, label, { min = 0 } = {}) {
  if (typeof value !== 'number' || !Number.isFinite(value) || value < min) throw new Error(`${label}: debe ser un número finito >= ${min}.`);
  return value;
}
function object(value, label) {
  if (!value || typeof value !== 'object' || Array.isArray(value)) throw new Error(`${label}: se esperaba un objeto.`);
  return value;
}
function ratio(n, d) { return d > 0 ? n / d : null; }
function money(value, label) { return finite(value, label); }
function section(input, key, fields) {
  const data = object(input[key], key);
  const out = {};
  for (const field of fields) out[field] = finite(data[field], `${key}.${field}`);
  return out;
}
function margin(revenue, cogs, extraCosts = 0) {
  return { contributionCop: revenue - cogs - extraCosts, contributionRate: revenue > 0 ? (revenue - cogs - extraCosts) / revenue : null };
}

function analyze(input) {
  object(input, 'entrada');
  if (input.schemaVersion !== 1) throw new Error('schemaVersion debe ser 1.');
  if (input.currency !== 'COP') throw new Error('currency debe ser COP.');
  const f = section(input, 'productPage', ['visits', 'addToCart', 'paidOrders', 'revenueCop', 'cogsCop']);
  const c = section(input, 'checkout', ['starts', 'paidOrders', 'revenueCop', 'cogsCop']);
  const combos = section(input, 'combos', ['eligibleOrders', 'acceptedOrders', 'itemRevenueCop', 'itemCogsCop', 'discountCop', 'incrementalShippingCop']);
  const complements = section(input, 'complements', ['eligibleOrders', 'acceptedOrders', 'itemRevenueCop', 'itemCogsCop', 'discountCop', 'incrementalShippingCop']);
  const instagram = section(input, 'instagram', ['sessions', 'consentedSessions', 'productViews', 'addToCart', 'paidOrders', 'revenueCop', 'cogsCop']);
  const repurchase = section(input, 'repurchase', ['eligibleCustomers', 'contactedCustomers', 'purchases', 'revenueCop', 'cogsCop', 'unsubscribes']);
  for (const [label, numerator, denominator] of [
    ['productPage.addToCart', f.addToCart, f.visits], ['productPage.paidOrders', f.paidOrders, f.visits],
    ['checkout.paidOrders', c.paidOrders, c.starts], ['combos.acceptedOrders', combos.acceptedOrders, combos.eligibleOrders],
    ['complements.acceptedOrders', complements.acceptedOrders, complements.eligibleOrders],
    ['instagram.consentedSessions', instagram.consentedSessions, instagram.sessions], ['instagram.productViews', instagram.productViews, instagram.sessions],
    ['instagram.addToCart', instagram.addToCart, instagram.sessions], ['instagram.paidOrders', instagram.paidOrders, instagram.sessions],
    ['repurchase.contactedCustomers', repurchase.contactedCustomers, repurchase.eligibleCustomers],
    ['repurchase.purchases', repurchase.purchases, repurchase.contactedCustomers],
    ['repurchase.unsubscribes', repurchase.unsubscribes, repurchase.contactedCustomers],
  ]) if (numerator > denominator) throw new Error(`${label} no puede exceder su denominador.`);
  const shipping = object(input.shipping, 'shipping');
  const threshold = money(shipping.freeThresholdCop, 'shipping.freeThresholdCop');
  const thresholds = [threshold, ...(Array.isArray(shipping.candidateThresholdsCop) ? shipping.candidateThresholdsCop.map((value, i) => money(value, `shipping.candidateThresholdsCop[${i}]`)) : [])];
  const minimumMarginRate = finite(shipping.minimumContributionRate, 'shipping.minimumContributionRate', { min: 0 });
  if (minimumMarginRate > 1) throw new Error('shipping.minimumContributionRate debe estar entre 0 y 1.');
  if (!Array.isArray(shipping.carts) || shipping.carts.length === 0) throw new Error('shipping.carts debe incluir carritos agregados por zona.');
  const carts = shipping.carts.map((cart, i) => {
    object(cart, `shipping.carts[${i}]`);
    if (typeof cart.zone !== 'string' || !cart.zone.trim()) throw new Error(`shipping.carts[${i}].zone es obligatorio.`);
    const subtotalCop = money(cart.subtotalCop, `shipping.carts[${i}].subtotalCop`);
    const count = finite(cart.count, `shipping.carts[${i}].count`, { min: 1 });
    if (!Number.isInteger(count)) throw new Error(`shipping.carts[${i}].count debe ser entero.`);
    const carrierCostCop = money(cart.carrierCostCop, `shipping.carts[${i}].carrierCostCop`);
    const chargedShippingCop = money(cart.chargedShippingCop, `shipping.carts[${i}].chargedShippingCop`);
    const cogsCop = money(cart.cogsCop, `shipping.carts[${i}].cogsCop`);
    const freeShippingCop = subtotalCop >= threshold ? carrierCostCop : 0;
    const revenueCop = subtotalCop + (subtotalCop >= threshold ? 0 : chargedShippingCop);
    const contribCop = revenueCop - cogsCop - freeShippingCop;
    const rate = revenueCop > 0 ? contribCop / revenueCop : null;
    const thresholdScenarios = thresholds.map(candidate => {
      const free = subtotalCop >= candidate;
      const revenue = subtotalCop + (free ? 0 : chargedShippingCop);
      const contribution = revenue - cogsCop - (free ? carrierCostCop : 0);
      return { thresholdCop: candidate, freeShippingCop: free ? carrierCostCop : 0, revenueCop: revenue * count, contributionCop: contribution * count, contributionRate: revenue > 0 ? contribution / revenue : null };
    });
    return { zone: cart.zone, count, subtotalCop, freeShippingCop, contributionCop: contribCop * count, contributionRate: rate, passesMarginFloor: rate !== null && rate >= minimumMarginRate, thresholdScenarios };
  });
  const cartCount = carts.reduce((sum, row) => sum + row.count, 0);
  const acceptedThresholdCarts = carts.filter(row => row.subtotalCop >= threshold).reduce((sum, row) => sum + row.count, 0);
  const shippingScenarios = [...new Set(thresholds)].map(candidate => {
    const rows = carts.flatMap(row => row.thresholdScenarios).filter(row => row.thresholdCop === candidate);
    const revenueCop = rows.reduce((sum, row) => sum + row.revenueCop, 0);
    const contributionCop = rows.reduce((sum, row) => sum + row.contributionCop, 0);
    const freeShippingCop = rows.reduce((sum, row) => sum + row.freeShippingCop, 0);
    return { thresholdCop: candidate, freeShippingCop, contributionCop, contributionRate: revenueCop > 0 ? contributionCop / revenueCop : null, passesMarginFloor: revenueCop > 0 && contributionCop / revenueCop >= minimumMarginRate };
  });
  const initiative = (data, key) => ({
    eligibleOrders: data.eligibleOrders,
    acceptedOrders: data.acceptedOrders,
    observedAttachRate: ratio(data.acceptedOrders, data.eligibleOrders),
    incrementalContributionCop: data.itemRevenueCop - data.itemCogsCop - data.discountCop - data.incrementalShippingCop,
    contributionPerAcceptedOrderCop: data.acceptedOrders ? (data.itemRevenueCop - data.itemCogsCop - data.discountCop - data.incrementalShippingCop) / data.acceptedOrders : null,
    marginFloorCheck: data.itemRevenueCop > 0 ? (data.itemRevenueCop - data.itemCogsCop - data.discountCop - data.incrementalShippingCop) / data.itemRevenueCop >= minimumMarginRate : false,
    assumptionsRequired: ['compatibilidad y stock comprobados', `${key}: coste, descuento y envío incremental medidos`],
  });
  const factualCoverage = object(input.coverage, 'coverage');
  if (typeof factualCoverage.period !== 'string' || !factualCoverage.period.trim()) throw new Error('coverage.period es obligatorio.');
  if (typeof factualCoverage.source !== 'string' || !factualCoverage.source.trim()) throw new Error('coverage.source es obligatorio.');
  return {
    schemaVersion: 1, currency: 'COP', period: factualCoverage.period, source: factualCoverage.source,
    limitations: ['Resultados descriptivos de agregados ingresados; no establecen causalidad.', 'Proyección de shipping depende de los carritos y costes de zona suministrados.', 'No incluir datos personales, identificadores, URLs con tokens ni cohortes menores de 5 personas.'],
    observed: {
      productPage: { visits: f.visits, addToCart: f.addToCart, paidOrders: f.paidOrders, addToCartPerVisit: ratio(f.addToCart, f.visits), paidOrdersPerVisit: ratio(f.paidOrders, f.visits), margin: margin(f.revenueCop, f.cogsCop) },
      checkout: { starts: c.starts, paidOrders: c.paidOrders, paidPerStart: ratio(c.paidOrders, c.starts), margin: margin(c.revenueCop, c.cogsCop) },
      combos: initiative(combos, 'combo'), complements: initiative(complements, 'complemento'),
      freeShipping: { thresholdCop: threshold, candidateThresholdsCop: [...new Set(thresholds)], minimumContributionRate: minimumMarginRate, cartCount, cartsAtOrAboveThreshold: acceptedThresholdCarts, scenarios: shippingScenarios, byZone: carts },
      instagram: { sessions: instagram.sessions, consentCoverage: ratio(instagram.consentedSessions, instagram.sessions), productViewRate: ratio(instagram.productViews, instagram.sessions), addToCartRate: ratio(instagram.addToCart, instagram.sessions), paidOrderRate: ratio(instagram.paidOrders, instagram.sessions), margin: margin(instagram.revenueCop, instagram.cogsCop) },
      repurchase: { eligibleCustomers: repurchase.eligibleCustomers, contactedCustomers: repurchase.contactedCustomers, purchases: repurchase.purchases, purchaseRate: ratio(repurchase.purchases, repurchase.contactedCustomers), unsubscribeRate: ratio(repurchase.unsubscribes, repurchase.contactedCustomers), margin: margin(repurchase.revenueCop, repurchase.cogsCop) },
    },
    safeguards: { shippingMarginFloorPassed: carts.every(row => row.passesMarginFloor), recommendationActivationAllowed: false, repurchaseContactAllowed: false, note: 'Este análisis no activa cambios, promociones ni contacto con clientes.' },
  };
}

function run(argv = process.argv.slice(2)) {
  if (argv.length === 1 && ['--help', '-h'].includes(argv[0])) {
    process.stdout.write([
      'Uso: node tools/bsc-conversion-analysis.cjs <archivo-json-agregado>',
      'Entrada JSON v1 en COP: coverage{period,source}; productPage{visits,addToCart,paidOrders,revenueCop,cogsCop};',
      'checkout{starts,paidOrders,revenueCop,cogsCop}; combos y complements{eligibleOrders,acceptedOrders,itemRevenueCop,itemCogsCop,discountCop,incrementalShippingCop};',
      'shipping{freeThresholdCop,candidateThresholdsCop?,minimumContributionRate,carts:[{zone,subtotalCop,count,carrierCostCop,chargedShippingCop,cogsCop}]};',
      'instagram{sessions,consentedSessions,productViews,addToCart,paidOrders,revenueCop,cogsCop};',
      'repurchase{eligibleCustomers,contactedCustomers,purchases,revenueCop,cogsCop,unsubscribes}. Conteos agregados; sin identificadores ni PII.',
      'Ejemplo sintético: tests/fixtures/bsc-conversion-synthetic.json',
    ].join('\n') + '\n');
    return;
  }
  const inputPath = argv[0];
  if (!inputPath || argv.length > 1) throw new Error('Uso: node tools/bsc-conversion-analysis.cjs <archivo-json-agregado>');
  const input = JSON.parse(fs.readFileSync(inputPath, 'utf8'));
  process.stdout.write(JSON.stringify(analyze(input), null, 2) + '\n');
}
if (require.main === module) {
  try { run(); } catch (error) { console.error(error.message); process.exitCode = 1; }
}
module.exports = { analyze, run, ratio };
