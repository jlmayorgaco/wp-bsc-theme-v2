const { test, expect } = require('@playwright/test');

test.beforeEach(async ({page,baseURL})=>{
  test.skip(new URL(baseURL).hostname !== 'bsc.local','Only run on an isolated local catalog.');
  await page.context().addCookies(['analytics','meta'].map(key=>({
    name:'bsc_'+key+'_consent',url:baseURL,value:'denied',
  })));
  await page.route('**/*',route=>{
    const req=route.request(), url=new URL(req.url());
    const action=url.searchParams.get('wc-ajax') || new URLSearchParams(req.postData() || '').get('action');
    if (url.hostname !== 'bsc.local' || /order-pay|order-received|checkout/.test(url.pathname)) return route.abort();
    if (req.method() !== 'GET' && !['bsc_add_to_cart','bsc_get_cart_quantities','get_refreshed_fragments'].includes(action)) return route.abort();
    return route.continue();
  });
});

test('@webkit anonymous rewards require login and preserve only the internal return path',async ({page})=>{
  const response=await page.goto('/mi-cuenta/bubble-points/');
  expect(response.headers()['cache-control']).toContain('no-store');
  await expect(page.locator('#points-sign-in')).toBeVisible();
  await expect(page.locator('#bubble-points-balance,.profile-points__coupons')).toHaveCount(0);
  const points=page.url();
  await page.locator('main a[href*="/login/"]').first().click();
  await expect(page.locator('#loginform [name="redirect_to"]')).toHaveValue(points);
  await expect(page.locator('main a[href*="/register/"][href*="bubble-points"]')).toHaveCount(1);
  for (const target of ['https://example.invalid/mi-cuenta/bubble-points/',new URL('/unknown/',points).href]) {
    await page.goto('/login/?redirect_to='+encodeURIComponent(target));
    await expect(page.locator('#loginform [name="redirect_to"]')).toHaveValue(new URL('/mi-cuenta/',points).href);
  }
});

test('@webkit stock listing keeps the family across pages and supports the existing bag',async ({page})=>{
  await page.goto('/mi-cuenta/bubble-points/');
  await page.locator('footer a[href*="filter_disponibles=todos"]').click();
  const cards=page.locator('#bscProductsContainer .card__images');
  await expect(cards.first()).toBeVisible();
  await expect(page.locator('meta[name=robots]')).toHaveAttribute('content',/noindex/);
  await page.locator('main a[href*="filter_disponibles=group-skin-care"]').click();
  await expect(page.locator('main nav [aria-current=page]').first()).toHaveText('Skin Care');
  await expect(cards.first()).toBeVisible();
  const ids=()=>cards.evaluateAll(links=>links.map(a=>a.pathname));
  const first=await ids();
  expect(first.length).toBeGreaterThan(0);
  const next=page.locator('main nav .next');
  if (await next.count()) {
    await next.click();
    await page.waitForURL(url=>url.searchParams.get('pagina_stock') === '2',{waitUntil:'domcontentloaded'});
    expect(new URL(page.url()).searchParams.get('filter_disponibles')).toBe('group-skin-care');
    await expect(cards.first()).toBeVisible();
    const second=await ids();
    expect(second.length).toBeGreaterThan(0);
    expect(second.some(link=>first.includes(link))).toBe(false);
  }
  await page.locator('main .bsc__button-add-to-cart:visible:enabled').first().click();
  await expect(page.locator('.footer__cart-count')).toHaveText('1');
  const original=page.url();
  await page.locator('main a[href*="filter_disponibles=todos"]').first().click();
  await page.waitForURL(url=>url.searchParams.get('filter_disponibles')==='todos');
  await expect(page.locator('.footer__cart-count')).toHaveText('1');
  await page.goBack({waitUntil:'domcontentloaded'});
  await expect(page).toHaveURL(original);
  await expect(page.locator('main nav [aria-current=page]').first()).toHaveText('Skin Care');
  await expect(page.locator('.footer__cart-count')).toHaveText('1');
});
