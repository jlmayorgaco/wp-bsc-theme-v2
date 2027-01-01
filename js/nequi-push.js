jQuery(function ($) {
  const checkout = document.querySelector('form.checkout');
  if (!checkout?.requestSubmit || !window.wc_checkout_params || !window.bscWatchNequi) return;

  const billingPhone = () => number(checkout.elements.billing_phone?.value);
  const find = selector => root.querySelector(selector);
  const amount = () => checkout.querySelector('.bsc-checkout-total strong')?.textContent.trim() || '';
  let root;
  let request;
  let ticket;
  let phone;
  let receipt;

  function number(value) {
    const local = String(value || '').trim().replace(/[\s().-]/g, '').replace(/^\+?57(?=3\d{9}$)/, '');
    return /^3\d{9}$/.test(local) ? local : '';
  }

  function masked() {
    return phone ? '3•••' + phone.slice(-2) : '';
  }

  function error(text = '') {
    const alert = find('[role=alert]');
    alert.textContent = text;
    alert.hidden = !text;
  }

  function display(state, label, subtitle = '', message = '') {
    const pay = find('[data-nequi-open]');
    const review = state === 'confirm';
    const busy = ['loading', 'sending', 'checking', 'pending', 'offline'].includes(state);
    root.dataset.state = state;
    find('#bsc-nequi-details').hidden = !review;
    find('[data-close]').hidden = !review && state !== 'loading';
    find('[data-label]').textContent = label;
    find('[data-sub]').textContent = subtitle;
    find('[data-sub]').hidden = !subtitle;
    pay.disabled = busy || Boolean(receipt);
    pay.setAttribute('aria-expanded', String(review));
    pay.setAttribute('aria-busy', String(busy));
    const status = find('[data-message]');
    if (status.textContent !== message) status.textContent = message;
  }

  function reset() {
    request?.abort();
    request = null;
    ticket = '';
    phone = billingPhone();
    find('#bsc-nequi-mobile').value = '';
    find('[data-terms]').checked = find('[data-privacy]').checked = false;
    error();
    display('idle', 'Pagar con Nequi', phone ? 'Desde el ' + masked() : '');
  }

  function sync() {
    if (receipt) return;
    const current = checkout.querySelector('#bsc-nequi');
    const selected = checkout.querySelector('[name="payment_method"]:checked, input[type=hidden][name="payment_method"]');
    const enabled = Boolean(current && selected?.value === 'wompi' && checkout.querySelector('#place_order'));
    checkout.querySelector('#payment')?.classList.toggle('bsc-nequi-ready', enabled);
    if (current !== root) {
      request?.abort();
      request = null;
      root = current;
      if (root) reset();
    }
    if (!root) return;
    root.hidden = !enabled;
    if (!enabled || root.dataset.state === 'idle') reset();
  }

  function edit() {
    find('[data-masked]').hidden = true;
    find('[data-edit]').hidden = false;
    find('#bsc-nequi-mobile').focus();
  }

  async function prepare() {
    const controller = new AbortController();
    request = controller;
    error();
    display('loading', 'Preparando Nequi…');
    const timer = setTimeout(() => controller.abort(), 12000);
    try {
      const response = await fetch(root.dataset.endpoint, {
        method: 'POST', credentials: 'same-origin', cache: 'no-store', signal: controller.signal,
        body: new URLSearchParams({
          nonce: checkout.querySelector('[name="woocommerce-process-checkout-nonce"]').value,
          cents: root.dataset.cents,
        }),
      });
      if (request !== controller || !root.isConnected) return;
      if (response.status === 409) {
        reset();
        error('El total cambió. Revisa el nuevo valor antes de pagar.');
        $(document.body).trigger('update_checkout');
        return;
      }
      const result = await response.json();
      if (request !== controller || !root.isConnected) return;
      if (!result.success || !result.data?.ticket) throw new Error();
      const links = result.data.links;
      find('[data-terms]').closest('label').querySelector('a').href = links.acceptance_token;
      find('[data-privacy]').closest('label').querySelector('a').href = links.accept_personal_auth;
      ticket = result.data.ticket;
      phone = billingPhone();
      find('[data-masked] strong').textContent = phone ? '+57 ' + masked() : '';
      find('[data-masked]').hidden = !phone;
      find('[data-edit]').hidden = Boolean(phone);
      display('confirm', 'Confirmar pago', amount());
      if (phone) find('[data-terms]').focus({ preventScroll: true });
      else edit();
      root.scrollIntoView({ block: 'nearest' });
    } catch {
      if (request !== controller || !root.isConnected) return;
      reset();
      error('No pudimos preparar Nequi. Vuelve a intentarlo o continúa con Wompi.');
    } finally {
      clearTimeout(timer);
      if (request === controller) request = null;
    }
  }

  function confirm() {
    const primary = checkout.querySelector('#place_order');
    if (!ticket || !primary || primary.disabled) return;
    const mobile = find('#bsc-nequi-mobile');
    const chosen = find('[data-edit]').hidden ? phone : number(mobile.value);
    if (!chosen) {
      error('Escribe un celular de 10 dígitos que empiece por 3.');
      edit();
      return;
    }
    const missing = find('[data-consent] input:not(:checked)');
    if (missing) {
      error('Para continuar, marca las dos autorizaciones de Wompi.');
      missing.focus();
      return;
    }
    error();
    const data = { ticket, phone: chosen, terms: '1', privacy: '1' };
    // Woo serializes synchronously. Keep the phone and ticket out of address
    // refreshes and any subsequent click on the standard Wompi button.
    const fields = Object.entries(data).map(([key, value]) => {
      const input = document.createElement('input');
      input.type = 'hidden';
      input.name = 'bsc_nequi[' + key + ']';
      input.value = value;
      checkout.appendChild(input);
      return input;
    });
    try {
      checkout.requestSubmit(primary);
    } finally {
      fields.forEach(field => field.remove());
    }
    // The theme can reject invalid billing or shipping fields before Woo runs.
    if (!checkout.classList.contains('processing')) return;
    phone = chosen;
    ticket = '';
    mobile.value = '';
    checkout.classList.add('bsc-nequi-sending');
    display('sending', 'Enviando solicitud…', 'Al ' + masked());
  }

  function status({ state, retry }) {
    if (state === 'approved') {
      location.replace(receipt);
      return;
    }
    if (root.dataset.state === state) return;
    if (state === 'pending') {
      display(state, 'Confirma desde tu celular', 'Nequi · ' + masked(),
        'Abre Nequi y aprueba la solicitud. Al volver, verás el resultado aquí.');
    } else if (state === 'checking' || state === 'offline') {
      display(state, 'Verificando el pago…', '', state === 'offline'
        ? 'Revisa tu conexión. Volveremos a consultar sin repetir el pago.'
        : 'Si recibiste la solicitud, apruébala en Nequi. No repitas el pago.');
    } else if (state === 'failed') {
      display(state, 'Pago no aprobado', '', 'Si no hubo débito, puedes reintentar con el mismo pedido.');
    } else {
      display(state, 'Pago por verificar', '', 'Consulta el estado de tu pedido antes de volver a pagar.');
    }
    const link = find('[data-receipt]');
    const canRetry = state === 'failed' && retry && new URL(retry, location.href).origin === location.origin;
    link.textContent = canRetry ? 'Volver a pagar este pedido' : 'Consultar estado del pedido';
    link.href = canRetry ? retry : receipt;
    link.hidden = state === 'pending';
  }

  $(checkout).on('checkout_place_order_success', function (event, result) {
    const config = result?.bsc_nequi;
    if (!config || config.state === 'approved' || !root?.isConnected || !result.redirect) return;
    const url = new URL(result.redirect, location.href);
    if (url.origin !== location.origin) return;
    // Classic WooCommerce always follows result.redirect after this event.
    // Use a same-document anchor until the server verifies payment. A reload
    // recovers the private receipt from Woo's session without exposing its key.
    const wait = new URL(location.pathname, location.origin);
    wait.searchParams.set('bsc_nequi_wait', config.order);
    wait.hash = 'bsc-nequi';
    history.replaceState(history.state, '', wait);
    receipt = url.href;
    $(checkout).unblock();
    checkout.classList.remove('bsc-nequi-sending');
    checkout.classList.add('bsc-nequi-waiting');
    const heading = checkout.querySelector('#payment .bsc-checkout-step');
    if (heading) heading.textContent = 'Pedido #' + config.number;
    for (let node = root; node !== checkout; node = node.parentElement) {
      for (const sibling of node.parentElement.children) {
        if (sibling !== node && sibling !== heading && !sibling.matches('.bsc-checkout-total')) sibling.inert = true;
      }
    }
    status(config);
    if (['pending', 'checking'].includes(config.state)) window.bscWatchNequi(config, status);
    result.redirect = '#bsc-nequi';
  });

  $(checkout).on('click', '[data-nequi-open]', function () {
    if (receipt || checkout.matches('.processing, .bsc-review-failed') || checkout.querySelector('#payment .blockOverlay')) return;
    if (root.dataset.state === 'idle') prepare();
    else if (root.dataset.state === 'confirm') confirm();
  }).on('click', '#bsc-nequi [data-change]', edit)
    .on('click', '#bsc-nequi [data-close]', () => {
      reset();
      find('[data-nequi-open]').focus();
    })
    .on('input change', '[name=billing_phone]', () => {
      if (root && !receipt && !checkout.classList.contains('processing') && billingPhone() !== phone) reset();
    })
    .on('input change', '#bsc-nequi input', () => error())
    .on('keydown', '#bsc-nequi input', event => {
      if (event.key === 'Enter') event.preventDefault();
    });

  $(document.body).on('updated_checkout payment_method_selected', sync)
    .on('checkout_error', () => {
      checkout.classList.remove('bsc-nequi-sending');
      if (!receipt && root?.dataset.state === 'sending') reset();
      sync();
    });
  sync();
});
