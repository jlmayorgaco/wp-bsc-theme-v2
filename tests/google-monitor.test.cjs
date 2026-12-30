const fs=require('node:fs'),assert=require('node:assert/strict'),vm=require('node:vm');
const code=fs.readFileSync(require('node:path').join(__dirname,'../tools/google/monitor.gs'),'utf8');
(async()=>{
const pages=['https://bubblesskincare.com/','https://bubblesskincare.com/product-category/group-skin-care/'];
const sample={};
for(const u of pages) sample[u]='<a href="/product/prueba/" class="card__images"></a>';
let store={},triggerList=[],sent=[],logs=[],quota=100,scenario={},email='bsc@example.invalid',times=0;
const api={
  console:{log:x=>logs.push(x)},
  Session:{getEffectiveUser:()=>({getEmail:()=>email})},
  LockService:{getUserLock:()=>({waitLock(){},tryLock:()=>true,releaseLock(){}})},
  ScriptApp:{getProjectTriggers:()=>triggerList,deleteTrigger(t){triggerList=triggerList.filter(x=>x!==t)},newTrigger:(fn)=>({timeBased:()=>({everyMinutes:(minutes)=>({create:()=>{assert.equal(minutes,15);triggerList.push({getHandlerFunction:()=>fn})}})})})},
  PropertiesService:{getUserProperties:()=>({getProperty:k=>store[k],setProperty:(k,v)=>{store[k]=v},deleteProperty:k=>{delete store[k]}})},
  MailApp:{getRemainingDailyQuota:()=>quota,sendEmail(to,subject,body){assert.equal(to,email);sent.push([subject,body]);}},
  Utilities:{formatDate:()=> '2026-12-30 10:00'},
  UrlFetchApp:{fetch(u,opts){times++;assert.ok(pages.includes(u));assert.equal(opts.method,'get');assert.equal(opts.followRedirects,false);const r=scenario[u];if(r==='timeout')throw Error('Timeout');return {getResponseCode:()=>typeof r==='number'?r:200,getContentText:()=>r==='empty'?'<title>Wrong page</title>':sample[u]}}}
};
vm.runInNewContext(code,api);
const tick=()=>api.revisarBubbles({triggerUid:'123'});
assert(api.probarBubbles()); console.log(logs[0]);assert.equal(times,2);assert.equal(sent.length,0);assert.equal(triggerList.length,0);
scenario[pages[0]]='empty';assert.throws(()=>api.activarBubbles());assert.equal(triggerList.length,0);
scenario={};api.activarBubbles();api.activarBubbles();assert.equal(triggerList.length,1);tick();
scenario[pages[0]]=503;tick();scenario={};tick();assert.equal(sent.length,0);
scenario[pages[0]]='empty';tick();api.revisarBubbles();assert.equal(sent.length,0);tick();assert.equal(sent.length,1);assert(sent[0][1].includes('sin fichas'));tick();assert.equal(sent.length,1);
scenario={};tick();assert.equal(sent.length,1);tick();assert.equal(sent.length,2);assert(sent[1][0].includes('recuperada'));
scenario[pages[0]]=301;scenario[pages[1]]='timeout';tick();quota=0;assert.throws(tick);assert.equal(sent.length,2);quota=90;tick();assert.equal(sent.length,3);assert(sent[2][1].includes('HTTP 301'));assert(sent[2][1].includes('verificable'));
scenario[pages[0]]=200;tick();tick();assert.equal(sent.length,4);assert(sent[3][0].includes('Revisar'));tick();assert.equal(sent.length,4);
triggerList.push({getHandlerFunction:()=>'anotherTrigger'});api.detenerBubbles();assert.equal(triggerList.length,1);assert.equal(triggerList[0].getHandlerFunction(),'anotherTrigger');assert.deepEqual(store,{});console.log('OK. Sin envíos reales. Pruebas locales de instalación, pausa, deduplicación, recuperación, cuota, redirección, tiempo de espera y HTML sin fichas.');
})().catch(e=>{console.error(e);process.exitCode=1})
