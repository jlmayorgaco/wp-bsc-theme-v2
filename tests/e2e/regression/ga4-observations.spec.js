// Actual theme handlers and WordPress jQuery. No requests leave the browser.
const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const origin = 'https://store.example.test';
const jquery = process.env.BSC_TEST_JQUERY || '../../../wp-includes/js/jquery/jquery.min.js';
const files = ['analytics', 'filters', 'cart', 'coupons', 'search'];
async function setup(page, consent = 'granted', path = '/?s=privado') {
  test.skip(!fs.existsSync(jquery), 'Requires WordPress jQuery or BSC_TEST_JQUERY');
  const errors = [];
  page.on('pageerror', e => errors.push(e.message));
  await page.context().addCookies([{url:origin,name:'bsc_analytics_consent',value:consent}]);
  await page.route('**/*', route => {
    const url = new URL(route.request().url());
    if (url.origin !== origin) return route.abort();
    if (url.pathname === '/jquery.js') return route.fulfill({path:jquery,contentType:'application/javascript'});
    if (files.some(f => url.pathname === '/' + f + '.js')) return route.fulfill({path:'js'+url.pathname,contentType:'application/javascript'});
    if (url.pathname === '/ajax') {
      const q = url.searchParams;
      const post = new URLSearchParams(route.request().postData() || '');
      if (q.get('action') === 'bsc_search_products') {
        if (q.get('q') === 'error') return route.fulfill({status:429,body:'limite'});
        return route.fulfill({json:{success:true,data:{products:[{name:'Producto',permalink:'#item'}]}}});
      }
      if (q.get('action') === 'bsc_filter_products') {
        if (q.get('orderby') === 'bad') return route.fulfill({json:{success:false}});
        return route.fulfill({json:{success:true,data:{'#bscProductsContainer':'<div class="bsc__products-empty"></div>'}}});
      }
      if (post.get('action') === 'bsc_add_to_cart') return route.fulfill({json:{success:false,data:{message:'Sin stock suficiente'}}});
      return route.fulfill({json:{success:false,data:{message:'No válido'}}});
    }
    return route.fulfill({contentType:'text/html', body: `<!doctype html><html><title>Prueba privada</title><body>
      <main class="bsc__search-page" data-bsc-search-empty="1">
      <a data-bsc-reformulate href="/?s=privado">Reformular</a>
      <div class="bsc__home-swiper"><div data-bsc-promotion="slide_234" style="height:60px"><a href="#promo" class="hero__button">Banner</a></div></div>
      <a class="bsc-search-stock__request" href="https://wa.me/12345678?text=privado">Aviso</a>
      <div class="bsc__header--desktop"><div class="header__search"><input class="header-search-input"><ul class="search-results"></ul></div></div>
      <div class="bsc-mobile-search-panel"><input class="header-search-input"><ul class="search-results"></ul></div>
      <form id="bscFiltersForm"><select name="orderby"><option value="menu_order">Inicio</option><option value="price-desc">Por precio</option><option value="bad">Falla</option></select><input type="checkbox" name="attr" value="privado"></form>
      <div id="bscProductsContainer"></div>
      <div data-bsc-product-options><button data-bsc-size-option data-name="privado">Opción</button></div>
      <button class="bsc__button-add-to-cart is-selection-required" id="choose">Elige</button>
      <button class="bsc__button-add-to-cart" id="add" data-product_id="123">Agregar</button>
      <input id="bsc__coupon-input" value="privado"><button id="apply_coupon">Aplicar</button>
      <div id="bsc__coupon-notice"></div>
      </main><script src="/jquery.js"></script><script>
        window.events=[];
        window.gtag=(...args)=>{if(args[0]==='event') events.push(args.slice(1))};
        window.bsc_analytics={measurement_id:'G-QA',consent_required:true};
        window.bsc_ajax={ajax_url:'/ajax',empty_guest_cart:'1',nonce:'test'};
        window.bsc_search={ajax_url:'/ajax'};
        document.addEventListener('click',e=>{if(e.target.closest('a'))e.preventDefault()});
      </script>${files.map(f=>'<script src="/'+f+'.js"></script>').join('')}<script>jQuery(()=>window.started=true)</script></body></html>`});
  });
  await page.goto(origin+path);
  await page.waitForFunction(()=>window.started);
  return errors;
}
const names = page => page.evaluate(()=>events.map(x=>x[0]));
test('@webkit campaign impressions, search, filters, variants, cart and coupon',async({page})=>{
  const errors=await setup(page);
  await expect.poll(()=>names(page)).toContain('view_promotion');
  await page.locator('.hero__button').click();
  await page.locator('.bsc-search-stock__request').click();
  await page.locator('[data-bsc-reformulate]').click();
  await page.evaluate(()=>jQuery(document.body).trigger('bsc_cart_change', ['add_to_cart',{item_id:'123',price:123,quantity:1}]));
  await page.locator('[name=attr]').check();
  await expect.poll(()=>names(page)).toContain('catalog_filter_apply');
  await page.locator('select').selectOption('price-desc');
  await expect.poll(()=>names(page)).toContain('catalog_sort_change');
  await page.locator('select').selectOption('bad');
  await expect.poll(()=>names(page)).toContain('catalog_load_error');
  await page.locator('[data-bsc-size-option]').click();
  await page.locator('[data-bsc-size-option]').click();
  await page.locator('#choose').click();
  await page.locator('#add').click();
  await page.locator('#apply_coupon').click();
  const panel=page.viewportSize().width<=1024?'.bsc-mobile-search-panel':'.bsc__header--desktop';
  const input=page.locator(panel+' input');
  await input.fill('error');
  await expect.poll(()=>names(page)).toContain('search_suggestions_error');
  await input.fill('privado');
  await page.locator(panel+' .search-result-item').first().click();
  const rows=await page.evaluate(()=>events);
  expect(errors).toEqual([]);
  for(const event of ['search_no_results','back_in_stock_request','view_promotion','select_promotion',
    'search_reformulate','search_add_to_cart','search_result_select','search_suggestions_error','catalog_filter_apply','catalog_sort_change',
    'catalog_load_error','product_option_select','product_option_required','cart_add_error','coupon_result','whatsapp_click']) {
    expect(rows.filter(([name])=>name===event),event).toHaveLength(1);
  }
  expect(rows.filter(([name])=>name==='catalog_no_results')).toHaveLength(2);
  expect(rows.find(([n])=>n==='coupon_result')[1].bsc_detail).toBe('rejected');
  expect(rows.find(([n])=>n==='catalog_sort_change')[1].bsc_detail).toBe('price_desc');
  expect(rows.find(([n])=>n==='view_promotion')[1].promotion_id).toBe('slide_234');
  expect(JSON.stringify(rows)).not.toMatch(/privado|12345678|wa\.me|[?]s=|[?]text=|Sin stock/);
});
for (const [pref,path] of [['denied','/'],['unknown','/'],['granted','/checkout/order-pay/9/?key=x'],['granted','/?token=secret']]) {
  test('@webkit blocks observations '+pref+path,async({page})=>{
    const errors=await setup(page,pref,path);
    await page.locator('.hero__button').click();
    await page.locator('#choose').click();
    expect(await names(page)).toEqual([]);
    expect(errors).toEqual([]);
  });
}
test('@webkit invalid details, late responses, revocation and a broken tag',async({page})=>{
  const errors=await setup(page);
  await expect.poll(()=>names(page)).toContain('view_promotion');
  const attempt=await page.evaluate(()=>{
    const report=window.bscBeginObservation();
    report('coupon_result','correo@example.org');
    report('purchase','applied');
    report('constructor','applied');
    document.cookie='bsc_analytics_consent=denied;path=/';
    report('coupon_result','applied');
    const disabled=window.bscBeginObservation();
    document.cookie='bsc_analytics_consent=granted;path=/';
    disabled?.('coupon_result','applied');
    window.gtag=()=>{throw Error('unavailable')};
    window.bscBeginObservation()('coupon_result','applied');
    return events.map(x=>x[0]);
  });
  expect(attempt).toEqual(['search_no_results','view_promotion']);
  expect(errors).toEqual([]);
});
