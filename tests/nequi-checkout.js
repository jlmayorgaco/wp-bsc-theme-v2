// node --test tests/nequi-checkout.js in a local WordPress checkout. No network requests.
const { test } = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');
const fs = require('node:fs');
const { execFileSync } = require('node:child_process');
const { chromium, webkit } = require('@playwright/test');

const theme = path.resolve(__dirname, '..');
const jquery = path.resolve(theme, '../../../wp-includes/js/jquery/jquery.min.js');
const controls = () => execFileSync(process.env.PW_PHP_BIN || 'php', ['-n', '-r', [
  'define("ABSPATH", __DIR__);',
  'class WC_AJAX { static function get_endpoint($action) { return "https://test.invalid/" . $action; } }',
  'function esc_url($url) {return $url;}',
  '$cents = 2000000; require "components/checkout/views/nequi-inline.php";',
].join(' ')], { cwd: theme, encoding: 'utf8' });

for (const engine of [chromium, webkit]) {
  test(engine.name() + ' confirms Nequi only on explicit submit, leaving Wompi intact', {
    skip: !fs.existsSync(jquery) && 'Requires a local WordPress checkout',
  }, async () => {
    const browser = await engine.launch();
    try {
      const page = await browser.newPage({ viewport: { width: 320, height: 710 }, hasTouch: true, isMobile: true });
      page.setDefaultTimeout(5000);
      await page.route('**/*', route => route.abort());
      const html = '<meta name="viewport" content="width=device-width,initial-scale=1">' +
        '<form class="checkout"><input name="billing_phone" value="+57 300 123 4821">' +
        '<input type="hidden" name="woocommerce-process-checkout-nonce" value="test">' +
        '<div id="payment"><h2 class="bsc-checkout-step">Pago</h2><input type="radio" name="payment_method" value="wompi" checked>' +
        '<p class="bsc-checkout-total"><strong>$ 20.000</strong></p>' +
        '<button id="place_order">Wompi</button>' + controls() + '</div></form>';
      await page.route('https://test.invalid/checkout/', route => route.fulfill({ contentType: 'text/html', body: html }));
      await page.route('https://test.invalid/receipt/', route => route.fulfill({ contentType: 'text/html', body: 'Paid' }));
      await page.goto('https://test.invalid/checkout/');
      await page.addStyleTag({ path: path.join(theme, 'nequi-push.css') });
      await page.addScriptTag({ path: jquery });
      await page.evaluate(() => {
        window.wc_checkout_params = {};
        window.posts = [];
        window.lookups = [];
        window.jQuery.fn.unblock = function () { return this; };
        window.fetch = async (url, args) => {
          window.lookups.push([url, args.body.toString()]);
          if (url === '/status') {
            if (window.statusData === 'offline') throw new Error('offline');
            return { status: 200, json: async () => ({ success: true, data: window.statusData }) };
          }
          if (window.lookups.length === 1) return { status: 503, json: async () => ({ success: false }) };
          const links = { acceptance_token: 'https://wompi.com/terms', accept_personal_auth: 'https://wompi.com/privacy' };
          return { status: 200, json: async () => ({ success: true, data: { ticket: 'demo', links } }) };
        };
        window.jQuery('form.checkout').on('submit', function (e) {
          e.preventDefault();
          window.posts.push(Object.fromEntries(new FormData(this)));
          this.classList.add('processing');
        });
      });
      await page.addScriptTag({ path: path.join(theme, 'js/nequi-status.js') });
      await page.addScriptTag({ path: path.join(theme, 'js/nequi-push.js') });
      const pay = page.locator('[data-nequi-open]');
      const root = page.locator('#bsc-nequi');
      const state = value => page.locator('#bsc-nequi[data-state="' + value + '"]').waitFor();
      const posts = () => page.evaluate(() => window.posts);
      await pay.waitFor();
      assert.equal(await page.locator('dialog').count(), 0);
      assert.match(await pay.innerText(), /Desde el 3•••21/);
      await page.locator('[name=billing_phone]').fill('3001234529');
      assert.match(await pay.innerText(), /Desde el 3•••29/);
      await pay.click();
      await page.locator('#bsc-nequi [role=alert]').waitFor();
      assert.ok(await pay.isEnabled());
      await pay.click();
      await state('confirm');
      assert.equal(await page.locator('[data-masked] strong').textContent(), '+57 3•••29');
      assert.match(await pay.innerText(), /Confirmar pago/);
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
      await pay.click();
      assert.equal((await posts()).length, 0);
      await page.locator('[data-change]').click();
      assert.ok(await page.locator('[data-masked]').isHidden());
      await page.locator('#bsc-nequi-mobile').fill('6011234567');
      await page.locator('#bsc-nequi-mobile').press('Enter');
      await page.locator('[data-terms]').check();
      await page.locator('[data-privacy]').check();
      await pay.click();
      assert.equal((await posts()).length, 0);
      await page.locator('#bsc-nequi-mobile').fill('3991111111');
      await pay.click();
      const [sent] = await posts();
      assert.equal(sent.billing_phone, '3001234529');
      assert.equal(sent['bsc_nequi[phone]'], '3991111111');
      assert.equal(sent['bsc_nequi[terms]'], '1');
      assert.equal(sent['bsc_nequi[privacy]'], '1');
      assert.equal(sent.payment_method, 'wompi');
      assert.ok(!(await page.evaluate(() => JSON.stringify(window.lookups))).includes('3001234529'));
      await state('sending');
      assert.ok(await pay.isDisabled());
      const reset = () => page.evaluate(() => {
        window.jQuery('form').removeClass('processing');
        window.jQuery(document.body).trigger('checkout_error');
      });
      await reset();
      await pay.click();
      await state('confirm');
      assert.ok(!await page.locator('[data-terms]').isChecked());
      await page.locator('[data-terms]').check();
      await page.evaluate(() => {
        const el = document.getElementById('payment');
        el.replaceWith(el.cloneNode(true));
        window.jQuery(document.body).trigger('updated_checkout');
      });
      assert.ok(await root.isVisible());
      await state('idle');
      assert.ok(!await page.locator('[data-terms]').isChecked());
      await pay.click();
      await page.locator('#bsc-nequi [data-close]').last().click();
      await page.locator('#place_order').click();
      const all = await posts();
      assert.equal(all.length, 2);
      assert.ok(!JSON.stringify(all[1]).includes('bsc_nequi'));
      await reset();
      await pay.click();
      await page.locator('[data-terms]').check();
      await page.locator('[data-privacy]').check();
      await pay.click();
      await state('sending');
      await page.evaluate(() => {
        window.statusData = { state: 'pending' };
        const result = { result: 'success', redirect: '/receipt/', bsc_nequi: {
          endpoint: '/status', order: 42, number: 'A42', nonce: 'demo', state: 'pending',
        } };
        window.jQuery('form').triggerHandler('checkout_place_order_success', [result]);
        window.location = result.redirect;
      });
      await state('pending');
      assert.match(page.url(), /checkout\/\?bsc_nequi_wait=42#bsc-nequi$/);
      assert.equal(await page.locator('.bsc-checkout-step').textContent(), 'Pedido #A42');
      assert.ok(await page.locator('#place_order').isHidden());
      assert.ok(await pay.isDisabled());
      assert.equal(await pay.getAttribute('aria-busy'), 'true');
      assert.match(await pay.innerText(), /Confirma desde tu celular/);
      const simulateReturn = data => page.evaluate(value => {
        window.statusData = value;
        document.dispatchEvent(new Event('visibilitychange'));
      }, data);
      await simulateReturn('offline');
      await state('offline');
      await simulateReturn({ state: 'pending' });
      await state('pending');
      assert.equal((await posts()).length, 3);
      assert.ok(await page.evaluate(() => window.lookups.filter(([url]) => url === '/status')
        .every(([, body]) => body === 'order=42&nonce=demo')));
      if (engine === chromium) {
        await simulateReturn({ state: 'approved' });
        await page.waitForURL('https://test.invalid/receipt/');
      } else {
        await simulateReturn({ state: 'failed', retry: '/order-pay/42/' });
        await state('failed');
        assert.equal(await page.locator('[data-receipt]').getAttribute('href'), '/order-pay/42/');
        assert.ok(await page.locator('[data-consent]').isHidden());
        assert.ok(page.url().includes('bsc_nequi_wait'));
      }
    } finally {
      await browser.close();
    }
  });
}
