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

function validDate(value, label) {
  if (typeof value !== 'string' || !/^20\d{2}-\d{2}-\d{2}$/.test(value) || Number.isNaN(Date.parse(`${value}T00:00:00Z`)) || new Date(`${value}T00:00:00Z`).toISOString().slice(0, 10) !== value) throw new Error(`${label}: fecha inválida (AAAA-MM-DD).`);
  return value;
}
function daysInclusive(from, to) { return Math.round((Date.parse(`${to}T00:00:00Z`) - Date.parse(`${from}T00:00:00Z`)) / 86400000) + 1; }
function publicProductUrl(value, label) {
  if (typeof value !== 'string' || !value) throw new Error(`${label}: URL ausente.`);
  let url;
  try { url = new URL(value); } catch { throw new Error(`${label}: URL inválida.`); }
  if (url.protocol !== 'https:' || !['bubblesskincare.com', 'www.bubblesskincare.com'].includes(url.hostname) || url.username || url.password || url.search || url.hash || !/^\/(?:product|producto)\/[^/]+\/?$/.test(url.pathname)) throw new Error(`${label}: solo se admite una URL HTTPS pública de producto BSC, sin query ni fragmento.`);
  return url;
}

function prioritize(funnelPages, inventoryPages, options = {}) {
  if (!Array.isArray(funnelPages) || funnelPages.length === 0) throw new Error('Se requiere al menos una página JSON de funnel.');
  if (!Array.isArray(inventoryPages) || inventoryPages.length === 0) throw new Error('Se requiere al menos una página JSON de inventory.');
  const firstFunnel = object(funnelPages[0], 'funnel[0]');
  const from = validDate(firstFunnel.from, 'funnel.from');
  const to = validDate(firstFunnel.to, 'funnel.to');
  if (to < from) throw new Error('funnel.to no puede preceder funnel.from.');
  const expectedDays = daysInclusive(from, to);
  for (const key of ['generated_at', 'timezone', 'currency']) if (typeof firstFunnel[key] !== 'string' || !firstFunnel[key].trim()) throw new Error(`funnel.${key} es obligatorio.`);
  if (Number.isNaN(Date.parse(firstFunnel.generated_at))) throw new Error('funnel.generated_at debe ser ISO válido.');
  const campaign = options.campaign ?? 'product_review';
  if (typeof campaign !== 'string' || !/^[a-z0-9][a-z0-9_-]{0,63}$/.test(campaign)) throw new Error('campaign debe ser un slug simple en minúsculas.');
  const minimumViews = finite(options.minViews ?? 20, 'minViews', { min: 1 });
  const maximumUnitsPerView = finite(options.maxUnitsPerView ?? 0.05, 'maxUnitsPerView');
  if (maximumUnitsPerView > 1000) throw new Error('maxUnitsPerView supera el máximo permitido (1000).');
  const urlMap = options.urls ?? {};
  object(urlMap, 'mapa de URL');
  const inv = new Map();
  const firstInventory = object(inventoryPages[0], 'inventory[0]');
  if (typeof firstInventory.generated_at !== 'string' || Number.isNaN(Date.parse(firstInventory.generated_at))) throw new Error('inventory.generated_at debe ser una fecha ISO válida.');
  if (firstInventory.timezone !== firstFunnel.timezone || firstInventory.currency !== firstFunnel.currency) throw new Error('Timezone y moneda de inventory deben coincidir con funnel.');
  let inventoryMatched = null;
  inventoryPages.forEach((raw, i) => {
    const page = object(raw, `inventory[${i}]`);
    const pageNumber = i + 1;
    if (page.generated_at !== firstInventory.generated_at || page.timezone !== firstInventory.timezone || page.currency !== firstInventory.currency) throw new Error('Páginas inventory de snapshots distintos.');
    if (page.page !== pageNumber || !Number.isInteger(page.matched) || page.matched < 0 || page.matched > 3000 || !Array.isArray(page.items) || page.items.length > 50) throw new Error(`Estructura/paginación inventory inválida en página ${pageNumber}.`);
    if (inventoryMatched === null) inventoryMatched = page.matched;
    const expectedItems = Math.min(50, Math.max(0, page.matched - (pageNumber - 1) * 50));
    if (page.items.length !== expectedItems) throw new Error(`Página inventory ${pageNumber} incompleta.`);
    if (page.matched !== inventoryMatched || page.next_page !== (pageNumber * 50 < inventoryMatched ? pageNumber + 1 : null)) throw new Error(`matched/next_page incoherente en inventory page ${pageNumber}.`);
    if (i < inventoryPages.length - 1 && page.next_page === null) throw new Error('Hay páginas inventory después de next_page=null.');
    for (const row of page.items) {
      object(row, 'inventory item');
      if (!Number.isInteger(row.id) || row.id < 1 || inv.has(row.id) || typeof row.name !== 'string' || !['out', 'low', 'available', 'untracked'].includes(row.state) || (row.quantity !== null && (typeof row.quantity !== 'number' || row.quantity < 0))) throw new Error('Inventory item inválido: id, name, state o quantity.');
      inv.set(row.id, row);
    }
  });
  if (inventoryPages.at(-1).next_page !== null || inv.size !== inventoryMatched) throw new Error('Inventory incompleto: cargar páginas consecutivas hasta next_page=null.');
  const funnelProducts = new Map();
  let funnelMatched = null;
  funnelPages.forEach((raw, i) => {
    const page = object(raw, `funnel[${i}]`);
    const pageNumber = i + 1;
    if (page.from !== from || page.to !== to || page.generated_at !== firstFunnel.generated_at || page.timezone !== firstFunnel.timezone || page.currency !== firstFunnel.currency) throw new Error('Las páginas funnel deben compartir periodo, corte, zona y moneda.');
    if (page.page !== pageNumber || !Number.isInteger(page.matched) || page.matched < 0 || page.matched > 3000 || !Array.isArray(page.items) || page.items.length > 50) throw new Error(`Estructura/paginación funnel inválida en página ${pageNumber}.`);
    if (funnelMatched === null) funnelMatched = page.matched;
    const expectedItems = Math.min(50, Math.max(0, page.matched - (pageNumber - 1) * 50));
    if (page.items.length !== expectedItems) throw new Error(`Página funnel ${pageNumber} incompleta.`);
    if (page.matched !== funnelMatched || page.next_page !== (pageNumber * 50 < funnelMatched ? pageNumber + 1 : null)) throw new Error(`matched/next_page incoherente en funnel page ${pageNumber}.`);
    if (i < funnelPages.length - 1 && page.next_page === null) throw new Error('Hay páginas funnel después de next_page=null.');
    for (const row of page.items) {
      object(row, 'funnel item');
      if (!Number.isInteger(row.id) || row.id < 1 || funnelProducts.has(row.id)) throw new Error('Funnel id debe ser único y positivo.');
      funnelProducts.set(row.id, row);
    }
  });
  if (funnelPages.at(-1).next_page !== null || funnelProducts.size !== funnelMatched) throw new Error('Funnel incompleto: cargar páginas consecutivas hasta next_page=null.');
  const candidates = [];
  let omittedNoInventory = 0;
  let omittedNoFunnelData = 0;
  for (const [id, row] of funnelProducts) {
    if (typeof row.views !== 'number' || !Number.isFinite(row.views) || typeof row.added_units !== 'number' || !Number.isFinite(row.added_units)) { omittedNoFunnelData++; continue; }
    const views = finite(row.views, `funnel product ${id}.views`);
    const addedUnits = finite(row.added_units, `funnel product ${id}.added_units`);
    const stock = inv.get(id);
    if (!stock || !['low', 'available'].includes(stock.state) || !(stock.quantity > 0)) { omittedNoInventory++; continue; }
    if (views < minimumViews || ratio(addedUnits, views) > maximumUnitsPerView) continue;
    const suppliedUrl = urlMap[String(id)] ?? row.public_url;
    let instagramUrl = null;
    if (suppliedUrl) {
      const url = publicProductUrl(suppliedUrl, `producto ${id}`);
      url.searchParams.set('utm_source', 'instagram');
      url.searchParams.set('utm_medium', 'social');
      url.searchParams.set('utm_campaign', campaign);
      instagramUrl = url.toString();
    }
    candidates.push({ id, name: stock.name, state: stock.state, quantity: stock.quantity, views, addedUnits, addedUnitsPerViewEvent: ratio(addedUnits, views), basis: 'conteos de producto; las vistas no son sesiones y added_units son unidades, no clics', reviewChecklist: ['verificar precio y variante vigentes', 'verificar stock y promesa de entrega', 'revisar imagen, descripción, reseñas y acción principal en móvil'], instagramUrl });
  }
  candidates.sort((a, b) => b.views - a.views || a.addedUnitsPerViewEvent - b.addedUnitsPerViewEvent || a.id - b.id);
  return { schemaVersion: 1, period: { from, to, days: expectedDays }, funnelSnapshot: firstFunnel.generated_at, inventorySnapshot: firstInventory.generated_at, timezone: firstFunnel.timezone, currency: firstFunnel.currency, criteria: { minViews: minimumViews, maxAddedUnitsPerViewEvent: maximumUnitsPerView }, coverage: { periodPagesComplete: true, funnelPages: funnelPages.length, funnelMatched, funnelLoaded: funnelProducts.size, inventoryPages: inventoryPages.length, inventoryMatched, inventoryLoaded: inv.size, omittedWithoutAvailableStock: omittedNoInventory, omittedWithoutFunnelMeasures: omittedNoFunnelData, reportedFunnelCoverage: firstFunnel.coverage ?? null }, prioritization: candidates, limitations: ['Vistas y unidades añadidas son conteos de producto, no sesiones, clics ni conversión de sesión; el cociente solo ordena una revisión.', 'Solo se listan productos en estado low/available con cantidad positiva.', 'UTM se agrega únicamente a URL pública explícita en funnel o incluida en el mapa local; no se infiere ningún slug.'] };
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
    const contribCop = revenueCop - cogsCop - carrierCostCop;
    const rate = revenueCop > 0 ? contribCop / revenueCop : null;
    const thresholdScenarios = thresholds.map(candidate => {
      const free = subtotalCop >= candidate;
      const revenue = subtotalCop + (free ? 0 : chargedShippingCop);
      const contribution = revenue - cogsCop - carrierCostCop;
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
      'Priorizar: node tools/bsc-conversion-analysis.cjs prioritize --funnel funnel-p1.json [--funnel funnel-p2.json] --inventory inventory-p1.json [--inventory inventory-p2.json] [--urls urls.json] [--min-views 20] [--max-units-per-view 0.05] [--campaign slug].',
      'Los archivos funnel e inventory son respuestas JSON completas de página MCP; funnel requiere added_units y ambos requieren page,next_page,matched,generated_at,timezone,currency. Añade todas las páginas consecutivas hasta next_page=null.',
      'urls.json opcional: mapa local {"123":"https://bubblesskincare.com/product/slug/"}. No se infieren URLs ni slugs.',
      'Ejemplo sintético: tests/fixtures/bsc-conversion-synthetic.json',
    ].join('\n') + '\n');
    return;
  }
  if (argv[0] === 'prioritize') {
    const args = { funnel: [], inventory: [] };
    for (let i = 1; i < argv.length; i++) {
      const key = argv[i];
      if (!key.startsWith('--')) throw new Error(`Opción desconocida: ${key}`);
      const value = argv[++i];
      if (!value || value.startsWith('--')) throw new Error(`Falta valor para ${key}.`);
      if (key === '--funnel') args.funnel.push(value);
      else if (key === '--inventory') args.inventory.push(value);
      else if (['--urls', '--min-views', '--max-units-per-view', '--campaign'].includes(key)) {
        const name = key.slice(2).replace(/-([a-z])/g, (_, letter) => letter.toUpperCase());
        if (args[name] !== undefined) throw new Error(`Opción duplicada: ${key}`);
        args[name] = value;
      } else throw new Error(`Opción desconocida: ${key}`);
    }
    if (!args.funnel.length || !args.inventory.length) throw new Error('prioritize requiere al menos un --funnel y un --inventory.');
    const funnelPages = args.funnel.map(file => JSON.parse(fs.readFileSync(file, 'utf8')));
    const inventoryPages = args.inventory.map(file => JSON.parse(fs.readFileSync(file, 'utf8')));
    const urls = args.urls ? JSON.parse(fs.readFileSync(args.urls, 'utf8')) : {};
    const report = prioritize(funnelPages, inventoryPages, {
      urls,
      minViews: args.minViews === undefined ? 20 : Number(args.minViews),
      maxUnitsPerView: args.maxUnitsPerView === undefined ? 0.05 : Number(args.maxUnitsPerView),
      campaign: args.campaign,
    });
    process.stdout.write(JSON.stringify(report, null, 2) + '\n');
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
module.exports = { analyze, prioritize, run, ratio };
