/**
 * «Complétalo con»: medición y actualización de la bolsa.
 * La adición y la cantidad las hace js/cart.js con el mismo botón de las tarjetas.
 * «Quitar» retira de una vez la línea añadida desde el bloque (deshacer).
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

  function isBag($el) {
    return $el.closest(BLOCK).attr('data-bsc-complements') === 'bag';
  }

  // «Quitar» solo existe mientras la línea que añadió este botón sigue en la bolsa.
  function syncUndo() {
    $(BLOCK).find('[data-bsc-complement-undo]').each(function () {
      var $add = $(this).siblings('.bsc__button-add-to-cart');
      this.hidden = !$add.hasClass('bsc__button-add-to-cart--hidden') || !$add.data('bscCartItemKey');
    });
  }

  function restoreAdd($undo) {
    var $add = $undo.siblings('.bsc__button-add-to-cart');
    $undo.siblings('.bsc__quantity-controls').remove();
    $add.removeClass('bsc__button-add-to-cart--hidden added')
      .removeData('bscCartItemKey bscCartItemQuantity bscCartVariantKey');
    $undo.prop('hidden', true);
    $add.trigger('focus');
  }

  $(document).on('click', BLOCK + ' [data-bsc-complement-undo]', function () {
    var $undo = $(this);
    var key = $undo.siblings('.bsc__button-add-to-cart').data('bscCartItemKey');
    var cart = window.bscCart;
    if (!key || !cart || $undo.prop('disabled')) return;
    $undo.prop('disabled', true);
    cart.post({ action: 'bsc_remove_cart_item', cart_item_key: key }).done(function (res) {
      var data = res && res.data ? res.data : {};
      if (!res || res.success === false || (!data.removed && !res.fragments)) return;
      var count = data.cart_count !== undefined ? data.cart_count : res.cart_count;
      restoreAdd($undo);
      cart.syncCount(count);
      $(document.body).trigger('bsc_cart_change', ['remove_from_cart', res.bsc_event_item || data.bsc_event_item, 'remove']);
      if (Number(count) === 0 && isBag($undo)) { window.location.reload(); return; }
      cart.refreshFragments();
      cart.refreshTotals();
      if (isBag($undo)) refresh(true);
    }).always(function () { $undo.prop('disabled', false); });
  });

  $(document.body).on('added_to_cart', function (_event, _fragments, _hash, $button) {
    if (!$button || !$button.closest(BLOCK).length) return;
    // cart.js muestra los controles de cantidad en su propio manejador de este evento.
    window.setTimeout(syncUndo, 0);
    refresh(isBag($button));
  });

  // Cualquier cambio de cantidad o retiro actualiza el mensaje de envío gratis.
  $(document.body).on('bsc_cart_change', function () {
    // cart.js retira los controles al bajar a 0; el «Quitar» se va con ellos.
    window.setTimeout(syncUndo, 0);
    refresh(false);
  });

  observeBlocks();
}(window.jQuery));
