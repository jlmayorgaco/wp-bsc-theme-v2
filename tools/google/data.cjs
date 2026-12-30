'use strict';
// Only aggregate counts, public offer fields and current catalog labels leave the collectors.
const { connect } = require('./mcp-client.cjs');
const { checked, sales, fetchReport, shift } = require('../bsc-daily-close.cjs');
const { observations, journey, spec, places } = require('../bsc-ga4-daily.cjs');
const { offers, shortlist } = require('../bsc-google-panel.cjs');

const origin = 'https://bubblesskincare.com';
const steps = ['view_item', 'add_to_cart', 'begin_checkout', 'purchase'];
const diagnostics = ['form_validated','checkout_accepted','wompi_step','checkout_error','whatsapp_click','refund'];
const events = ['page_view','view_item_list','select_item','remove_from_cart','view_cart',
  'add_shipping_info','add_payment_info', ...steps, ...diagnostics, ...observations, ...journey];
const search = ['organicGoogleSearchClicks','organicGoogleSearchImpressions'];
const social = ['Instagram','TikTok','WhatsApp','Facebook','Google','Directo','Otros'];
const pieces = ['historia_textura','historia_tamano','perfil','asesoria'];
const detail = new Set(('empty sold_out whatsapp_intent product suggestion all http invalid network price category attribute '
  + 'price_desc date popularity rating default other sort filter color size before_add stock rejected applied '
  + 'restock menu floating footer contact content support product_page general header home cart checkout '
  + 'form_validation gateway_unavailable city_load shipping order_review order_submission wompi_timeout '
  + 'wompi_load_error wompi_unavailable wompi_open_error wompi_opening wompi_waiting wompi_web_checkout '
  + 'wompi_closed wompi_return wompi_check_status').split(' '));
const checkedNumber = value => {
  if (typeof value === 'string' && !/^\d+$/.test(value)) throw Error('Recuento no numérico.');
  if (!['number','string'].includes(typeof value) || !Number.isSafeInteger(+value) || +value < 0) throw Error('Recuento inválido.');
  return +value;
};
const entries = keys => Object.fromEntries(keys.map(k => [k,0]));
const sum = (arr,k) => arr.reduce((n,r)=>n+r[k],0);

function channel(source) {
  const key = source.toLowerCase().replace(/^www\./,'');
  if (['ig','instagram','instagram.com','l.instagram.com','m.instagram.com'].includes(key)) return 'Instagram';
  if (['tt','tiktok','tiktok.com','vm.tiktok.com','m.tiktok.com'].includes(key)) return 'TikTok';
  if (['wa','whatsapp','whatsapp.com','web.whatsapp.com','wa.me','api.whatsapp.com'].includes(key)) return 'WhatsApp';
  if (['fb','facebook','facebook.com','m.facebook.com','l.facebook.com','lm.facebook.com'].includes(key)) return 'Facebook';
  if (['google','google.com','google.com.co'].includes(key)) return 'Google';
  if (['(direct)','typein','direct'].includes(key)) return 'Directo';
  return 'Otros';
}

function parse(data, dimensions, metrics) {
  const meta = data.metadata || {};
  if (data.dimension_headers?.map(h=>h.name).join() !== dimensions.join() ||
      data.metric_headers?.map(h=>h.name).join() !== metrics.join() ||
      !Array.isArray(data.rows) || data.row_count !== data.rows.length ||
      meta.data_loss_from_other_row || meta.sampling_metadatas?.length || meta.data_truncation_reasons?.length ||
      (meta.time_zone && meta.time_zone !== 'America/Bogota')) throw Error('Corte parcial o incompatible de Google.');
  return data.rows.map(r=>{
    const dims = r.dimension_values.map(x=>x.value);
    const count = r.metric_values.map(x=>checkedNumber(x.value));
    if (dims.length !== dimensions.length || count.length !== metrics.length) throw Error('Columnas incompletas.');
    return [...dims,...count];
  });
}

function funnel(data, sequence=steps) {
  const table = data.funnel_table;
  if (!table?.rows?.length || table.metadata?.sampling_metadatas?.length ||
    table.metric_headers?.[0]?.name !== 'activeUsers') return null;
  const bins = sequence.map(()=>0);
  for (const r of table.rows) {
    const index = sequence.findIndex((s,i)=>r.dimension_values[0].value === (i+1)+'. '+s);
    if (index < 0) return null;
    bins[index] = checkedNumber(r.metric_values[0].value);
  }
  return bins.every((n,i)=>!i || n<=bins[i-1]) ? bins : null;
}

