/**
 * BSC Custom WooCommerce Cart Handler
 * Organized using SOLID, DRY, and KISS principles
 */


// Keep the cached page identical for every visitor. Only this explicit campaign
// opts into the compact mobile layout. No tracking or persistent state here.
(() => {
  const query = new URLSearchParams(window.location.search);
  const campaign = { utm_source: 'instagram', utm_medium: 'social', utm_campaign: 'bsc_ficha', utm_content: 'compacta' };
  if (Object.entries(campaign).every(([key, value]) => query.getAll(key).length === 1 && query.get(key) === value)) {
    document.documentElement.classList.add('bsc-instagram-product');
  }
})();

jQuery(function ($) {
  const share = document.querySelector('button[data-bsc-share]');
  if (share && (navigator.share || navigator.clipboard?.writeText)) {
    share.hidden = false;
    share.addEventListener('click', async () => {
      const info = share.closest('.bsc__product-info');
      const message = info.querySelector('.bsc-share-result');
      const key = info.querySelector('[data-bsc-selected-variant-key]')?.value || '';
      const url = new URL(share.dataset.bscShare, location.origin);
      if (url.origin !== location.origin) return;
      // Start at the server-provided permalink. Never forward campaign, preview or recovery parameters.
      if (/^[a-f0-9]{16}$/.test(key)) url.searchParams.set('bsc_option', key);
      message.textContent = '';
      try {
        if (navigator.share) {
          await navigator.share({ title: info.querySelector('h1').textContent.trim(), url: url.href });
        } else {
          await navigator.clipboard.writeText(url.href);
          message.textContent = 'Enlace copiado.';
        }
      } catch (error) {
        if (error.name !== 'AbortError') message.textContent = 'Copia este enlace para compartirlo: ' + url.href;
      }
    });
  }

  // Handle both cached failures before DOM ready and later lazy-loaded cards.
  function replaceBrokenCardImage(image) {
    if (!image.matches?.('img.card__image') || image.dataset.fallback || !window.bsc_ajax?.theme_uri) return;
    image.dataset.fallback = 'true';
    image.removeAttribute('srcset');
    image.removeAttribute('sizes');
    image.src = window.bsc_ajax.theme_uri + '/images/bsc_logo_header_mobile.png';
  }
  document.addEventListener('error', event => replaceBrokenCardImage(event.target), true);
  document.querySelectorAll('img.card__image').forEach(image => {
    if (image.complete && !image.naturalWidth && image.currentSrc) replaceBrokenCardImage(image);
  });

  // Workshop seats: "Ir a pagar" stays disabled until the terms checkbox is ticked.
  const syncWorkshopTerms = () => {
    const $terms = $('[data-workshop-terms]');
    if ($terms.length) {
      $('[data-workshop-terms-button]').prop('disabled', !$terms.is(':checked'));
    }
  };
  $(document).on('change', '[data-workshop-terms]', syncWorkshopTerms);
  syncWorkshopTerms();

  /**
   * Constants for DOM selectors
   */
  const SELECTORS = {
    addToCart: '.bsc__button-add-to-cart',
    quantityControls: '.bsc__quantity-controls',
    quantityValue: '.bsc__qty-value',
    plusBtn: '.bsc__qty-plus',
    minusBtn: '.bsc__qty-minus',
    deleteBtn: '.delete-btn',
    footerCount: '.footer__cart-count',
    footerCart: '.footer__shopping-cart',
    checkoutItem: '.checkout-cart__item',
  };
  const variantCartItems = new Map();

  function variantCartStateKey(productId, variantKey) {
    return `${productId || ''}:${variantKey || ''}`;
  }

  function rememberVariantCartItem(item) {
    const productId = item?.product_id;
    const variantKey = item?.variant_key || '';
    const quantity = parseInt(item?.quantity, 10);
    const stockTotal = parseInt(item?.stock_total, 10);

    if (!productId || !variantKey || Number.isNaN(quantity)) return;

    const stateKey = variantCartStateKey(productId, variantKey);
    if (quantity > 0) {
      variantCartItems.set(stateKey, {
        key: item.key || '',
        product_id: productId,
        variant_key: variantKey,
        quantity,
        stock_total: Number.isNaN(stockTotal) ? null : Math.max(0, stockTotal),
      });
    } else {
      variantCartItems.delete(stateKey);
    }
  }

  function syncSimpleCartItem(item) {
    const productId = parseInt(item?.product_id, 10);
    const variantKey = String(item?.variant_key || '');
    const quantity = parseInt(item?.quantity, 10);
    const stockTotal = parseInt(item?.stock_total, 10);

    if (!productId || variantKey || Number.isNaN(quantity) || quantity < 1) return;

    $(`${SELECTORS.addToCart}[data-product_id="${productId}"]`).each(function () {
      const $button = $(this);
      if (getProductOptions($button).length) return;

      $button
        .data('bscCartItemKey', item.key || '')
        .data('bscCartVariantKey', '')
        .data('bscCartItemQuantity', quantity)
        .data('bscVariantStockTotal', Number.isNaN(stockTotal) ? null : Math.max(0, stockTotal));

      showQuantityControls($button);
    });
  }

  let cartVersion = 0;

  function applyCartItemSnapshot(items) {
    if (!Array.isArray(items)) return;
    variantCartItems.clear();

    // A restored page may still show controls for lines removed at checkout.
    const activeKeys = new Set(items.map(item => String(item.key)));
    $(SELECTORS.addToCart).each(function () {
      const $button = $(this);
      const $controls = $button.siblings(SELECTORS.quantityControls).first();
      if (!$controls.length || $controls.data('processing') || getProductOptions($button).length) return;
      if (activeKeys.has(String($controls.attr('data-item-key')))) return;
      $controls.remove();
      $button.removeClass('bsc__button-add-to-cart--hidden added')
        .removeData('bscCartItemKey bscCartItemQuantity bscCartVariantKey');
    });
    syncCartCount(items.reduce((sum, item) => sum + (Number(item.quantity) || 0), 0));
    items.forEach((item) => {
      rememberVariantCartItem(item);
      syncSimpleCartItem(item);
      const quantity = parseInt(item?.quantity, 10);
      const stockTotal = parseInt(item?.stock_total, 10);
      const variantKey = String(item?.variant_key || '');
      const $checkoutItem = $(`${SELECTORS.checkoutItem}[data-item-key="${item.key}"]`);
      const $checkoutControls = $checkoutItem.find('.bsc-checkout-cart--controls').first();

      $checkoutItem.find('label span').text(quantity);
      if ($checkoutControls.length) {
        $checkoutControls
          .attr('data-variant-key', variantKey)
          .attr('data-stock-total', Number.isNaN(stockTotal) ? '' : Math.max(0, stockTotal))
          .find(SELECTORS.quantityValue)
          .text(quantity);
        setControlBusy($checkoutControls, false);
      }
    });

    $('[data-bsc-product-options]').each(function () {
      syncVariantOptions($(this));
    });
  }

  function refreshCartItemSnapshot() {
    const version = cartVersion;
    return postCartAction({
      action: 'bsc_get_cart_quantities',
    }).done(function (response) {
      if (response?.success && version === cartVersion) {
        applyCartItemSnapshot(response.data);
      }
    });
  }

  function setControlBusy($control, isBusy) {
    $control.toggleClass('is-busy', isBusy);
    $control.find(SELECTORS.plusBtn + ', ' + SELECTORS.minusBtn + ', ' + SELECTORS.deleteBtn)
      .prop('disabled', isBusy);

    if (!isBusy) {
      const quantity = parseInt($control.find(SELECTORS.quantityValue).text(), 10);
      const stockTotal = parseInt($control.attr('data-stock-total'), 10);
      const reachedStockLimit = !Number.isNaN(quantity)
        && !Number.isNaN(stockTotal)
        && quantity >= stockTotal;

      $control.find(SELECTORS.plusBtn)
        .prop('disabled', reachedStockLimit)
        .attr('aria-label', reachedStockLimit ? 'Stock máximo alcanzado' : 'Aumentar cantidad')
        .attr('title', reachedStockLimit ? 'Stock máximo alcanzado' : '');
    }
  }

  function cartLabel(count) {
    return 'Ir a pagar con ' + count + (Number(count) === 1 ? ' producto' : ' productos');
  }

  function syncCartCount(count) {
    if (count === undefined || count === null) return;

    $(SELECTORS.footerCount).text(count);
    $(SELECTORS.footerCart).attr('aria-label', cartLabel(count))
      .toggleClass('has-items', Number(count) > 0);
  }

  function isCheckoutPage() {
    const currentPath = window.location.pathname.replace(/\/+$/, '');

    return $('form[name="checkout"], form.woocommerce-checkout, .bsc__page--checkout').length > 0
      || currentPath.endsWith('/checkout');
  }

  function redirectToEmptyCheckoutState() {
    if (!isCheckoutPage()) return false;

    const checkoutUrl = window.bsc_ajax?.checkout_url || '/checkout/';
    window.location.assign(checkoutUrl);

    return true;
  }

  // BSC-017: floating cart swing animation helper
  function triggerCartSwing() {
    const $cart = $(SELECTORS.footerCart);
    $cart.addClass('is-swinging')
      .one('animationend webkitAnimationEnd', function () { $(this).removeClass('is-swinging'); });
  }

  function isValidHexColor(color) {
    return /^#([0-9a-f]{3}|[0-9a-f]{6})$/i.test(color || '');
  }

  function applySwatchColor($swatch, color) {
    if (!isValidHexColor(color)) return;

    $swatch.css('background-color', color);
  }

  function getProductOptions($btn) {
    // Recommendation cards live on the same page, but never share the main item's options.
    return $btn.closest('.bsc__product-info').find('[data-bsc-product-options]').first();
  }

  function prefersReducedMotion() {
    return window.matchMedia?.('(prefers-reduced-motion: reduce)').matches === true;
  }

  function isMobileVariantFlow() {
    return window.matchMedia?.('(max-width: 768px), (pointer: coarse)').matches === true;
  }

  function formatCopPrice(price) {
    const numericPrice = Number(price);
    if (!Number.isFinite(numericPrice)) return '';

    return new Intl.NumberFormat('es-CO', {
      style: 'currency',
      currency: 'COP',
      minimumFractionDigits: 0,
      maximumFractionDigits: 0,
    }).format(numericPrice);
  }

  function getVariantMatrix($options) {
    if (!$options.length) return [];

    if ($options.data('bscVariantMatrix') === undefined) {
      let rows = [];
      const raw = $options.find('[data-bsc-product-variant-matrix]').first().html();

      if (raw) {
        try {
          rows = JSON.parse(raw);
        } catch (e) {
          rows = [];
        }
      }

      $options.data('bscVariantMatrix', Array.isArray(rows) ? rows : []);
    }

    return $options.data('bscVariantMatrix') || [];
  }

  function variantHasColors(matrix) {
    return matrix.some((variant) => variant.color_name);
  }

  function variantHasSizes(matrix) {
    return matrix.some((variant) => variant.size_name);
  }

  function variantAvailable(variant) {
    return variant && variant.enabled !== false && Number(variant.stock_total || 0) > 0;
  }

  function variantSelectionComplete(hasColors, hasSizes, colorName, sizeName) {
    return (!hasColors || Boolean(colorName)) && (!hasSizes || Boolean(sizeName));
  }

  function variantSelectionMessage(hasColors, hasSizes, colorName, sizeName) {
    if (hasColors && hasSizes && !colorName && !sizeName) return 'Elige tono y tamaño';
    if (hasColors && !colorName) return 'Elige un tono';
    return 'Elige un tamaño';
  }

  function selectChoice($buttons, $selected = $()) {
    $buttons.each(function () {
      const active = this === $selected[0];
      // Support the previous markup while a cached product page is still in circulation.
      const state = this.getAttribute('role') === 'option' ? 'aria-selected' : 'aria-pressed';
      $(this).toggleClass('is-selected', active).attr(state, String(active));
    });
  }

  function clearSize($options) {
    selectChoice($options.find('[data-bsc-size-option]'));
    $options.find('[data-bsc-selected-size-name]').val('');
    $options.find('[data-bsc-size-current-label]').empty();
  }

  function clearColor($options) {
    selectChoice($options.find('[data-bsc-color-option]'));
    $options.find('[data-bsc-selected-color-name], [data-bsc-selected-color-hex]').val('');
    $options.find('[data-bsc-color-current-label]').empty();
  }

  function selectedColorName($options) {
    return $options.find('[data-bsc-selected-color-name]').val() || '';
  }

  function selectedColorHex($options) {
    return $options.find('[data-bsc-selected-color-hex]').val() || '';
  }

  function selectedSizeName($options) {
    return $options.find('[data-bsc-selected-size-name]').val() || '';
  }

  function variantMatchesSelection(variant, colorName, colorHex, sizeName, hasColors, hasSizes) {
    const colorMatches = !hasColors
      || (variant.color_name === colorName && (!colorHex || String(variant.color_hex).toLowerCase() === String(colorHex).toLowerCase()));
    const sizeMatches = !hasSizes || variant.size_name === sizeName;

    return colorMatches && sizeMatches;
  }

  function findSelectedVariant($options, allowUnavailable = true) {
    const matrix = getVariantMatrix($options);
    const hasColors = variantHasColors(matrix);
    const hasSizes = variantHasSizes(matrix);
    const colorName = selectedColorName($options);
    const colorHex = selectedColorHex($options);
    const sizeName = selectedSizeName($options);

    return matrix.find((variant) => {
      if (!allowUnavailable && !variantAvailable(variant)) return false;

      return variantMatchesSelection(variant, colorName, colorHex, sizeName, hasColors, hasSizes);
    }) || null;
  }

  function getMissingVariantGroups($options) {
    const matrix = getVariantMatrix($options);
    let $groups = $();

    if (variantHasColors(matrix) && !selectedColorName($options)) {
      $groups = $groups.add($options.find('.bsc-product-options__group--color').first());
    }

    if (variantHasSizes(matrix) && !selectedSizeName($options)) {
      $groups = $groups.add($options.find('.bsc-product-options__group--size').first());
    }

    return $groups;
  }

  function promptVariantSelection($options, focusFirstChoice = false) {
    if (!$options.length) return;

    const $groups = getMissingVariantGroups($options);
    if (!$groups.length) return;

    const reduceMotion = prefersReducedMotion();
    const optionsElement = $groups.first().get(0);
    const firstChoice = $groups.first()
      .find('[data-bsc-color-option]:not(:disabled), [data-bsc-size-option]:not(:disabled)')
      .get(0);

    optionsElement.scrollIntoView({
      behavior: reduceMotion ? 'auto' : 'smooth',
      block: 'center',
    });

    $options.find('.is-selection-prompted').removeClass('is-selection-prompted');
    $groups.each(function () {
      // Restart the cue if the customer asks for the choices again.
      void this.offsetWidth;
      $(this).addClass('is-selection-prompted');
    });

    window.clearTimeout($options.data('bscVariantPromptTimer'));
    $options.data('bscVariantPromptTimer', window.setTimeout(() => {
      $groups.removeClass('is-selection-prompted');
    }, 560));

    if (focusFirstChoice) {
      window.setTimeout(() => {
        firstChoice?.focus({ preventScroll: true });
      }, reduceMotion ? 0 : 320);
    }

    if (!reduceMotion && isMobileVariantFlow() && typeof navigator.vibrate === 'function') {
      try {
        navigator.vibrate([40, 45, 40]);
      } catch (error) {
        // Haptic feedback is optional and unsupported on some mobile browsers.
      }
    }
  }

  function variantStockSubject($options) {
    const matrix = getVariantMatrix($options);

    if (variantHasSizes(matrix)) return 'tamaño';
    if (variantHasColors(matrix)) return 'tono';

    return 'producto';
  }

  function updateVariantStockStatus($options, variant) {
    const $button = $options.closest('.bsc__product-info').find(SELECTORS.addToCart).first();
    const $status = $options.find('[data-bsc-variant-stock-status]').first();
    const variantKey = String(variant?.key || '');
    const item = variantCartItems.get(variantCartStateKey($button.data('product_id'), variantKey));
    const variantStock = parseInt(variant?.stock_total, 10);
    const itemStock = parseInt(item?.stock_total, 10);
    const stockTotal = Number.isNaN(itemStock) ? variantStock : itemStock;
    const quantityInCart = Math.max(0, parseInt(item?.quantity, 10) || 0);
    const remainingStock = Math.max(0, (Number.isNaN(stockTotal) ? 0 : stockTotal) - quantityInCart);

    $status.removeClass('is-out-of-stock');

    if (remainingStock === 0 && quantityInCart > 0 && quantityInCart === stockTotal) {
      $status.text('Ya tienes el máximo disponible en tu bolsa.');
      return;
    }

    if (remainingStock === 0) {
      $status
        .addClass('is-out-of-stock')
        .text(`Ya no hay más stock disponible para este ${variantStockSubject($options)}.`);
      return;
    }

    const threshold = Number($status.attr('data-stock-threshold') ?? 3);
    const low = remainingStock === 1 ? 'Queda 1 unidad' : 'Quedan ' + remainingStock + ' unidades';
    $status.text(remainingStock <= threshold ? low : 'Disponible para envío');
  }

  function optionPriceRange(rows) {
    // Never imply a complete price range when a combination inherits an unknown price.
    const prices = rows.map(row => Number(row.display_price ?? row.price));
    if (!prices.length || prices.some(price => !Number.isFinite(price) || price <= 0)) return '';
    const low = Math.min(...prices);
    const high = Math.max(...prices);
    return low === high ? formatCopPrice(low) : formatCopPrice(low) + ' – ' + formatCopPrice(high);
  }

  function updateAddToCartAvailability($options, variant, message = '', range = '') {
    const $button = $options.closest('.bsc__product-info').find(SELECTORS.addToCart).first();
    const $status = $options.find('[data-bsc-variant-stock-status]').first();
    const available = variantAvailable(variant);

    if (!$button.length) return;

    $button.removeAttr('data-option-range');
    const $quantityControls = $button.siblings(SELECTORS.quantityControls).first();
    const displayedVariantKey = String($quantityControls.attr('data-variant-key') || '');
    const selectedVariantKey = available ? String(variant.key || '') : '';

    if (displayedVariantKey && displayedVariantKey !== selectedVariantKey) {
      $quantityControls.remove();
      $button
        .removeClass('bsc__button-add-to-cart--hidden')
        .removeData('bscCartItemKey bscCartItemQuantity bscCartVariantKey');
    }

    if ($button.data('bscOriginalHtml') === undefined) {
      $button.data('bscOriginalHtml', $button.html());
      $button.data('bscOriginalAria', $button.attr('aria-label') || '');
    }

    if (available) {
      $button
        .prop('disabled', false)
        .attr('aria-disabled', 'false')
        .removeClass('is-selection-required');
      $button.html($button.data('bscOriginalHtml'));
      if ($button.data('bscOriginalAria')) {
        $button.attr('aria-label', $button.data('bscOriginalAria'));
      } else {
        $button.removeAttr('aria-label');
      }
      updateVariantStockStatus($options, variant);
      syncSelectedVariantCartState($options, variant);
      return;
    }

    if (message) {
      $button
        .prop('disabled', false)
        .removeAttr('aria-disabled')
        .addClass('is-selection-required')
        .empty().append($('<span>').text(message))
        .attr('aria-label', range ? message + ', ' + range : message);
      if (range) $button.attr('data-option-range', range);
      $status.removeClass('is-out-of-stock').empty();
      return;
    }

    $button
      .prop('disabled', true)
      .attr('aria-disabled', 'true')
      .removeClass('is-selection-required')
      .html('<span>Agotado</span>')
      .attr('aria-label', 'Variante agotada');
    $status
      .addClass('is-out-of-stock')
      .text(`Ya no hay más stock disponible para este ${variantStockSubject($options)}.`);
  }

  function syncVariantOptions($options) {
    const matrix = getVariantMatrix($options);
    if (!matrix.length) return;

    const hasColors = variantHasColors(matrix);
    const hasSizes = variantHasSizes(matrix);
    const availableRows = matrix.filter(variantAvailable);
    const hasAnyStock = availableRows.length > 0;
    const matchesTone = (row, name, hex) => row.color_name === name
      && (!hex || String(row.color_hex).toLowerCase() === String(hex).toLowerCase());

    // Tones are the first choice. Keep every stocked tone reachable even when a
    // previous size is incompatible. Never substitute a new size without consent.
    if (hasColors && selectedColorName($options) && !availableRows.some(row =>
      matchesTone(row, selectedColorName($options), selectedColorHex($options)))) {
      clearColor($options);
    }
    const colorName = selectedColorName($options);
    const colorHex = selectedColorHex($options);
    const matchingRows = availableRows.filter(row => !colorName || matchesTone(row, colorName, colorHex));
    if (hasSizes && selectedSizeName($options) && !matchingRows.some(row => row.size_name === selectedSizeName($options))) {
      clearSize($options);
    }
    const sizeName = selectedSizeName($options);

    $options.find('[data-bsc-color-option]').each(function () {
      const $option = $(this);
      const optionName = $option.attr('data-name') || '';
      const optionHex = $option.attr('data-hex') || '';
      const available = availableRows.some(row => matchesTone(row, optionName, optionHex));

      $option
        .prop('disabled', !available)
        .prop('hidden', !available)
        .toggleClass('is-unavailable', !available);
    });

    $options.find('[data-bsc-size-option]').each(function () {
      const $option = $(this);
      const optionName = $option.attr('data-name') || '';
      const available = matchingRows.some(row => row.size_name === optionName);

      $option
        .prop('disabled', !available)
        .prop('hidden', !available)
        .toggleClass('is-unavailable', !available);
    });

    if (!hasAnyStock) {
      $options.find('[data-bsc-selected-variant-key]').val('');
      updateAddToCartAvailability($options, null);
      return;
    }

    if (!variantSelectionComplete(hasColors, hasSizes, colorName, sizeName)) {
      $options.find('[data-bsc-selected-variant-key]').val('');
      updateAddToCartAvailability(
        $options,
        null,
        variantSelectionMessage(hasColors, hasSizes, colorName, sizeName),
        optionPriceRange(matchingRows.filter(row => !sizeName || row.size_name === sizeName))
      );
      return;
    }

    const variant = findSelectedVariant($options, true);
    $options.find('[data-bsc-selected-variant-key]').val(variantAvailable(variant) ? variant.key || '' : '');
    updateAddToCartAvailability($options, variant);
  }

  function selectedVariantPrice($options) {
    const variant = selectedVariant($options);
    if (variant) return variant.display_price ?? (variant.price || '');

    if (getVariantMatrix($options).length) return '';

    const sizePrice = $options.find('[data-bsc-size-option].is-selected').data('price');
    const colorPrice = $options.find('[data-bsc-color-option].is-selected').data('price');

    return sizePrice || colorPrice || '';
  }

  function selectedVariant($options) {
    const matrix = getVariantMatrix($options);
    if (!matrix.length) return null;

    const hasColors = variantHasColors(matrix);
    const hasSizes = variantHasSizes(matrix);
    if (!variantSelectionComplete(hasColors, hasSizes, selectedColorName($options), selectedSizeName($options))) {
      return null;
    }

    const variant = findSelectedVariant($options, true);
    return variantAvailable(variant) ? variant : null;
  }

  function formatVariantPrice(variant, fallbackPrice) {
    const formattedPrice = formatCopPrice(fallbackPrice);
    const regularPrice = Number(variant?.display_regular_price ?? variant?.regular_price);
    const salePrice = Number(variant?.display_sale_price ?? variant?.sale_price);

    if (
      Number.isFinite(regularPrice)
      && Number.isFinite(salePrice)
      && regularPrice > 0
      && salePrice > 0
      && salePrice < regularPrice
    ) {
      return `<del aria-hidden="true">${formatCopPrice(regularPrice)}</del> <ins>${formatCopPrice(salePrice)}</ins>`;
    }

    return formattedPrice;
  }

  function updateProductPrice($options) {
    const rawPrice = selectedVariantPrice($options);
    const variant = selectedVariant($options);
    const $info = $options.closest('.bsc__product-info');
    const $price = $info.find('.bsc__product-price .price').first();
    const $target = $price.length ? $price : $info.find('.bsc__product-price').first();
    const $button = $info.find(SELECTORS.addToCart);
    const currentPrice = rawPrice || $button.attr('data-product_price');
    $button.attr('data-cart-price', currentPrice ? formatCopPrice(currentPrice) : null);

    if (!$target.length) return;
    if ($target.data('bscBaseHtml') === undefined) {
      $target.data('bscBaseHtml', $options.attr('data-base-price-html') || $target.html());
    }

    if (rawPrice) {
      $target.html(formatVariantPrice(variant, rawPrice));
      return;
    }

    $target.html($target.data('bscBaseHtml'));
  }

  function getProductOptionPayload($btn) {
    const $options = getProductOptions($btn);
    if (!$options.length) return {};

    return {
      bsc_color_variant_name: $options.find('[data-bsc-selected-color-name]').val() || '',
      bsc_color_variant_hex: $options.find('[data-bsc-selected-color-hex]').val() || '',
      bsc_size_variant_name: $options.find('[data-bsc-selected-size-name]').val() || '',
      bsc_product_variant_key: $options.find('[data-bsc-selected-variant-key]').val() || '',
    };
  }

  function showQuantityControls($btn) {
    const productId = $btn.data('product_id');
    const cartItemKey = $btn.data('bscCartItemKey') || '';
    const variantKey = $btn.data('bscCartVariantKey') || '';
    const parsedQuantity = parseInt($btn.data('bscCartItemQuantity'), 10);
    const parsedStockTotal = parseInt($btn.data('bscVariantStockTotal'), 10);
    const quantity = Number.isNaN(parsedQuantity) ? 1 : Math.max(1, parsedQuantity);
    let $controls = $btn.siblings(SELECTORS.quantityControls).first();

    if (!$controls.length) {
      $controls = $('<div>', {
        class: 'bsc__quantity-controls',
        'data-product_id': productId,
      });

      $('<button>', {
        type: 'button',
        class: 'bsc__qty-minus',
        'aria-label': 'Disminuir cantidad',
      }).html('&minus;').appendTo($controls);

      $('<span>', {
        class: 'bsc__qty-value',
        text: quantity,
        'aria-live': 'polite',
      }).appendTo($controls);

      $('<button>', {
        type: 'button',
        class: 'bsc__qty-plus',
        'aria-label': 'Aumentar cantidad',
      }).text('+').appendTo($controls);

      $btn.parent().append($controls);
    }

    $controls
      .attr({ role: 'group', 'aria-label': 'Cantidad en la bolsa' })
      .attr('data-item-key', cartItemKey)
      .attr('data-variant-key', variantKey)
      .attr('data-stock-total', Number.isNaN(parsedStockTotal) ? '' : parsedStockTotal)
      .find(SELECTORS.quantityValue)
      .text(quantity);

    setControlBusy($controls, false);
    $btn.siblings('.added_to_cart').remove();
    $btn.addClass('bsc__button-add-to-cart--hidden');
  }

  function announceCartChange($source, summary) {
    const $controls = $source.siblings(SELECTORS.quantityControls).first();
    if ($controls.length && $controls.closest('.bsc__product-cart').length) {
      // Keep the original two-second pink cue inside the control, without moving the bar.
      $controls.addClass('is-confirmed');
      window.setTimeout(() => $controls.removeClass('is-confirmed'), 2000);
    }
    if ($source[0] === document.activeElement || document.activeElement === document.body) {
      if ($source.data('bscKeyboardAdd')) $controls.find('button:enabled').first()[0]?.focus({ preventScroll: true });
    }

    const $cart = $(SELECTORS.footerCart).first();
    if (!$cart.length || !summary) return;
    const message = [cartLabel(summary.quantity), 'Subtotal ' + summary.subtotal, summary.shipping].filter(Boolean).join('. ');
    $cart.attr('title', message);
    let $live = $('#bsc-cart-update');
    if (!$live.length) $live = $('<span>', { id: 'bsc-cart-update', class: 'screen-reader-text', role: 'status', 'aria-atomic': 'true' }).insertAfter($cart);
    $live.text(message);
  }

  function clearCartFeedback() {
    $(SELECTORS.footerCart).removeAttr('title');
    $('#bsc-cart-update').empty();
    $('.bsc-cart-inline-error').remove();
    $('.bsc__quantity-controls.is-confirmed').removeClass('is-confirmed');
  }

  function showCartError($source, response) {
    const message = cartErrorMessage(response);
    const fallback = 'No pudimos confirmar el cambio. Revisa tu bolsa antes de volver a intentarlo.';
    const $target = $source.closest('.card__button, .bsc__product-cart, .checkout-cart__item, .bsc__cart-row');
    $('.bsc-cart-inline-error').remove();
    const $error = $('<p>', { class: 'bsc-cart-inline-error', role: 'alert' })
      .text(message && message.length <= 160 && !/[<>]/.test(message) ? message : fallback);
    if ($target.is('.bsc__product-cart')) {
      $error.prependTo($target);
    } else {
      $error.insertAfter($target.length ? $target : $source);
    }
  }

  window.addEventListener('pageshow', event => {
    if (event.persisted) {
      clearCartFeedback();
      refreshCartItemSnapshot();
    }
  });

  function syncSelectedVariantCartState($options, variant) {
    if (!variantAvailable(variant)) return;

    const $button = $options.closest('.bsc__product-info').find(SELECTORS.addToCart).first();
    const productId = $button.data('product_id');
    const variantKey = String(variant.key || '');
    const item = variantCartItems.get(variantCartStateKey(productId, variantKey));

    if (!item || item.quantity < 1) {
      $button.siblings(SELECTORS.quantityControls).remove();
      $button
        .removeClass('bsc__button-add-to-cart--hidden')
        .removeData('bscCartItemKey bscCartItemQuantity bscCartVariantKey');
      return;
    }

    $button.data('bscCartItemKey', item.key);
    $button.data('bscCartItemQuantity', item.quantity);
    $button.data('bscCartVariantKey', item.variant_key);
    $button.data('bscVariantStockTotal', item.stock_total);
    showQuantityControls($button);
  }

  let cartNonceRefreshRequest = null;

  function isExpiredCartNonce(error) {
    return Number(error?.status) === 403 && String(error?.responseText || '').trim() === '-1';
  }

  function rejectedCartRequest(error) {
    const deferred = $.Deferred();
    deferred.reject(error);
    return deferred.promise();
  }

  function refreshCartNonce() {
    if (cartNonceRefreshRequest) return cartNonceRefreshRequest;

    cartNonceRefreshRequest = $.ajax({
      url: bsc_ajax.ajax_url,
      method: 'POST',
      timeout: 10000,
      data: { action: 'bsc_refresh_ajax_nonce' },
    }).then((response) => {
      const nonce = response?.data?.nonce;

      if (response?.success !== true || typeof nonce !== 'string' || !nonce.trim()) {
        throw new Error('Invalid nonce refresh response');
      }

      bsc_ajax.nonce = nonce;
      if (window.bsc_search) window.bsc_search.nonce = nonce;

      return nonce;
    });

    cartNonceRefreshRequest.always(() => {
      cartNonceRefreshRequest = null;
    });

    return cartNonceRefreshRequest;
  }

  function postCartAction(payload, canRefreshNonce = true) {
    return $.ajax({
      url: bsc_ajax.ajax_url,
      method: 'POST',
      timeout: 20000,
      data: { ...payload, nonce: bsc_ajax.nonce },
    }).then(undefined, (error) => {
      if (!canRefreshNonce || !isExpiredCartNonce(error)) {
        return rejectedCartRequest(error);
      }

      return refreshCartNonce().then(
        () => postCartAction(payload, false),
        () => rejectedCartRequest(error)
      );
    });
  }

  function cartErrorMessage(error) {
    const response = error?.responseJSON || error || {};
    if (error?.status === 429 && response?.data?.status === 'rate_limited') {
      const seconds = Number(response.data.retry_after);
      if (Number.isInteger(seconds) && seconds > 0 && seconds < 60) {
        const wait = seconds === 1 ? 'un segundo' : seconds + ' segundos';
        return 'Espera ' + wait + ' para volver a intentarlo. Tu bolsa no cambió.';
      }
      return 'Espera un minuto para volver a intentarlo. Tu bolsa no cambió.';
    }
    const candidates = [
      response?.data?.error,
      response?.data?.message,
      response?.error,
      response?.message,
      error?.responseText,
    ];
    const message = candidates.find((value) => (
      typeof value === 'string' && value.trim() && value.trim() !== '-1'
    ));

    if (message) return message.trim();
    if (isExpiredCartNonce(error)) {
      return 'Tu sesión de compra venció. Recarga la página e intenta nuevamente.';
    }

    return '';
  }

  function markSelectedVariantOutOfStock($btn, variant) {
    const $options = getProductOptions($btn);
    refreshCartItemSnapshot().done(function (response) {
      if (!variant || !response?.success) return;
      const item = variantCartItems.get(variantCartStateKey($btn.data('product_id'), variant.key));
      if (!item?.quantity) variant.stock_total = 0;
      syncVariantOptions($options);
      updateProductPrice($options);
    });
  }

  function closeColorPickers($except) {
    $('[data-bsc-color-picker]').not($except || $()).each(function () {
      const $picker = $(this);
      $picker.removeClass('is-open');
      $picker.find('[data-bsc-color-list]').prop('hidden', true);
      $picker.find('[data-bsc-color-trigger]').attr('aria-expanded', 'false');
    });
  }

  function initProductVariantOptions() {
    $('.bsc__product-info .bsc__button-add-to-cart[data-product_price]').each(function () {
      this.dataset.cartPrice = formatCopPrice(this.dataset.product_price);
    });

    $('[data-color-hex]').each(function () {
      applySwatchColor($(this), $(this).data('colorHex'));
    });

    $('[data-bsc-product-options]').each(function () {
      syncVariantOptions($(this));
      updateProductPrice($(this));
    });

    // The private checkout already includes current quantities, line keys and stock.
    const $lines = $('form[name="checkout"] .checkout-cart__item .bsc-checkout-cart--controls');
    if ($lines.length && !$(SELECTORS.addToCart).length) {
      $lines.each(function () { setControlBusy($(this), false); });
      return;
    }
    // A cached anonymous page may have been rendered before a cart was created.
    // Always recheck active sessions, history restorations and stock errors.
    const cartCookie = /(?:^|;\s*)(?:woocommerce_items_in_cart|woocommerce_cart_hash)=/.test(document.cookie);
    if (window.bsc_ajax?.empty_guest_cart !== '1' || cartCookie || $(SELECTORS.quantityControls).length) {
      refreshCartItemSnapshot();
    }
  }

  initProductVariantOptions();

  $(document).on('click', '[data-bsc-color-trigger]', function (e) {
    e.preventDefault();

    const $trigger = $(this);
    const $picker = $trigger.closest('[data-bsc-color-picker]');
    const $list = $picker.find('[data-bsc-color-list]');
    const shouldOpen = $list.prop('hidden');

    closeColorPickers($picker);
    $picker.toggleClass('is-open', shouldOpen);
    $list.prop('hidden', !shouldOpen);
    $trigger.attr('aria-expanded', shouldOpen ? 'true' : 'false');
  });

  $(document).on('click', '[data-bsc-color-option]', function (e) {
    e.preventDefault();

    const $option = $(this);
    if ($option.prop('disabled')) return;

    const $options = $option.closest('[data-bsc-product-options]');
    const colorName = $option.attr('data-name') || '';
    const colorHex = $option.attr('data-hex') || '';

    $options.siblings('.bsc__product-cart').find('.bsc-cart-inline-error').remove();
    const changed = !$option.hasClass('is-selected');
    selectChoice($options.find('[data-bsc-color-option]'), $option);
    if (changed) window.bscBeginObservation?.()?.('product_option_select', 'color');

    $options.find('[data-bsc-selected-color-name]').val(colorName);
    $options.find('[data-bsc-selected-color-hex]').val(colorHex);
    $options.find('[data-bsc-color-current-label]').text(colorName);
    const $swatch = $options.find('[data-bsc-color-current-swatch]');
    $swatch.removeClass('is-empty');
    applySwatchColor($swatch, colorHex);
    syncVariantOptions($options);
    updateProductPrice($options);
    closeColorPickers();
  });

  $(document).on('click', '[data-bsc-size-option]', function (e) {
    e.preventDefault();

    const $option = $(this);
    if ($option.prop('disabled')) return;

    const $options = $option.closest('[data-bsc-product-options]');
    const sizeName = $option.attr('data-name') || '';

    $options.siblings('.bsc__product-cart').find('.bsc-cart-inline-error').remove();
    const changed = !$option.hasClass('is-selected');
    selectChoice($options.find('[data-bsc-size-option]'), $option);
    if (changed) window.bscBeginObservation?.()?.('product_option_select', 'size');
    $options.find('[data-bsc-selected-size-name]').val(sizeName);
    $options.find('[data-bsc-size-current-label]').text(sizeName);
    syncVariantOptions($options);
    updateProductPrice($options);
  });

  $(document).on('click', function (e) {
    if ($(e.target).closest('[data-bsc-color-picker]').length) return;

    closeColorPickers();
  });

  /**
   * Add to cart handler
   * BSC-005: listen to both pointerup (touch/mouse - no 300ms delay) and click
   * (keyboard Enter/Space on <button>). The data-processing guard prevents
   * double-firing when both events fire for the same interaction.
   */
  $(document).on('pointerup click', SELECTORS.addToCart, function (e) {
    // Older cached empty states reuse this button class on a plain navigation link.
    if (this.matches('a[href]:not([data-product_id])')) return;
    e.preventDefault();

    const $btn = $(this);
    if ($btn.hasClass('is-selection-required')) {
      if (!$btn.data('bscVariantPrompting')) {
        $btn.data('bscVariantPrompting', true);
        window.bscBeginObservation?.()?.('product_option_required', 'before_add');
        const keyboardActivation = e.type === 'click' && e.originalEvent?.detail === 0;
        promptVariantSelection(getProductOptions($btn), keyboardActivation);
        window.setTimeout(() => $btn.data('bscVariantPrompting', false), 450);
      }
      return;
    }

    if ($btn.prop('disabled')) return;
    if ($btn.data('processing')) return;
    $btn.data('processing', true);
    $btn.data('bscKeyboardAdd', e.type === 'click' && e.originalEvent?.detail === 0);
    clearCartFeedback();
    $btn.addClass('bsc-loading'); // BSC-019: show spinner while adding

    const productId = $btn.data('product_id');
    const quantity = $btn.data('quantity') || 1;
    const $options = getProductOptions($btn);
    const requestedVariant = $options.length ? selectedVariant($options) : null;
    const report = window.bscBeginObservation?.();

    postCartAction({
      action: 'bsc_add_to_cart',
      product_id: productId,
      quantity: quantity,
      ...getProductOptionPayload($btn),
    }).done((response) => {
      const addedItem = response?.bsc_cart_item;

      if (response?.success === false || !addedItem?.key) {
        window.bscJourney?.failure();
        const errorMessage = cartErrorMessage(response);
        report?.('cart_add_error', errorMessage.includes('stock suficiente') ? 'stock' : 'rejected');
        if (errorMessage.includes('stock suficiente')) {
          markSelectedVariantOutOfStock($btn, requestedVariant);
        }
        showCartError($btn, response);
        return;
      }

      cartVersion++;
      $btn.data('bscCartItemKey', addedItem.key);
      $btn.data('bscCartItemQuantity', addedItem.quantity);
      $btn.data('bscCartVariantKey', addedItem.variant_key || '');
      $btn.data('bscVariantStockTotal', addedItem.stock_total);
      rememberVariantCartItem(addedItem);

      syncCartCount(response.cart_count);
      $(document.body).trigger('added_to_cart', [response.fragments, response.cart_hash, $btn, response.bsc_meta_add_to_cart, response.bsc_event_item]);
      const stillSelected = !requestedVariant || requestedVariant === selectedVariant($options);
      announceCartChange(stillSelected ? $btn : $(), response.bsc_confirmation);
    }).fail((err) => {
      const stockError = cartErrorMessage(err).includes('stock suficiente');
      window.bscJourney?.failure();
      report?.('cart_add_error', stockError ? 'stock' : err?.status ? 'rejected' : 'network');
      if (stockError) {
        markSelectedVariantOutOfStock($btn, requestedVariant);
      }
      showCartError($btn, err);
    }).always(() => {
      $btn.data('processing', false);
      $btn.removeClass('bsc-loading'); // BSC-019: remove spinner
    });
  });

  /**
   * After add to cart: Inject quantity controls and update cart UI
   */
  $(document.body).on('added_to_cart', function (e, fragments, hash, $btn) {
    const safeFragments = fragments || {};
    const $options = getProductOptions($btn);

    if ($options.length) {
      // A customer may have selected a different size during the request.
      syncVariantOptions($options);
    } else {
      // The same item can be visible in multiple carousels or in the main product.
      syncSimpleCartItem({
        key: $btn.data('bscCartItemKey'),
        product_id: $btn.data('product_id'),
        quantity: $btn.data('bscCartItemQuantity'),
        stock_total: $btn.data('bscVariantStockTotal'),
      });
    }

    // a.cart-contents is not rendered in the BSC header; replaceWith is a no-op
    // but kept for forward-compatibility if header ever adds the fragment
    if (safeFragments['a.cart-contents']) {
      $('a.cart-contents').replaceWith(safeFragments['a.cart-contents']);

      const updatedCart = $(safeFragments['a.cart-contents']);
      const rawCount = updatedCart.find('.count').text().match(/\d+/);
      const count = rawCount ? parseInt(rawCount[0], 10) : 0;

      if (rawCount) syncCartCount(count);
    } else {
      refreshCartFragments();
    }

    // BSC-017: swing animation (mobile floating cart button)
    triggerCartSwing();

    // BSC-MOB-002: haptic feedback on compatible devices
    navigator.vibrate?.(80);

    refreshCheckoutTotals();
    if (typeof window.bscCaptureAbandonedCart === 'function') window.bscCaptureAbandonedCart();
  });

  /**
   * Refresh WooCommerce cart fragments and update counters
   */
  const refreshCartFragments = () => {
    const version = cartVersion;
    $.ajax({
      url: '?wc-ajax=get_refreshed_fragments',
      method: 'GET',
      timeout: 8000, // 8 s timeout - prevents indefinite stall on slow network
    })
    .done(function (cart) {
      if (version !== cartVersion) return;
      const rawHtml = cart?.fragments?.['a.cart-contents'];
      if (!rawHtml) {
        // An omitted fragment alone is not evidence of an empty cart.
        refreshCartItemSnapshot();
        return;
      }

      // BSC-004: replace the header fragment so WC mini-cart stays in sync
      $('a.cart-contents').replaceWith(rawHtml);

      const $cartContents = $('<div>').append(rawHtml);
      const cleanCount = $cartContents.find('.count').text().replace(/\D/g, '') || '0';

      syncCartCount(cleanCount);

      refreshCartItemSnapshot();
    })
    .fail(function () {
      // Timeout or network error - badge already updated from POST response (BSC-004)
      console.warn('BSC: cart fragment refresh failed or timed out.');
    });
  };

  // Both the bag and the payment button depend on WooCommerce's review response.
  function refreshCheckoutTotals() {
    if ($('form[name="checkout"]').length && window.wc_checkout_params) {
      $(document.body).trigger('update_checkout');
    } else {
      refreshReviewSummary();
    }
  }

  /**
   * Handle plus and minus quantity button clicks
   */
  const handleQtyChange = (e) => {
    e.preventDefault();

    const $btn = $(e.currentTarget);
    const $control = $btn.closest(SELECTORS.quantityControls + ', .bsc-checkout-cart--controls');
    const $value = $control.find(SELECTORS.quantityValue);
    const productId = $control.data('product_id');
    const cartItemKey = $control.attr('data-item-key') || $control.closest(SELECTORS.checkoutItem).attr('data-item-key') || '';
    const $options = getProductOptions($control);
    const $parent = $control.closest('.bsc__product-cart');

    if ($control.data('processing')) return;

    let current = parseInt($value.text(), 10);
    if (Number.isNaN(current)) current = 0;

    const isPlus = $btn.hasClass('bsc__qty-plus');
    const newQty = isPlus ? current + 1 : current - 1;

    if (newQty < 0) return;

    $btn.addClass('bsc-loading');
    $control.data('processing', true);
    clearCartFeedback();
    setControlBusy($control, true);

    postCartAction({
      action: 'update_cart_quantity',
      product_id: productId,
      cart_item_key: cartItemKey,
      quantity: isPlus ? 1 : -1,
    }).done((response) => {
      if (!response?.success) {
        $value.text(current);
        showCartError($parent.length ? $parent : $btn, response);
        return;
      }

      cartVersion++;
      $(document.body).trigger('bsc_cart_change', [isPlus ? 'add_to_cart' : 'remove_from_cart', response.data?.bsc_event_item, response.data?.removed ? 'remove' : 'change']);
      const cartCount = response?.data?.cart_count;
      const itemTotal = response?.data?.item_total;
      const serverQty = response?.data?.new_qty;
      const serverKey = response?.data?.cart_item_key || cartItemKey;
      const serverProductId = response?.data?.product_id || productId;
      const serverStockTotal = parseInt(response?.data?.stock_total, 10);
      const wasRemoved = response?.data?.removed === true;
      const variantKey = String(response?.data?.variant_key || $control.attr('data-variant-key') || '');

      if (!Number.isNaN(serverStockTotal)) {
        $control.attr('data-stock-total', Math.max(0, serverStockTotal));
      }

      syncCartCount(cartCount);

      if (variantKey) {
        rememberVariantCartItem({
          key: serverKey,
          quantity: wasRemoved ? 0 : serverQty,
          product_id: serverProductId,
          variant_key: variantKey,
          stock_total: Number.isNaN(serverStockTotal)
            ? parseInt($control.attr('data-stock-total'), 10)
            : serverStockTotal,
        });

        if ($options.length) syncVariantOptions($options);
      } else if (!wasRemoved && serverQty !== undefined) {
        syncSimpleCartItem({
          key: serverKey,
          product_id: serverProductId,
          quantity: serverQty,
          stock_total: serverStockTotal,
        });
      }

      if (Number(cartCount) === 0 && redirectToEmptyCheckoutState()) {
        return;
      }

      if (serverQty !== undefined) {
        $value.text(serverQty);
      }

      if (itemTotal) {
        $control.closest('.checkout-cart__item').find('.item__total').html(itemTotal);
        $control.closest('tr').find('.bsc__cart-subtotal').html(itemTotal);
      }

      const workshop = response?.data?.workshop;
      if (workshop) {
        const $row = $control.closest('.bsc__cart-row');
        $row.find('.bsc__cart-price').html(workshop.item_price);
        $row.find('[data-workshop-cart-details]').html(workshop.item_details);
        $control.closest('.checkout-cart__item').find('.item__variants').html(workshop.item_details);
        $('.bsc__cart-summary .cart-subtotal td').html(workshop.cart_subtotal);
        $('.bsc__cart-summary .order-total td strong').html(workshop.cart_total);
      }

      $control.closest('.checkout-cart__item').find('label span').text(serverQty || newQty);

      if (isPlus) triggerCartSwing();

      refreshCartFragments();
      refreshCheckoutTotals();
      if (typeof window.bscCaptureAbandonedCart === 'function') window.bscCaptureAbandonedCart();

      if (wasRemoved || serverQty === 0) {
        if (serverKey) {
          $(".checkout-cart__item[data-item-key=\"" + serverKey + "\"]").remove();
        } else {
          $(".checkout-cart__item[data-product_id=\"" + serverProductId + "\"]").remove();
        }

        $control.closest('tr').remove();
        if ($('[data-workshop-cart-policy]').length && !$('.bsc__cart-row[data-workshop-ticket]').length) {
          // The checkout button and terms box depend on the workshop seat: render the cart again.
          window.location.reload();
          return;
        }
        if (!variantKey) {
          $(SELECTORS.quantityControls).filter(function () {
            return this.getAttribute('data-item-key') === serverKey;
          }).each(function () {
            $(this).siblings(SELECTORS.addToCart).removeClass('bsc__button-add-to-cart--hidden added')
              .removeData('bscCartItemKey bscCartItemQuantity bscCartVariantKey');
            $(this).remove();
          });
        }
        $control.siblings('.added_to_cart.wc-forward').remove();
        $control.remove();
      }
    }).fail((xhr) => {
      const stockTotal = parseInt(xhr?.responseJSON?.data?.stock_total, 10);
      if (!Number.isNaN(stockTotal)) {
        $control.attr('data-stock-total', Math.max(0, stockTotal));
      }
      showCartError($parent.length ? $parent : $btn, xhr);
      $value.text(current);
    }).always(() => {
      $btn.removeClass('bsc-loading');
      $control.data('processing', false);
      setControlBusy($control, false);
    });
  };

  $(document).on('click', SELECTORS.plusBtn + ', ' + SELECTORS.minusBtn, handleQtyChange);

  // BSC-18: «Quitar» en complementos reutiliza la misma petición (con renovación de nonce) y los mismos contadores.
  window.bscCart = { post: postCartAction, syncCount: syncCartCount, refreshTotals: refreshCheckoutTotals, refreshFragments: refreshCartFragments };

  /**
   * Handle delete from cart
   */
  $(document).on('click', SELECTORS.deleteBtn, function (e) {
    e.preventDefault();
    const $btn = $(this);
    const $item = $btn.closest(SELECTORS.checkoutItem);
    const key = $item.data('item-key');
    if (!key) return console.error('BSC: No item key found');

    const emptiesCheckout = isCheckoutPage() && $(SELECTORS.checkoutItem).length <= 1;
    clearCartFeedback();

    $btn.prop('disabled', true).addClass('loading');

    postCartAction({
      action: 'bsc_remove_cart_item',
      cart_item_key: key,
    }).done((res) => {
      // A nonempty cart retains the WooCommerce fragments response shape.
      if (!res || res.success === false || (!res.data?.removed && !res.fragments)) {
        const msg = res?.data?.message || 'Error al eliminar el producto.';
        const $notice = $('<div class="bsc__coupon-notice bsc__coupon-notice--error"></div>').text(msg);
        $('body').append($notice);
        setTimeout(() => $notice.remove(), 4000);
        return;
      }

      cartVersion++;
      $(document.body).trigger('bsc_cart_change', ['remove_from_cart', res.bsc_event_item || res.data?.bsc_event_item, 'remove']);
      const serverCartCount = res.data?.cart_count ?? res.cart_count;

      if (Number(serverCartCount) === 0 && redirectToEmptyCheckoutState()) {
        syncCartCount(0);
        return;
      }

      if (emptiesCheckout && serverCartCount === undefined) {
        syncCartCount(0);
        redirectToEmptyCheckoutState();
        return;
      }

      $item.slideUp(300, function () { $(this).remove(); });

      if (res.fragments) {
        $.each(res.fragments, (selector, html) => $(selector).replaceWith(html));

        // Parse count from fragment HTML and update footer badge immediately
        // (a.cart-contents is not in BSC header DOM so $.each replaceWith is a no-op)
        if (serverCartCount !== undefined) {
          syncCartCount(serverCartCount);
        } else if (res.fragments['a.cart-contents']) {
          const $frag = $('<div>').append(res.fragments['a.cart-contents']);
          const count = $frag.find('.count').text().replace(/\D/g, '') || '0';
          syncCartCount(count);
        } else {
          // Cart is now empty - WC returns no fragment for empty cart
          syncCartCount(0);
        }

        if (typeof refreshCartFragments === 'function') refreshCartFragments();
        refreshCheckoutTotals();
        if (typeof window.bscCaptureAbandonedCart === 'function') window.bscCaptureAbandonedCart();
      }
    }).fail(() => {
      console.error('BSC: Error al eliminar el producto del carrito.');
      const $notice = $('<div class="bsc__coupon-notice bsc__coupon-notice--error">Hubo un error. Intenta nuevamente.</div>');
      $('body').append($notice);
      setTimeout(() => $notice.remove(), 4000);
    })
      .always(() => $btn.prop('disabled', false).removeClass('loading'));
  });
});


