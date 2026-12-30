'use strict';
// Private offline report. Redirect stdout to an HTML file OUTSIDE the WordPress tree.
const { daysEnding, readDaily } = require('./bsc-ga4-daily.cjs');
const { checked, fetchReport, sales, shift } = require('./bsc-daily-close.cjs');
const site = 'https://bubblesskincare.com';
const feedUrl = site + '/?feed=bsc-google-merchant';
const metrics = ['organicGoogleSearchClicks', 'organicGoogleSearchImpressions'];

async function rows(auth, range, dimensions, measures, filter) {
  if (!/^[1-9]\d{0,18}$/.test(auth.property) || !auth.token) throw Error('Revisa la sesión de Analytics.');
  const q = {
    dateRanges: [range], dimensions: dimensions.map(name => ({ name })),
    metrics: measures.map(name => ({ name })), limit: '10000',
    dimensionFilter: filter && { filter: { fieldName: dimensions[0], stringFilter: filter } },
  };
  const result = await fetch('https://analyticsdata.googleapis.com/v1beta/properties/' + auth.property + ':runReport', {
    method: 'POST', signal: AbortSignal.timeout(30000), redirect: 'error',
    headers: { Authorization: 'Bearer ' + auth.token, 'Content-Type': 'application/json' },
    body: JSON.stringify(q),
  });
  if (!result.ok) throw Error('Consulta de Google no disponible para ' + dimensions.join(', ') + ' · HTTP ' + result.status);
  const data = await result.json();
  if (data.dimensionHeaders?.map(d => d.name).join() !== dimensions.join()
    || data.metricHeaders?.map(d => d.name).join() !== measures.join()
    || (data.rowCount ?? 0) !== (data.rows?.length ?? 0) || data.metadata?.dataLossFromOtherRow
    || data.metadata?.samplingMetadatas?.length) throw Error('Informe parcial. Acorta el período.');
  return (data.rows || []).map(row => {
    const counts = row.metricValues.map(m => Number(m.value));
    if (counts.some(x => !Number.isSafeInteger(x) || x < 0)) throw Error('Conteo inválido de Google.');
    return [...row.dimensionValues.map(d => d.value), ...counts];
  });
}

// Only consume the simple RSS layout emitted by the theme. Never use catalog text as markup.
function offers(xml) {
  const entities = { '&amp;': '&', '&quot;': '"', '&apos;': "'", '&lt;': '<', '&gt;': '>' };
  if (!xml.includes('</rss>') || /<!DOCTYPE/i.test(xml)) throw Error('Revisa el formato del catálogo.');
  const products = Array.from(xml.matchAll(/<item>([\s\S]+?)<\/item>/g), ([, item]) => {
    const get = key => (item.match(new RegExp('<g:' + key + '>([^<]*)</g:' + key + '>'))?.[1] || '')
      .replace(/&(amp|quot|apos|lt|gt);/g, s => entities[s]).trim();
    const href = new URL(get('link'));
    const price = get('sale_price') || get('price');
    if (href.origin !== site || !href.pathname.startsWith('/product/') || !get('title')
      || !/^\d+(?:\.\d+)? COP$/.test(price)) throw Error('Oferta con precio o dirección inesperados.');
    return { path: href.pathname, title: get('title'), brand: get('brand'), price: parseFloat(price),
      stock: get('availability') === 'in_stock', hasId: !!(get('gtin') || get('mpn')) };
  });
  if (!products.length) throw Error('Catálogo sin ofertas.');
  const normalize = s => s.toLowerCase().replace(/[^a-z0-9]/g, '');
  const brands = new Set(products.map(p => normalize(p.brand)).filter(b => b.length >= 5));
  for (const p of products) {
    // WooCommerce adds " - <variant>" after the parent name.
    const title = normalize(p.title.split(' - ')[0]);
    p.review = !p.brand ? 'Falta marca' : !title.includes(normalize(p.brand))
      && !normalize(p.title).includes(normalize(p.brand))
      && [...brands].some(b => title.endsWith(b) || normalize(p.title).endsWith(b)) ? 'Comparar con ' + p.brand : '';
  }
  return products;
}

