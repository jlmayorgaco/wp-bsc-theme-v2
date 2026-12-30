// Isolated storefront and consent fixture. All analytics and payment traffic is intercepted.
const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const { spec, places } = require('../../../js/analytics-journey.js');
const jquery = process.env.BSC_TEST_JQUERY || '../../../wp-includes/js/jquery/jquery.min.js';
const origin = 'https://store.example.test';

async function load(page, consent = 'granted', payment = false) {
  test.skip(!fs.existsSync(jquery), 'Requires WordPress jQuery or BSC_TEST_JQUERY');
  const errors = [];
  page.on('pageerror', e => errors.push(e.message));
  await page.context().addCookies([{url:origin, name:'bsc_analytics_consent', value:consent}]);
  const html = payment ? '<button data-bsc-wompi-open>Reintentar</button>' : `
    <div class="bsc__product-price">Producto</div>
    <button class="bsc__button-add-to-cart">Agregar</button>
    <a href="#" class="footer__shopping-cart has-items">Pagar</a>
    <nav><a href="#menu">Menú</a></nav>
    <details class="bsc__product-detail-category"><summary>Ingredientes</summary></details>
    <form id="search"><input name="s" value="privado"></form>
    <form name="checkout"><input id="billing_email" type="email" required>
    <button type="button" id="place_order">Continuar</button></form>
    <script id="bsc-ga4-checkout" type="application/json">{"shipping_state":"charged"}</script>`;
  await page.route('**/*',route => route.request().isNavigationRequest()
    ? route.fulfill({contentType:'text/html', body:'<!doctype html><html><title>privado</title><body>'+html+'</body></html>'})
    : route.abort());
  await page.goto(origin + (payment ? '/checkout/order-pay/987654/?key=privado' : '/checkout/?s=privado'));
  await page.addScriptTag({path:jquery});
  await page.evaluate(() => {
    window.calls=[];
    window.gtag=(op,name,p)=>{if(op==='event') calls.push([name,p])};
    window.bsc_analytics={measurement_id:'G-QA',consent_required:true,vitals_url:location.origin+'/web-vitals.iife.js'};
    window.webVitals={onINP:cb=>{window.vital=cb}};
    document.addEventListener('submit', e => e.preventDefault());
  });
  await page.addScriptTag({path:'js/analytics-journey.js'});
  await page.addScriptTag({path:'js/analytics.js'});
  return errors;
}
const events = async page => (await page.evaluate(()=>calls)).filter(([key])=>Object.hasOwn(spec,key));
const names = rows => Array.from(new Set(rows.map(([key])=>key))).sort();

test('@webkit journey observes all 20 signals and strips private data from checkout and Wompi', async ({page})=>{
  const errors = await load(page);
  await expect.poll(async()=>names(await events(page))).toContain('section_visible');
  await page.evaluate(()=>{
    const $=window.jQuery;
    for (let i=0;i<3;i++) document.querySelector('.bsc__button-add-to-cart').click();
    $(document.body).trigger('added_to_cart');
    $(document.body).trigger('bsc_cart_change',['remove_from_cart',{item_id:'privado'},'remove']);
    $('nav a')[0].click();
    $('summary')[0].click();
    $('#search')[0].dispatchEvent(new Event('submit',{bubbles:true,cancelable:true}));
    window.bscJourney.search()('privado');
    window.bscJourney.search()('suggestions');
    window.vital({rating:'needs-improvement', value:220.5, target:'privado'});
    const input=$('#billing_email')[0];
    input.focus();
    input.checkValidity();
    input.value='privado@example.test';
    input.dispatchEvent(new Event('change',{bubbles:true}));
    $(document.body).trigger('updated_checkout',[{result:'success'}]);
    document.querySelector('#place_order').click();
    document.dispatchEvent(new CustomEvent('bsc:checkout',{detail:{stage:'form_validated'}}));
    $('form[name=checkout]').triggerHandler('checkout_place_order_success',[{result:'success',redirect:'/checkout/order-pay/987654/?key=privado'}]);
    window.dispatchEvent(new PageTransitionEvent('pageshow',{persisted:true}));
  });
  await expect.poll(async()=>names(await events(page))).toContain('cart_feedback');
  const shop=await events(page);
  expect(shop.filter(([k,p])=>k==='cta_visible' && p.placement==='add')).toHaveLength(1);
  expect(shop).toContainEqual(['ui_friction',expect.objectContaining({bsc_detail:'repeated'})]);
  expect(shop).toContainEqual(['cart_feedback',expect.objectContaining({bsc_detail:'checkout_ready'})]);
  expect(shop).toContainEqual(['web_vital',expect.objectContaining({bsc_value:220.5,placement:'inp'})]);
  const paymentErrors = await load(page,'granted',true);
  await page.evaluate(()=>{
    for (const state of ['loading','timeout','loading','opening','privado']) {
      document.dispatchEvent(new CustomEvent('bsc:wompi',{detail:{state}}));
    }
    document.querySelector('[data-bsc-wompi-open]').click();
  });
  const payment=await events(page);
  expect(payment).toContainEqual(['action_timing',expect.objectContaining({placement:'submit_to_wompi'})]);
  expect(await page.evaluate(()=>sessionStorage.getItem('bsc_ga4_submit_at'))).toBeNull();
  expect(payment.filter(([k])=>k==='wompi_load').map(([,p])=>p.bsc_detail)).toEqual(['requested','timeout','requested','available']);
  expect(payment.every(([,p])=>p.page_location===origin+'/checkout/')).toBe(true);
  const rows=[...shop,...payment];
  expect(Object.keys(spec)).toHaveLength(20);
  expect(names(rows)).toEqual(Object.keys(spec).sort());
  for(const [key,p] of rows) {
    expect(spec[key]).toContain(p.bsc_detail);
    expect(places).toContain(p.placement);
  }
  expect(JSON.stringify(rows)).not.toMatch(/privado|987654|key=|@|order-pay/);
  expect([...errors,...paymentErrors]).toEqual([]);
});

test('@webkit no observations without permission or after its withdrawal',async({page})=>{
  const errors=await load(page,'denied');
  await page.evaluate(()=>document.querySelector('nav a').click());
  expect(await events(page)).toEqual([]);
  expect(await page.evaluate(()=>typeof window.vital)).toBe('undefined');
  await load(page);
  await page.evaluate(()=>{
    const finish=window.bscJourney.search();
    document.cookie='bsc_analytics_consent=denied; path=/';
    calls.length=0;
    finish('results');
    window.vital({rating:'good',value:150});
    document.querySelector('nav a').click();
    window.jQuery(document.body).trigger('added_to_cart');
  });
  await page.waitForTimeout(1150);
  expect(await events(page)).toEqual([]);
  expect(errors).toEqual([]);
});
