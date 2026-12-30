'use strict';
const test=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const os=require('node:os');
const path=require('node:path');
const {parse,series,funnel,channel,paginate,windowFor,events,webCash,checkoutCohort}=require('../tools/google/data.cjs');
const {offers,shortlist}=require('../tools/bsc-google-panel.cjs');
const {render,update}=require('../tools/google/update.cjs');
const {gatewayReport,journeyRows,cartWindows}=require('../tools/google/data.cjs');

test('only mature, balanced and fixed cart cohorts reach the offline dashboard',()=>{
  const row={eligible:2,unlinked:1,ordered:0,paid:1,emptied:0,stopped:0,paid_later:1,email:'private'};
  assert.equal(cartWindows(null),null);
  assert.deepEqual(cartWindows({m30:row,h24:row,d7:row})[0],[2,1,0,1,0,0,1]);
  assert.throws(()=>cartWindows({m30:row,h24:row,d7:{...row,eligible:3}}));
});

test('gateway pages keep absent IDs apart from declines and legacy coverage',()=>{
  const read=page=>({
    scope:'known_web_order_transactions_only',page,next_page:page===1?2:null,
    orders:2,incomplete:0,retries:0,
    totals:{matched_paid:0,approved_not_recorded:0,multiple_approved:0,mismatch:0,declined:1,
      pending:0,voided:0,error:0,no_id:1,unknown:0},
    no_id_stages:{checkout:page===1?1:0,prepared:page===2?1:0,unknown:0},
    age_groups:{h24:{eligible:2,no_id:1,matched_paid:0,pending:0,declined:1},d7:{eligible:0,no_id:0,matched_paid:0,pending:0,declined:0}},
    reasons:{authentication:1,user_rejected:0,unspecified:0}
  });
  const data=gatewayReport(read);
  assert.equal(data.orders,4);
  assert.equal(data.result.declined,2);
  assert.equal(data.result.no_id,2);
  assert.equal(data.ages[0].no_id,2);
  assert.equal(data.ages[1].eligible,0);
  assert.deepEqual(data.stages,{checkout:1,prepared:1,unknown:0});
  assert.equal(gatewayReport(p=>({...read(p),no_id_stages:null})).stages,null);
  assert.throws(()=>gatewayReport(p=>({...read(p),next_page:3})));
  assert.throws(()=>gatewayReport(p=>({...read(p),orders:4})));
  assert.throws(()=>gatewayReport(p=>({...read(p),no_id_stages:{checkout:1,prepared:1,unknown:0}})));
});

test('dashboard drops arbitrary event details, placements and names',()=>{
  const row=['cta_click','checkout','activate',7,4];
  assert.deepEqual(journeyRows([row,['cta_click','checkout','private',1,1],
    ['cta_click','private','activate',1,1],['private','checkout','activate',1,1]]),[row]);
});