function shortlist(products, landing) {
  const byPath = new Map();
  for (const [raw, clicks, impressions] of landing) {
    const key = raw.split('?')[0];
    const row = byPath.get(key) || { clicks: 0, impressions: 0 };
    row.clicks += clicks;
    row.impressions += impressions;
    byPath.set(key, row);
  }
  const unique = new Map();
  for (const p of products) {
    if (!p.stock || p.review || !byPath.has(p.path)) continue;
    if (!unique.has(p.path) || p.price < unique.get(p.path).price) unique.set(p.path, { ...p, ...byPath.get(p.path) });
  }
  return [...unique.values()].sort((a,b) => b.clicks - a.clicks || b.impressions - a.impressions).slice(0,10);
}

function activity(rows) {
  const sources = { instagram: [0,0], tiktok: [0,0], whatsapp: [0,0] };
  for (const [name, visits, purchases] of rows) {
    const key = name.toLowerCase();
    if (!Object.hasOwn(sources, key)) continue;
    sources[key][0] += visits;
    sources[key][1] += purchases;
  }
  return sources;
}

async function load(end, count) {
  const days = daysEnding(end, count);
  const range = { startDate: days[0], endDate: end };
  const prev = { startDate: shift(days[0], -count), endDate: shift(days[0], -1) };
  const auth = await require('./bsc-ga4-connect.cjs').session();
  const [ga, now, before, pages, channels, rss] = await Promise.all([
    readDaily({ ...auth, end, count }),
    rows(auth, range, ['deviceCategory'], metrics),
    rows(auth, prev, ['deviceCategory'], metrics),
    rows(auth, range, ['landingPagePlusQueryString'], metrics, { matchType: 'BEGINS_WITH', value: '/product/' }),
    rows(auth, range, ['sessionSource'], ['sessions', 'ecommercePurchases'],
      { matchType: 'FULL_REGEXP', value: '(instagram|tiktok|whatsapp)', caseSensitive: false }),
    fetch(feedUrl, { signal: AbortSignal.timeout(25000), redirect: 'error' }),
  ]);
  if (!rss.ok) throw Error('Catálogo no disponible.');
  const products = offers(await rss.text());
  const read = name => checked(fetchReport(name, days[0], end), days[0], end);
  const paid = sales(read('sales'));
  const { search, search_no_results: empty } = read('funnel').events;
  if (![search, empty].every(Number.isSafeInteger)) throw Error('No hay datos suficientes de búsqueda interna.');
  const counts = {};
  for (const day of ga.daily) for (const [event, value] of Object.entries(day.counts)) {
    counts[event] = (counts[event] || 0) + value;
  }
  return { range, prev, counts, now, before, sources: activity(channels), paid, search, empty, products,
    top: shortlist(products, pages), notes: ga.notes };
}
const esc = value => String(value).replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;').replaceAll('"','&quot;');
const num = n => n.toLocaleString('es-CO');
const pct = (a,b) => b ? (100*a/b).toFixed(1).replace('.', ',') + '%' : '—';
const table = (labels, entries) => '<div class="scroll"><table><thead><tr>' + labels.map(x => '<th>'+esc(x)+'</th>').join('')
  + '</tr></thead><tbody>' + entries.map(row => '<tr>' + row.map(cell => '<td>'+cell+'</td>').join('')+'</tr>').join('')
  + '</tbody></table></div>';
