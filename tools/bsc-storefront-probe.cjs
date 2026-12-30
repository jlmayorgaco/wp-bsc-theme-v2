#!/usr/bin/env node
'use strict';
// Run from a trusted runner. Public mode stops before changing the cart.
// The optional local journey uses a synthetic product and never places orders.
const fs = require('node:fs');
const path = require('node:path');
const {chromium} = require('playwright');

const publicOrigin = 'https://bubblesskincare.com';
const isolatedOrigin = 'http://127.0.0.1:18717';
const allowed = new Set(['bsc_add_to_cart','get_refreshed_fragments','update_order_review',
  'bsc_reload_city_fields','bsc_get_review_summary','bsc_get_cart_quantities','get_applied_coupons']);

function transition(previous, failure) {
  // A sold-out sample says nothing about the health of the checkout.
  if (failure === 'stock') return {failures:0, incident:previous.incident || null, signal:null};
  if (!failure) return {failures:0, incident:null, signal:previous.incident ? 'recovered' : null};
  const failures = (previous.failures || 0) + 1;
  const incident = previous.incident || (failures >= 2 ? failure : null);
  return {failures, incident, signal:incident && !previous.incident ? 'alert' : null};
}

function permitted(method, urlString, body, origin) {
  const u = new URL(urlString);
  if (u.origin !== origin || /order-pay|order-received|\/store\/v\d+\/checkout/.test(u.pathname)) return false;
  if (u.searchParams.has('add-to-cart') || u.searchParams.has('remove_item')) return false;
  if (method === 'GET') return !u.searchParams.has('wc-ajax') && !u.pathname.endsWith('admin-ajax.php');
  if (method !== 'POST' || origin !== isolatedOrigin) return false;
  const ajax = u.searchParams.get('wc-ajax');
  if (ajax) return allowed.has(ajax) && u.pathname === '/';
  return u.pathname === '/wp-admin/admin-ajax.php' && allowed.has(new URLSearchParams(body).get('action'));
}

async function probe(local, timeout = 12000) {
  const origin = local ? isolatedOrigin : publicOrigin;
  const browser = await chromium.launch();
  let step = 'home';
  try {
    const page = await browser.newPage({viewport:{width:390,height:844},isMobile:true,hasTouch:true,
      locale:'es-CO',serviceWorkers:'block'});
    await page.context().addCookies(['analytics','meta'].map(k=>({name:'bsc_'+k+'_consent',value:'denied',url:origin})));
    page.setDefaultTimeout(timeout);
    await page.route('**/*',route=>{
      const req = route.request();
      if (['image','media','font'].includes(req.resourceType()) ||
          !permitted(req.method(),req.url(),req.postData(),origin)) return route.abort();
      return route.continue();
    });
    const open = async (stage, pathname, selector) => {
      step = stage;
      const r = await page.goto(origin+pathname,{waitUntil:'domcontentloaded'});
      if (!r.ok() || new URL(page.url()).origin !== origin) throw Error('Bad response');
      await page.locator(selector).first().waitFor({state:'attached'});
    };
    await open('home','/','a.card__images');
    await open('catalog','/product-category/group-skin-care/','a.card__images[href*="/product/"]');
    const target = local ? '/product/crema-bsc-qa/' :
      await page.locator('a.card__images[href*="/product/"]').first().getAttribute('href');
    const product = new URL(target,origin);
    if (product.origin !== origin || !/^\/product\/[^/]+\/?$/.test(product.pathname)) return 'catalog_link';
    await open('product',product.pathname,'h1');
    const sold = page.locator('.bsc__product-cart .stock.out-of-stock, .bsc__product-cart .bsc__button-add-to-cart:disabled[aria-label~="agotado" i]');
    if (await sold.count()) return 'stock';
    step = 'buy_button';
    const button = page.locator('.bsc__product-cart .bsc__button-add-to-cart:visible:enabled').first();
    await button.waitFor();
    if (!local) return null;
    step = 'cart';
    await button.click();
    await page.locator('.footer__cart-count').filter({hasText:/^1$/}).waitFor({state:'attached'});
    step = 'checkout';
    await page.locator('.footer__shopping-cart').click();
    await page.waitForURL('**/checkout/**',{waitUntil:'domcontentloaded'});
    await page.locator('#billing_state').waitFor();
    step = 'shipping';
    await page.locator('#billing_state').selectOption('Cundinamarca');
    const city = await page.locator('#billing_city option[value*="11001000"]').first().getAttribute('value');
    await page.locator('#billing_city').selectOption(city);
    await page.waitForFunction(()=>!window.jQuery.active &&
      document.querySelector('#review-summary__total')?.innerText.replace(/\D/g,'') === '129900');
    step = 'payment';
    await page.locator('#place_order:enabled').waitFor();
    if (await page.locator('#place_order').count() !== 1 ||
        !await page.locator('input[name="payment_method"][value="wompi"]:checked').count()) return step;
    return null;
  } catch {
    return step;
  } finally {
    await browser.close();
  }
}

function record(mode, statePath, failure) {
  if (!['public','local'].includes(mode)) throw Error('Choose public or local');
  if (!statePath || !path.isAbsolute(statePath)) throw Error('Pass an absolute state path outside the public web root');
  const previous = fs.existsSync(statePath) ? JSON.parse(fs.readFileSync(statePath,'utf8')) : {};
  if (previous.mode && previous.mode !== mode) throw Error('Use separate state files per environment');
  const state = {mode,time:new Date().toISOString(),failure,...transition(previous,failure)};
  const tmp = statePath+'.'+process.pid+'.tmp';
  fs.writeFileSync(tmp,JSON.stringify(state)+'\n',{flag:'wx',mode:0o600});
  fs.renameSync(tmp,statePath);
  if (state.signal) fs.appendFileSync(statePath+'.events.ndjson',JSON.stringify({
    mode,time:state.time,signal:state.signal,stage:state.incident || previous.incident
  })+'\n',{mode:0o600});
  return state;
}

async function main() {
  const [, , mode, statePath] = process.argv;
  if (!['public','local'].includes(mode) || !statePath || !path.isAbsolute(statePath)) throw Error('Invalid arguments');
  const state = record(mode,statePath,await probe(mode === 'local'));
  console.log(JSON.stringify(state));
  if (state.incident) process.exitCode = 2;
}
if (require.main === module) main().catch(()=>{console.error('Storefront probe unavailable. Check mode, runner and state path.');process.exitCode=1;});
module.exports = {permitted, transition, probe, record};