test('creation cohorts separate payment status from devices and drop arbitrary details',()=>{
  const web={device:{mobile:{created:3,paid:1},custom:{created:1,paid:0}},outcome:{all:{created:4,paid:1}}};
  const orders={total:6,wompi:{paid:1,failed:1,cancelled:2}};
  const c=checkoutCohort(web,orders);
  assert.equal(c.count,4);
  assert.deepEqual(c.devices.unknown,[1,0]);
  assert.deepEqual(c.devices.mobile,[3,1]);
  assert.throws(()=>checkoutCohort(web,{total:4,wompi:{unclassified:1}}));
  assert.throws(()=>checkoutCohort(web,{total:1,wompi:orders.wompi}));
  web.device.mobile.paid=2;
  assert.throws(()=>checkoutCohort(web,orders));
});
test('server coverage only includes consistent allowlisted counters and remains optional',()=>{
  const report={total:{paid_orders:2},channels:{web:{paid_orders:2,gross:30000,net:30000,refunds:0}}};
  assert.equal(webCash(report).delivery,undefined);
  const purchase={no_consent:1,no_client:1,revoked:0,no_receipt:0,storage_error:0,no_stream:0,accepted:0,
    unconfirmed:0,ineligible:0,no_context:0,unverified:0,client_id:'private'};
  report.ga4_delivery={purchase};
  assert.equal(webCash(report).delivery.no_client,1);
  assert(!JSON.stringify(webCash(report)).includes('private'));
  purchase.accepted=1;
  assert.equal(webCash(report).delivery,undefined);
  purchase.accepted=-1;
  assert.equal(webCash(report).paid,2);
  assert.equal(webCash(report).delivery,undefined);
});
test('sessions do not become payments and unknown campaign text cannot reach the dashboard',()=>{
  assert.equal(channel('L.Instagram.com'),'Instagram');
  assert.equal(channel('vm.tiktok.com'),'TikTok');
  assert.equal(channel('whatsapp'),'WhatsApp');
  assert.equal(channel('test@example.invalid'),'Otros');
  assert.equal(channel('instagram.com.example.com'),'Otros');
  assert.equal(events.length,new Set(events).size);
  for (const e of ['catalog_no_results','cart_add_error','view_promotion','purchase','coupon_result']) assert(events.includes(e));
});
test('dates cross months and calendar years, missing rows are not manufactured zeros',()=>{
  const range=windowFor('2027-01-01',3);
  assert.equal(range.start_date,'2026-12-30');
  assert.deepEqual(series([['20270101',2,6],['20261230',0,0]],range),
    [['2026-12-30',0,0],['2026-12-31',null,null],['2027-01-01',2,6]]);
  assert.throws(()=>windowFor('2026-02-30',7));
});
test('rejects incomplete or sampled MCP reports',()=>{
  const reply={dimension_headers:[{name:'date'}],metric_headers:[{name:'sessions'}],
    rows:[{dimension_values:[{value:'20261201'}],metric_values:[{value:'8'}]}],row_count:1};
  const read=r=>parse(r,['date'],['sessions']);
  assert.deepEqual(read(reply),[['20261201',8]]);
  assert.throws(()=>read({...reply,row_count:2}));
  assert.throws(()=>read({...reply,metadata:{sampling_metadatas:[{}]}}));
  assert.throws(()=>read({...reply,metric_headers:[{name:'eventCount'}]}));
  assert.throws(()=>read({...reply,metadata:{time_zone:'UTC'}}));
});
test('GA4 ordered users are independent of raw event counts',()=>{
  const sample={funnel_table:{metric_headers:[{name:'activeUsers'}],rows:[]}};
  assert.equal(funnel(sample),null);
  const step=(name,value)=>({dimension_values:[{value:name}],metric_values:[{value}]});
  sample.funnel_table.rows=[step('1. view_item','20'),step('2. add_to_cart','5')];
  assert.deepEqual(funnel(sample),[20,5,0,0]);
  sample.funnel_table.rows.push(step('3. begin_checkout','9'));
  assert.equal(funnel(sample),null);
});
test('inventory and funnel never mix duplicated, truncated or changing pages',()=>{
  const first={page:1,matched:2,items:[{id:14}],next_page:2};
  const last={page:2,matched:2,items:[{id:17}],next_page:null};
  assert.equal(paginate(first,i=>i===2?last:null).size,2);
  assert.throws(()=>paginate(first,()=>({...last,matched:3})));
  assert.throws(()=>paginate(first,()=>({...last,items:first.items})));
  assert.throws(()=>paginate(first,()=>({...last,items:[]})));
});
test('catalog excludes missing or conflicting brands, sold out items and private URLs',()=>{
  const item=(title,brand,slug,stock='in_stock')=>'<item><g:title>'+title+'</g:title><g:brand>'+brand+
    '</g:brand><g:link>https://bubblesskincare.com/product/'+slug+'/</g:link><g:price>1000 COP</g:price><g:availability>'+
    stock+'</g:availability></item>';
  const rss='<rss>'+item('Toner MOONSHOT','MOONSHOT','a')+item('Cream MOONSHOT - 20ml','OTHER','b')+
    item('Sample','','c')+item('Kit MOONSHOT','MOONSHOT','d','out_of_stock')+'</rss>';
  const list=shortlist(offers(rss),['a','b','c','d'].map(s=>['/product/'+s+'/?email=test',2,10]));
  assert.equal(list.length,1);
  assert.equal(list[0].path,'/product/a/');
  assert.throws(()=>offers(rss.replace('bubblesskincare.com','example.com')));
});
test('markup, script terminators and replacement strings in the catalog stay inert',()=>{
  const input={name:'</script><script>test()</script><a onclick="test()"> $&'};
  const html=render(input);
  assert(!html.includes('<script>test()'));
  assert.deepEqual(JSON.parse(html.match(/id="source" type="application\/json">(.+?)<\/script>/)[1]),input);
});
test('automatic refresh keeps the last valid panel, never logs errors with credentials and respects locks',async t=>{
  const directory=fs.mkdtempSync(path.join(os.tmpdir(),'bsc-panel-'));
  t.after(()=>fs.rmSync(directory,{force:true,recursive:true}));
  const load=async()=>({generatedAt:new Date().toISOString(),catalog:{},periods:[7,28].map(days=>({days,ga:{counts:{}},bsc:{cash:{net:0},products:[]}}))});
  const file=await update({directory,load});
  const copy=fs.readFileSync(file,'utf8');
  const fail=()=>{throw Error('sensitive data')};
  await update({directory,automatic:true,load:fail});
  await assert.rejects(update({directory,load:fail}));
  assert.equal(fs.readFileSync(file,'utf8'),copy);
  assert(!fs.readFileSync(path.join(directory,'estado.json'),'utf8').includes('sensitive data'));
  assert(!fs.existsSync(path.join(directory,'actualizando.lock')));
  fs.writeFileSync(path.join(directory,'actualizando.lock'),'');
  assert.equal(await update({directory,load:fail}),undefined);
});