// Fallback when a checkout response lacks the BSC summary fragment.
let reviewSummaryRequest = null;

function refreshReviewSummary() {
  if (!window.bsc_ajax || !bsc_ajax.ajax_url || !jQuery('#bsc-review-summary').length) {
    return null;
  }

  const formData = jQuery('form[name="checkout"]').length
    ? jQuery('form[name="checkout"]').serializeArray()
    : [];

  if (reviewSummaryRequest && reviewSummaryRequest.readyState !== 4) {
    reviewSummaryRequest.abort();
  }

  reviewSummaryRequest = jQuery.ajax({
    url: bsc_ajax.ajax_url,
    method: 'POST',
    data: [
      { name: 'action', value: 'bsc_get_review_summary' },
      { name: 'nonce', value: bsc_ajax.nonce },
    ].concat(formData),
  })
    .done((res) => {
      if (res?.success && res?.data?.html) {
        jQuery('#bsc-review-summary').replaceWith(res.data.html);
        if (typeof window.bscToggleShippingVisibility === 'function') {
          window.bscToggleShippingVisibility();
        }
      }
    })
    .fail((xhr, statusText) => {
      if (statusText !== 'abort') {
        console.error('BSC: Error al refrescar el resumen del pedido.', xhr?.status);
      }
    })
    .always(() => {
      reviewSummaryRequest = null;
    });

  return reviewSummaryRequest;
}

window.refreshReviewSummary = refreshReviewSummary;