function windowFor(end,length) {
  return { start_date:shift(end,1-length), end_date:end };
}
function rollup(rows,keys) {
  const totals = entries(keys);
  for (const [k,n] of rows) if (Object.hasOwn(totals,k)) totals[k]+=n;
  return totals;
}
function series(rows,range) {
  const byDate = new Map(rows.map(([day,...v])=>[day,v]));
  const days = [];
  for (let d=range.start_date; d<=range.end_date; d=shift(d,1)) {
    days.push([d,...(byDate.get(d.replaceAll('-','')) || [null,null])]);
  }
  return days;
}
async function analytics(mcp, range, prior, catalog, short=false) {
  const gaps = [];
  async function report(dims, stats, period=range, dimension_filter) {
    const d = await mcp.query('run_report',{ date_ranges:[period], dimensions:dims, metrics:stats,
      ...(dimension_filter ? {dimension_filter}:{}), limit:10000 });
    if (d.metadata?.subject_to_thresholding) gaps.push('Google puede aplicar umbrales de privacidad.');
    return parse(d,dims,stats);
  }
  async function optional(name, load) {
    try { return await load(); } catch { gaps.push(name); return null; }
  }
  const filter = (field_name,values)=>({filter:{field_name,in_list_filter:{values,case_sensitive:true}}});
  const activity = await report(['eventName'],['eventCount'],range,filter('eventName',events));
  const counts = rollup(activity, events);
  const summary = await report([],['sessions','totalUsers','screenPageViews']);
  const totals = summary[0] || [null,null,null];
  if (short) return { counts, totals, gaps };
  const trend = series(await report(['date'],['sessions','screenPageViews']),range);
  const users = await optional('Embudo de usuarios',async()=>funnel(await mcp.query('run_funnel_report',{
    date_ranges:[range],funnel_steps:steps.map(event=>({name:event,event})),
  })));
  const buyingSteps=['add_to_cart','begin_checkout','form_validated','checkout_accepted','purchase'];
  const buying=counts.add_to_cart ? await optional('Desde la bolsa',async()=>funnel(await mcp.query('run_funnel_report',{
    date_ranges:[range],funnel_steps:buyingSteps.map(event=>({name:event,event}))
  }),buyingSteps)) : null;
  const prev = (await report([],['sessions','totalUsers','screenPageViews'],prior))[0] || [null,null,null];
  const salesSources = await report(['sessionSource'],['sessions','checkouts','ecommercePurchases']);
  const channels = Object.fromEntries(social.map(k=>[k,[0,0,0]]));
  for (const [source,...vals] of salesSources) vals.forEach((v,i)=>channels[channel(source)][i]+=v);
  const creatives = await optional('Contenido de campaña',async()=>{
    const r = await report(['sessionSource','sessionManualAdContent'],['sessions','ecommercePurchases'],range,
      filter('sessionCampaignName',['bsc_catalogo']));
    return r.filter(([s,p])=>pieces.includes(p) && ['instagram','tiktok','whatsapp'].includes(s))
      .map(([s,p,n,b])=>[channel(s),p,n,b]);
  });
  const breakdown = await report(['deviceCategory','eventName'],['eventCount'],range,filter('eventName',events));
  const devices = Object.fromEntries(['mobile','desktop','tablet'].map(k=>[k,rollup(
    breakdown.filter(r=>r[0]===k).map(([,e,n])=>[e,n]),events)]));
  const details = [];
  for (const [dimension, names] of [['bsc_detail',observations.slice(2)],['placement',['whatsapp_click']],['checkout_stage',['checkout_error','wompi_step']]]) {
    const r = await optional('Dimensión '+dimension,()=>report(['eventName','customEvent:'+dimension],
      ['eventCount'],range,filter('eventName',names)));
    for (const [name,value,n] of r||[]) if (names.includes(name) && detail.has(value)) details.push([name,value,n]);
  }
  const interactions=journey.some(k=>counts[k]) ? await optional('Interacciones',async()=>journeyRows(await report(
    ['eventName','customEvent:placement','customEvent:bsc_detail'],['eventCount','totalUsers'],range,filter('eventName',journey)))) : null;
  const seo = await optional('Búsqueda orgánica en Google',async()=>{
    const current = await report(['date'],search);
    const previous = await report(['date'],search,prior);
    const mobile = await report(['deviceCategory'],search);
    if (!current.length) throw Error('Sin filas de Search Console');
    return { clicks:sum(current,1), impressions:sum(current,2),
      previous:previous.length ? [sum(previous,1),sum(previous,2)]:null,
      mobile:mobile.find(r=>r[0]==='mobile')?.slice(1)||null, daily:series(current,range) };
  });
  const top = !catalog ? null : await optional('Cruce de catálogo y búsqueda',async()=>{
    const pages = await report(['landingPagePlusQueryString'],search,range,
      {filter:{field_name:'landingPagePlusQueryString',string_filter:{match_type:'BEGINS_WITH',value:'/product/'}}});
    // Only the path of an in-stock, reviewed public offer can appear on the page.
    return shortlist(catalog,pages).map(({path,title,clicks,impressions,price})=>({path,title,clicks,impressions,price}));
  });
  return { counts,totals,prev,trend,users,buying,channels,creatives,devices,details,interactions,seo,top,gaps:[...new Set(gaps)] };
}

