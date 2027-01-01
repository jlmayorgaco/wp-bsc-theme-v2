/**
 * WEB-11: shipping quote by department on the product page.
 *
 * Every new request or destination removes the previous answer first, so a
 * stale amount or date is never left next to a different department. A failed
 * request shows a message and keeps the button available for a retry.
 */
(function () {
  'use strict';

  const config = window.bsc_ajax || {};

  function setup(form) {
    const select = form.querySelector('select[name="bsc_quote_state"]');
    const button = form.querySelector('.bsc-shipping-quote__submit');
    const result = form.querySelector('.bsc-shipping-quote__result');
    if (!select || !button || !result || !config.ajax_url) return;
    let active = 0;

    function clear() {
      result.replaceChildren();
      result.hidden = true;
      result.classList.remove('is-error');
    }

    function show(lines, failed) {
      result.replaceChildren(...lines.map(text => {
        const line = document.createElement('p');
        line.textContent = String(text);
        return line;
      }));
      result.classList.toggle('is-error', failed);
      result.hidden = false;
    }

    function fail(message) {
      show([message || 'No pudimos calcular el envío. Revisa tu conexión e intenta de nuevo.'], true);
      button.textContent = 'Reintentar';
    }

    select.addEventListener('change', () => {
      active += 1;
      clear();
      form.removeAttribute('aria-busy');
      button.disabled = false;
      button.textContent = 'Calcular';
    });

    form.addEventListener('submit', async event => {
      event.preventDefault();
      clear();
      if (!select.value) {
        fail('Elige tu departamento para calcular el envío.');
        select.focus();
        return;
      }
      const request = ++active;
      const body = new FormData(form);
      body.set('action', 'bsc_shipping_quote');
      body.set('nonce', config.nonce || '');
      button.disabled = true;
      form.setAttribute('aria-busy', 'true');
      try {
        const response = await fetch(config.ajax_url, { method: 'POST', body, credentials: 'same-origin' });
        const json = await response.json().catch(() => null);
        if (request !== active) return;
        if (!response.ok || !json || !json.success || !Array.isArray(json.data?.lines)) {
          fail(json?.data?.message);
          return;
        }
        show(json.data.lines, false);
        button.textContent = 'Calcular';
      } catch (_error) {
        if (request === active) fail();
      } finally {
        if (request === active) {
          button.disabled = false;
          form.removeAttribute('aria-busy');
        }
      }
    });
  }

  document.querySelectorAll('[data-bsc-shipping-quote]').forEach(setup);
})();