const card = (label, n, text) => `<article>${label}<b>${n}</b><small>${text}</small></article>`;
function render(data) {
  const { range, prev, counts: e, now, before, sources, paid, search, empty, products, top, notes } = data;
  const total = (rows,k) => rows.reduce((n,r) => n+r[k],0);
  const searchRow = (label,r) => [label, ...(!r.length ? ['—','—','—'] : [num(total(r,2)),num(total(r,1)),pct(total(r,1),total(r,2))])];
  const live = products.filter(p=>p.stock).length;
  const link = p => `<a href="${esc(site+p.path)}">${esc(p.title)}</a>`;
  const signals = Object.entries(e).filter(([k])=>!['page_view','purchase'].includes(k));
  const utms = [['instagram','social','historia_textura'],['instagram','social','historia_tamano'],
    ['tiktok','social','perfil'],['whatsapp','messaging','asesoria']];
  return `<!doctype html><html lang="es"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Bubbles · Ventas y búsqueda</title><style>
*{box-sizing:border-box}body{background:#f7f6f2;color:#163d38;font:16px/1.5 system-ui;margin:0}
main{max-width:1100px;margin:auto;padding:32px 4%}header{background:#12483e;color:white;padding:26px;border-radius:18px}
h1{margin:10px 0;font:normal clamp(30px,5vw,50px) Georgia}h2{margin:0 0 9px;font:normal 29px Georgia}
header strong{letter-spacing:.15em;font-size:12px;color:#dcf9b4}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(194px,1fr));gap:12px;margin:18px 0}
article,section{background:white;padding:20px;border-radius:16px;border:1px solid #dce3df}
article b{display:block;font-size:26px;line-height:1.8}section{margin:14px 0}small,summary{color:#49635c}
a{color:#0e6455;text-underline-offset:3px}p{max-width:85ch}section p:last-child{margin-bottom:0}
table{border-collapse:collapse;width:100%;font-size:15px}th,td{text-align:right;padding:9px;border-bottom:1px solid #e3ece6}
th:first-child,td:first-child{text-align:left}th{background:#eff5ee;font-size:13px}
.scroll{overflow-x:auto}summary{cursor:pointer;font-weight:600;padding:6px 0}summary:hover{color:#123}
select,button,input{background:white;color:#123d37;border:1px solid #73968f;padding:10px;border-radius:8px;font:inherit;width:100%}
button{cursor:pointer;width:auto;color:white;background:#12483e;border:none}
label{display:block;font-size:14px}.copy{display:flex;gap:6px;align-items:center;margin:5px 0 12px}.copy input{min-width:0;font-size:14px}
#links{margin-top:18px}#status{font-weight:bold;color:#0c7257}
@media print{body{background:white}main{padding:0}section{break-inside:avoid}.copy button,select{display:none}header,header strong{color:#163d38}}
</style><main><header><strong>BUBBLES SKIN CARE · USO INTERNO</strong>
<h1>Ventas y búsqueda</h1>${range.startDate} al ${range.endDate} · Bogotá · Web · COP</header>
<div class="grid">
${card('Cobros web',num(paid.paid),'WooCommerce · fecha de pago')}
${card('Neto web','$'+num(paid.net),'Devoluciones $'+num(paid.refunds))}
${card('Compras en GA4',num(e.purchase),num(e.page_view)+' vistas de página')}
${card('Búsquedas sin resultado',pct(empty,search),num(empty)+' de '+num(search)+' en BSC')}</div>
<section><h2>Qué revisar primero</h2>
<p>${paid.paid !== e.purchase ? 'Los cobros web y los eventos purchase difieren. Comprueba consentimiento y entrega en BSC → Conversión al llegar el próximo pago real.' : 'Verifica cada pago en WooCommerce. Los totales coincidentes no prueban la atribución de una compra.'}
Los eventos pueden repetirse. Un pedido creado puede quedar sin pagar.</p>
<p>Revisa en BSC las búsquedas sin coincidencias. Prueba primero sinónimos y errores de escritura de los productos disponibles.</p></section>
<section><h2>Google orgánico</h2>
${table(['Search Console vía GA4','Impresiones','Clics','CTR'],[searchRow('Período actual',now),
searchRow('Anterior · '+prev.startDate+' al '+prev.endDate,before),searchRow('Solo móvil · actual',now.filter(r=>r[0]==='mobile'))])}
<small>El guion indica falta de datos. Google puede aplicar umbrales o demoras. Las fechas de Search Console siguen el horario del Pacífico.</small></section>
<section><h2>Fichas para revisar esta semana</h2>
<p>Hasta diez páginas con stock, ordenadas por clics de búsqueda y luego por impresiones. Confirma el precio, la presentación, las fotos y el envío antes de promocionarlas.</p>
${table(['Producto','Desde · COP','Clics','Impresiones','CTR'],top.map(p=>[link(p),'$'+num(p.price),num(p.clicks),num(p.impressions),pct(p.clicks,p.impressions)]))}
<p><a href="${feedUrl}">Catálogo para Google</a> · ${live} de ${products.length} ofertas en stock al generar el corte. ${products.filter(p=>!p.hasId).length} sin GTIN ni MPN. Usa únicamente identificadores comprobados en el envase o con la marca. La aprobación se consulta en Merchant Center.</p>
<details><summary>Marcas por revisar · ${products.filter(p=>p.review).length} ofertas</summary>
${table(['Ficha','Posible incidencia'],products.filter(p=>p.review).map(p=>[link(p),esc(p.review)]))}
<small>La comparación de nombres es orientativa. Comprueba el envase antes de editar el catálogo.</small></details></section>
<section><h2>Redes y asesoría</h2>
${table(['Fuente de sesión exacta','Sesiones GA4','Compras GA4'],Object.entries(sources).map(([k,v])=>[k,...v.map(num)]))}
<p>Estas cifras solo incluyen las fuentes indicadas. Pueden quedar fuera visitas sin etiquetar, enlaces redirigidos y sesiones sin consentimiento.</p>
${top.length ? `<label>Elige una ficha para preparar los enlaces externos<select id="item">${top.map(p=>'<option value="'+esc(site+p.path)+'">'+esc(p.title)+'</option>').join('')}</select></label>
<div id="links">${utms.map(([s,m,c])=>`<label>${s} · ${c}<span class="copy"><input readonly data-query="?utm_source=${s}&amp;utm_medium=${m}&amp;utm_campaign=bsc_catalogo&amp;utm_content=${c}"><button type="button">Copiar</button></span></label>`).join('')}</div>
<span id="status" role="status"></span><small>Usa estos enlaces solo desde fuera de la tienda. Confirma existencias de nuevo al publicar.</small>` : ''}
</section>
<section><h2>Diagnóstico de GA4</h2><p>Acciones registradas en el período. Un cero puede indicar que el evento aún no estaba publicado o que no hubo consentimiento.</p>
${table(['Evento','Veces'],signals.map(([k,v])=>[k,num(v)]))}
<small>${notes.map(esc).join(' ')}</small></section>
<footer><small>Informe privado generado el ${new Date().toLocaleString('es-CO',{timeZone:'America/Bogota'})} · Datos agregados · El inventario refleja el momento de generación.</small></footer></main>
<script>
const item=document.getElementById('item'),msg=document.getElementById('status');
function update(){msg.textContent='';for(const field of document.querySelectorAll('input'))field.value=item.value+field.dataset.query;}
if(item){item.onchange=update;update();}
for(const button of document.querySelectorAll('button'))button.onclick=async()=>{
  const field=button.previousElementSibling;field.select();
  try{await navigator.clipboard.writeText(field.value);msg.textContent='Enlace copiado.'}
  catch{msg.textContent='Enlace seleccionado. Usa Ctrl+C para copiarlo.'}
};
</script></html>`;
}
module.exports = { offers, activity, shortlist, render };
if (require.main === module) {
  const end = process.argv[2] || new Date(Date.now() - 77*3600000).toISOString().slice(0,10);
  load(end, Number(process.argv[3] || 28)).then(data => process.stdout.write(render(data))).catch(error => {
    console.error(error.message);
    process.exitCode = 1;
  });
}
