/**
 * «Complétalo con»: medición y actualización de la bolsa.
 * La adición y el retiro los hace js/cart.js con el mismo botón de las tarjetas.
 * Los eventos de GA4 pasan por analytics.js, que respeta el consentimiento.
 */
(function ($) {
  'use strict';

  var BLOCK = '[data-bsc-complements]';

  function readList(block) {
    var node = document.getElementById('bsc-ga4-complements-' + block.getAttribute('data-bsc-complements'));
    if (!node) return null;
    try { return JSON.parse(node.textContent); } catch (_error) { return null; }
  }

  function push(name, data, key) {
    if (typeof window.bscPushEcommerceEvent === 'function') window.bscPushEcommerceEvent(name, data, key);
  }

  // Una impresión por carga, cuando el bloque entra en pantalla.
  function observeBlocks() {
    var blocks = document.querySelectorAll(BLOCK);
    if (!blocks.length || !('IntersectionObserver' in window)) return;
    var observer = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (!entry.isIntersecting) return;
        observer.unobserve(entry.target);
        var list = readList(entry.target);
        if (list && list.items && list.items.length) {
          push('view_item_list', list, 'bsc_ga4_complements_' + entry.target.getAttribute('data-bsc-complements') + '_' + window.location.pathname);
        }
      });
    }, { threshold: 0.4 });
    blocks.forEach(function (block) { observer.observe(block); });
  }

  document.addEventListener('click', function (event) {
    var link = event.target.closest && event.target.closest('a[data-bsc-complement]');
    if (!link) return;
    var block = link.closest(BLOCK);
    var list = block && readList(block);
    var item = list && list.items.find(function (entry) { return String(entry.item_id) === link.getAttribute('data-bsc-complement'); });
    if (item) push('select_item', Object.assign({}, list, { items: [item] }));
  });

  var refreshing = null;
  var refreshingCart = false;
  function refresh(withCart) {
    if (!window.bsc_ajax || !$(BLOCK).length) return;
    if (refreshing && refreshingCart && !withCart) return;
    if (refreshing) refreshing.abort();
    refreshingCart = !!withCart;
    refreshing = $.ajax({
      url: window.bsc_ajax.ajax_url,
      method: 'POST',
      timeout: 15000,
      data: { action: 'bsc_complementary_bag', nonce: window.bsc_ajax.nonce, with_cart: withCart ? 1 : 0 }
    }).done(function (response) {
      var data = response && response.success ? response.data : null;
      if (!data) return;
      $('[data-bsc-complements-shipping]').text(data.shipping || '');
      if (withCart && data.cart_html) {
        var $current = $('section.bsc__checkout-cart').first();
        if ($current.length) $current.replaceWith(data.cart_html);
      }
    }).always(function () { refreshing = null; });
  }

  $(document.body).on('added_to_cart', function (_event, _fragments, _hash, $button) {
    if (!$button || !$button.closest(BLOCK).length) return;
    refresh($button.closest(BLOCK).attr('data-bsc-complements') === 'bag');
  });

  // Cualquier cambio de cantidad o retiro actualiza el mensaje de envío gratis.
  $(document.body).on('bsc_cart_change', function () { refresh(false); });

  observeBlocks();
}(window.jQuery));
