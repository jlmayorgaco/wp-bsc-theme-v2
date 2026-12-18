(function () {
  'use strict';

  const config = window.bsc_analytics || {};
  const metaAllowed = () => config.meta_tracking === '1' &&
    document.cookie.split(';').some(entry => entry.trim() === 'bsc_meta_consent=granted');

  function track(name, data, ga = true, meta = true) {
    // The shared dispatcher checks current GA4 consent on every event.
    if (ga && typeof window.bscPushEcommerceEvent === 'function') window.bscPushEcommerceEvent(name, data);
    if (!meta || !metaAllowed() || typeof window.fbq !== 'function') return;
    try {
      if (name === 'generate_lead') window.fbq('track', 'Lead', data);
      if (name === 'workshop_select_slot') window.fbq('trackCustom', 'WorkshopSlotSelected', data);
      // Meta for WooCommerce already handles cart and purchase events.
    } catch (_) { /* Independent of booking. */ }
  }

  document.querySelectorAll('.bsc-workshops__booking--open').forEach(form => {
    const id = form.elements.workshop.value;
    let lastSlot = '';
    const select = input => {
      if (!input || input.disabled || lastSlot === input.value) return;
      lastSlot = input.value;
      track('workshop_select_slot', { workshop_id: id, slot_id: input.value });
    };
    form.addEventListener('click', event => {
      if (event.target.matches('input[name="slot"]')) select(event.target);
    });
    form.addEventListener('change', event => {
      if (event.target.matches('input[name="slot"]')) select(event.target);
    });
    // A customer may accept the preselected time without changing it.
    form.addEventListener('submit', () => select(form.querySelector('input[name="slot"]:checked')));
  });

  const node = document.getElementById('bsc-workshop-receipt');
  if (!node) return;
  const receipt = JSON.parse(node.textContent);
  node.remove();
  track(receipt.event, receipt.data, receipt.ga, receipt.meta);
}());