function journeyRows(rows) {
  return rows.filter(([name,slot,kind])=>journey.includes(name) && places.includes(slot) && spec[name].includes(kind))
    .map(([name,slot,kind,count,users])=>[name,slot,kind,checkedNumber(count),checkedNumber(users)]);
}

function cartWindows(raw) {
  if(!raw) return null;
  const keys=['unlinked','ordered','paid','emptied','stopped'];
  const rows=['m30','h24','d7'].map(slot=>{
    const item=raw[slot], size=checkedNumber(item.eligible);
    const counts=keys.map(k=>checkedNumber(item[k]));
    const later=checkedNumber(item.paid_later);
    if(counts.reduce((a,b)=>a+b,0)!==size || later>size-counts[2]) throw Error('Corte de carritos inconsistente.');
    return [size,...counts,later];
  });
  if(rows[0][0]<rows[1][0] || rows[1][0]<rows[2][0]) throw Error('Ventanas de carritos inconsistentes.');
  return rows;
}

// Read only verified gateway reports. Never infer a decline from a missing ID.
function gatewayReport(read) {
  const result=entries(['matched_paid','approved_not_recorded','multiple_approved','mismatch','declined',
    'pending','voided','error','no_id','unknown']);
  const stages=entries(['checkout','prepared','unknown']);
  const ages=['h24','d7'].map(()=>entries(['eligible','no_id','matched_paid','pending','declined']));
  let hasAges=true;
  const reasons=entries(['authentication','user_rejected','unspecified']);
  let orders=0,incomplete=0,retries=0,hasStages=true;
  for(let page=1;page<=10;page++){
    const r=read(page);
    if(r.page!==page || r.scope!=='known_web_order_transactions_only' ||
      Object.keys(result).reduce((sum,key)=>sum+checkedNumber(r.totals?.[key]),0)!==checkedNumber(r.orders)) throw Error('Conciliación incompleta.');
    orders+=checkedNumber(r.orders);
    incomplete+=checkedNumber(r.incomplete);
    retries+=checkedNumber(r.retries);
    for(const key of Object.keys(result)) result[key]+=checkedNumber(r.totals[key]);
    for(const key of Object.keys(reasons)) reasons[key]+=checkedNumber(r.reasons[key]);
    if(!r.no_id_stages) hasStages=false;
    else for(const key of Object.keys(stages)) stages[key]+=checkedNumber(r.no_id_stages[key]);
    if(!r.age_groups) hasAges=false;
    else ['h24','d7'].forEach((slot,i)=>{
      for(const key of Object.keys(ages[i])) ages[i][key]+=checkedNumber(r.age_groups[slot][key]);
    });
    if(r.next_page===null){
      if(hasStages && Object.values(stages).reduce((a,b)=>a+b,0)!==result.no_id) throw Error('Etapas de pago inconsistentes.');
      if(hasAges && (ages[0].eligible>orders || ages[1].eligible>ages[0].eligible ||
        ages.some(a=>a.no_id+a.matched_paid+a.pending+a.declined>a.eligible))) throw Error('Antigüedad de pedidos inconsistente.');
      return {orders,result,incomplete,retries,stages:hasStages?stages:null,ages:hasAges?ages:null,reasons};
    }
    if(r.next_page!==page+1) throw Error('Paginación de pagos incorrecta.');
  }
  throw Error('Límite seguro de consultas del panel.');
}

async function get(url) {
  const response = await fetch(origin+url,{redirect:'error', signal:AbortSignal.timeout(25000)});
  if (!response.ok) throw Error('Página pública sin respuesta.');
  return response.text();
}
async function health() {
  return Promise.all([['Portada','/'],['Skin Care','/product-category/group-skin-care/']].map(async ([name,url])=>{
    const start = Date.now();
    try {
      const html = await get(url);
      const ok = (html.match(/<a\b[^>]*>/gi)||[]).some(a=>/\bcard__images\b/.test(a) && /href=["'](?:https:\/\/bubblesskincare\.com)?\/product\//i.test(a));
      return {name,ok,ms:Date.now()-start};
    } catch { return {name,ok:false,ms:null}; }
  }));
}
function readWindow(name,range,page) {
  const {start_date:from,end_date:to} = range;
  return checked(fetchReport(name,from,to,page),from,to);
}
function paginate(first, next) {
  const out = new Map();
  let page = first;
  for (let i=1; i<=20; i++) {
    if (page.page!==i || page.matched!==first.matched || !Array.isArray(page.items)) throw Error('Paginación incompatible.');
    for (const row of page.items) {
      const id = checkedNumber(row.id);
      if (out.has(id)) throw Error('Se repitió un producto durante la lectura.');
      out.set(id,row);
    }
    if (page.next_page===null) {
      if (out.size!==first.matched) throw Error('Catálogo parcial.');
      return out;
    }
    if (page.next_page!==i+1 || i===20) throw Error('Revisa la paginación del catálogo.');
    page=next(i+1);
  }
}
function webCash(report) {
  const cash = sales(report);
  const input = report.ga4_delivery?.purchase;
  if (!input) return cash;
  // Older servers may expose only the original five counters. Do not infer a reason.
  const keys = ['accepted','unconfirmed','no_context','ineligible','unverified','no_consent',
    'revoked','no_receipt','no_client','no_stream','storage_error'];
  try {
    const counts = Object.fromEntries(keys.map(k=>[k,checkedNumber(input[k])]));
    if (Object.values(counts).reduce((a,b)=>a+b,0)===cash.paid) cash.delivery=counts;
  } catch { /* Keep verified payments even when optional diagnostics are incomplete. */ }
  return cash;
}
function checkoutCohort(web,orders) {
  const devices = Object.fromEntries(['mobile','desktop','tablet','unknown'].map(d=>[d,[0,0]]));
  if (!web.device || !web.outcome || !orders?.wompi) throw Error('Sin desglose de pedidos.');
  for (const [key,row] of Object.entries(web.device)) {
    const created=checkedNumber(row.created), paid=checkedNumber(row.paid);
    if (paid>created) throw Error('Más pagos que pedidos.');
    const pair=Object.hasOwn(devices,key)?devices[key]:devices.unknown;
    pair[0]+=created;
    pair[1]+=paid;
  }
  const totals=Object.values(web.outcome);
  if (['created','paid'].some((k,i)=>totals.reduce((v,r)=>v+checkedNumber(r[k]),0)!==sum(Object.values(devices),i))) {
    throw Error('Pedidos por dispositivo incompletos.');
  }
  const wompi=entries(['paid','failed','cancelled','expired','pending','review']);
  for (const [key,value] of Object.entries(orders.wompi)) {
    if (!Object.hasOwn(wompi,key)) throw Error('Estado desconocido de Wompi.');
    wompi[key]=checkedNumber(value);
  }
  const count=Object.values(wompi).reduce((a,b)=>a+b,0);
  if (count>checkedNumber(orders.total)) throw Error('Pedidos Wompi fuera del rango.');
  return {devices,wompi,count};
}
function storeWindow(range,prior,inventory) {
  const cash = webCash(readWindow('sales',range));
  const oldCash = sales(readWindow('sales',prior));
  const f = readWindow('funnel',range,1);
  const actions = {};
  for (const event of ['view_item_list','view_item','add_to_cart','begin_checkout','search','search_no_results']) {
    actions[event]=checkedNumber(f.events[event]);
  }
  const daily = Object.entries(f.daily).filter(([d])=>d>=range.start_date && d<=range.end_date)
    .map(([d,r])=>[d,...steps.slice(0,3).map(e=>checkedNumber(r[e]))]).sort((a,b)=>a[0].localeCompare(b[0]));
  const web = Object.fromEntries(social.map(k=>[k,[0,0]]));
  for (const [source, row] of Object.entries(f.web.source || {})) {
    const pair = web[channel(source)];
    pair[0]+=checkedNumber(row.created);
    pair[1]+=checkedNumber(row.paid);
  }
  let products = null;
  if (inventory) {
    try {
      const all = paginate(f,page=>readWindow('funnel',range,page));
      products = Array.from(all,([id,row])=>{
        const item=inventory.get(id);
        const name=item?.name ? String(item.name).slice(0,140) : 'Sin ficha actual · '+id;
        const stock=item?.state==='untracked' || !item || item.quantity==null ? null : Number(item.quantity);
        return [name,Number.isFinite(stock)?stock:null,...['views','added_units','web_units'].map(k=>checkedNumber(row[k]))];
      }).sort((a,b)=>b[2]-a[2]);
    } catch { /* Missing or changing inventory must not look like zero demand. */ }
  }
  let checkout=null;
  try { checkout=checkoutCohort(f.web,readWindow('orders',range)); }
  catch { /* A missing status report must not look like zero failed payments. */ }
  let gateway=null;
  try { gateway=gatewayReport(page=>readWindow('reconciliation',range,page)); }
  catch { /* Hide the whole breakdown if even one page failed. */ }
  const carts={};
  carts.days=f.cart_days==null?null:checkedNumber(f.cart_days);
  carts.windows=cartWindows(f.cart_windows);
  for(const k of ['capture','email','recovered','order','paid','recovered_paid']) {
    const v=f.events['abandoned_cart_'+k];
    carts[k]=v==null?null:checkedNumber(v);
  }
  return {cash,oldCash,actions,daily,web,products,checkout,gateway,carts};
}
async function collect() {
  const status = fetchReport('status');
  const today = new Date(Date.now()-5*3600000).toISOString().slice(0,10);
  if (!status.read_only || status.currency!=='COP' || !['-05:00','America/Bogota'].includes(status.timezone)
      || !status.generated_at?.startsWith(today)) throw Error('La hora o la moneda de la tienda cambió.');
  const end = shift(today,-3);
  const periods = [28,7].map(days=>({days, range:windowFor(end,days),prior:windowFor(shift(end,-days),days)}));
  const mcp = await connect();
  const result = {today, periods, protocol:'Google Analytics MCP', catalog:null};
  try {
    const catalog = await get('/?feed=bsc-google-merchant').then(offers).catch(()=>null);
    if (catalog) result.catalog = { count:catalog.length, live:catalog.filter(p=>p.stock).length,
      noId:catalog.filter(p=>!p.hasId).length,
      reviews:catalog.filter(p=>p.review).map(({path,title,review})=>({path,title,review})) };
    for (const p of periods) p.ga=await analytics(mcp,p.range,p.prior,catalog);
    result.pulse = await analytics(mcp,windowFor(today,1),null,null,true);
  } finally { mcp.close(); }
  result.pulse.cash=webCash(readWindow('sales',windowFor(today,1)));
  let inventory = null;
  try {
    const first=fetchReport('inventory');
    inventory=paginate(first,page=>fetchReport('inventory',undefined,undefined,page));
    const counts=Object.fromEntries(['out','low','available','untracked'].map(k=>[k,checkedNumber(first.counts[k])]));
    if (Object.values(counts).reduce((a,b)=>a+b,0)===inventory.size) result.stock=counts;
  } catch { /* Suppress missing inventory and comparisons. */ }
  for (const p of periods) p.bsc=storeWindow(p.range,p.prior,inventory);
  result.checks=await health();
  result.generatedAt=new Date().toISOString();
  return result;
}
module.exports = { collect, parse, funnel, channel, windowFor, paginate, series, rollup, events, webCash, checkoutCohort, gatewayReport, journeyRows, cartWindows };
