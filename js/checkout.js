jQuery(function ($) {
  // Only fixed stage names leave the form. Never pass field values or server messages.
  function reportStage(stage) {
    document.dispatchEvent(new CustomEvent('bsc:checkout', { detail: { stage } }));
  }

  // A gateway lookup can fail while the cart and totals are still valid.
  // Refresh WooCommerce's payment fragment only. Never replay a checkout.
  const retryPayment = '[data-bsc-retry-payment]';
  const checkoutForm = document.querySelector('form[name="checkout"]');
  if (checkoutForm) {
    checkoutForm.addEventListener('submit', function (event) {
      const button = checkoutForm.querySelector(retryPayment);
      if (!button) return;
      event.preventDefault();
      event.stopImmediatePropagation();
      reportStage('gateway_unavailable');
      button.focus();
    }, true);
    $(checkoutForm).on('click', retryPayment, function () {
      const button = this;
      if (button.disabled) return;
      button.disabled = true;
      const label = button.textContent;
      button.textContent = 'Consultando medios de pago…';
      const finish = () => {
        $(document.body).off('updated_checkout.bscGateways', finish);
        window.clearTimeout(timer);
        button.disabled = false;
        button.textContent = label;
        const current = checkoutForm.querySelector(retryPayment);
        if (current && current.offsetWidth) current.focus();
      };
      const timer = window.setTimeout(finish, 15000);
      $(document.body).one('updated_checkout.bscGateways', finish).trigger('update_checkout');
    });
  }

  function triggerWiggle($el) {
    if (!$el.length || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    $el.removeClass('wiggle-animation');
    void $el[0].offsetWidth;
    $el.addClass('wiggle-animation');
  }

  function markError($input) {
    const $wrapper = $input.closest('.bsc__field').length
      ? $input.closest('.bsc__field')
      : $input.closest('p');

    $wrapper.addClass('has-error');
    $input.attr('aria-invalid', 'true');
    triggerWiggle($wrapper);
    $input.off('.bscRequired').one('input.bscRequired change.bscRequired', () => {
      $wrapper.removeClass('has-error');
      $input.removeAttr('aria-invalid');
    });
  }

  function scrollToFirstError($form) {
    const $firstError = $form.find('.has-error').first();
    if ($firstError.length) {
      const control = $firstError.find('input:enabled, select:enabled, textarea:enabled').first()[0];
      if (control) control.focus({ preventScroll: true });
      $firstError[0].scrollIntoView({ behavior: 'instant', block: 'center' });
    }
  }

  function isFieldEmpty($input) {
    return !String($input.val() || '').trim();
  }

  let noticeTimer;
  function showCheckoutNotice(message, type) {
    let $notice = $('#bsc-checkout-notice');

    if (!$notice.length) {
      $notice = $('<div id="bsc-checkout-notice" class="bsc__coupon-notice" role="alert"></div>');
      $('form[name="checkout"]').prepend($notice);
    }

    $notice
      .attr('class', 'bsc__coupon-notice bsc__coupon-notice--' + type)
      .text(message)
      .stop(true)
      .fadeIn(200);

    window.clearTimeout(noticeTimer);
    noticeTimer = window.setTimeout(() => $notice.fadeOut(400), 5000);
  }

  function showFieldError($input, message) {
    markError($input);
    const errorId = 'bsc-checkout-' + $input.attr('name').replace(/^billing_/, '') + '-error';
    if (document.getElementById(errorId)) return;
    const previous = $input.attr('aria-describedby');
    const $error = $('<span>', { id: errorId, role: 'alert', class: 'bsc-field-error' })
      .text(message)
      .insertAfter($input);
    $input.attr('aria-describedby', [previous, errorId].filter(Boolean).join(' '));
    $input.one('input.bscField change.bscField', () => {
      $error.remove();
      if (previous) $input.attr('aria-describedby', previous);
      else $input.removeAttr('aria-describedby');
    });
  }

  function validateCheckoutPhone($form) {
    const $phone = $form.find('[name="billing_phone"]:enabled').first();
    if (!$phone.length || !$phone.is(':visible')) return false;
    const raw = String($phone.val() || '').trim();
    const digits = raw.replace(/\D/g, '');
    const local = digits.length === 12 && digits.startsWith('57') ? digits.slice(2) : digits;
    if (/^(?:\+57[ \u00a0.-]*)?[0-9() \u00a0.-]+$/.test(raw) && /^(?:3\d{9}|60\d{8})$/.test(local)) {
      $phone.val(local);
      return false;
    }
    showFieldError($phone, raw ? 'Escribe tu celular de 10 dígitos, por ejemplo 300 123 4567.' : 'Escribe tu celular para coordinar la entrega.');
    return true;
  }

  function validateRequiredFields($form) {
    let hasError = validateCheckoutPhone($form);

    // WooCommerce determines which fields are required for this order and country.
    $form.find('.bsc__checkout-form .form-row').each(function () {
      const $input = $(this).find('input:not([type=hidden]):enabled,select:enabled,textarea:enabled').first();
      if (!$input.length || !$input.is(':visible')) return;
      if ($input.attr('name') === 'billing_phone') return;
      if ($input.is('[name="billing_email"]') && !isFieldEmpty($input)) {
        // WooCommerce disables the browser's form validation. Catch typos before the AJAX request.
        const email = $input.val().trim();
        if ($input[0].validity.typeMismatch || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
          showFieldError($input, 'Revisa tu correo. Debe tener un formato como nombre@ejemplo.com.');
          hasError = true;
        }
        return;
      }
      if (!$input.is('[required],[aria-required=true]') && !$(this).hasClass('validate-required')) return;
      if (isFieldEmpty($input)) {
        showFieldError($input, $input.is('select') ? 'Selecciona una opción para continuar.' : 'Completa este campo para continuar.');
        hasError = true;
      }
    });

    return hasError;
  }

  function toggleShippingVisibility() {
    const state = $('input[name="ship_to_different_address"]:checked').length ? $('#shipping_state').val() : $('#billing_state').val();
    const $shippingRow = $('#review-summary__shipping').closest('.review-summary__row');
    const msgId = 'bsc-shipping-pending-msg';
    if (!$shippingRow.length) return;

    if (!state) {
      $shippingRow.hide();
      if (!$('#' + msgId).length) {
        $shippingRow.after(
          '<div id="' + msgId + '" class="review-summary__row bsc-shipping-pending-row">' +
          '<div class="review-summary__label bsc-shipping-pending-notice">' +
          'Selecciona tu departamento para ver el valor del envío.' +
          '</div></div>'
        );
      }
    } else {
      $shippingRow.show();
      $('#' + msgId).remove();
    }
  }

  window.bscToggleShippingVisibility = toggleShippingVisibility;

  let isReloadingBillingCity = false;
  let cityLoadFailed = false;
  let cityReloadRequest = null;
  let cityReloadSequence = 0;

  function cityError(xhr) {
    reportStage('city_load');
    cityLoadFailed = true;
    isReloadingBillingCity = false;
    const $row = $('#billing_city_field');
    $row.removeAttr('aria-busy').find('.bsc-city-retry, .bsc-city-status').remove();
    $row.find('#billing_city option:first-child').text('Ciudades sin cargar');
    const seconds = Number(xhr?.getResponseHeader('Retry-After'));
    const message = seconds > 0 && seconds <= 60
      ? 'No pudimos cargar las ciudades. Espera ' + seconds + (seconds === 1 ? ' segundo.' : ' segundos.')
      : 'No pudimos cargar las ciudades. Reintenta antes de pagar.';
    $('<span>', { class: 'bsc-city-status', role: 'alert', text: message }).appendTo($row);
    $('<button>', { type: 'button', class: 'bsc-city-retry', text: 'Reintentar cargar ciudades' })
      .on('click', () => $('#billing_state').trigger('change')).appendTo($row);
  }

  function setupCityLoader() {
    $(document.body).on('change', '#billing_state', function () {
      const state = $(this).val();
      const country = $('#billing_country').val() || 'CO';
      const requestSequence = ++cityReloadSequence;

      if (cityReloadRequest && cityReloadRequest.readyState !== 4) {
        cityReloadRequest.abort();
      }

      cityReloadRequest = $.ajax({
        url: bsc_ajax.ajax_url,
        method: 'POST',
        timeout: 15000,
        data: {
          action: 'bsc_reload_city_fields',
          billing_country: country,
          billing_state: state,
          nonce: bsc_ajax.nonce,
        },
        beforeSend: () => {
          isReloadingBillingCity = true;
          cityLoadFailed = false;
          $('#billing_city_field').attr('aria-busy', 'true').find('.bsc-city-retry, .bsc-city-status').remove();

          const $city = $('#billing_city');
          if ($city.length) {
            $city
              .prop('disabled', true)
              .empty()
              .append($('<option>', { value: '', text: 'Cargando ciudad...' }));
          }

          toggleShippingVisibility();
        },
        success: function (response) {
          if (requestSequence !== cityReloadSequence) {
            return;
          }

          if (!response?.success || !response.data?.html) {
            cityError();
            return;
          }

          $('#billing_city_field').replaceWith(response.data.html);
          isReloadingBillingCity = false;
          $(document.body).trigger('city_to_select');
          updateCityPlaceholder();
          toggleShippingVisibility();
          $(document.body).trigger('update_checkout');
        },
        error: (xhr, statusText) => {
          if (statusText === 'abort' || requestSequence !== cityReloadSequence) {
            return;
          }

          cityError(xhr);
        },
        complete: () => {
          if (requestSequence === cityReloadSequence) {
            cityReloadRequest = null;
          }
        },
      });
    });

    $(document.body).on('change', '#billing_city, #billing_state', function () {
      if (this.id === 'billing_state' && isReloadingBillingCity) {
        toggleShippingVisibility();
        return;
      }

      toggleShippingVisibility();
      $(document.body).trigger('update_checkout');
    });
  }

  function updateCityPlaceholder() {
    // Bogotá is grouped with Cundinamarca by the shipping plugin. Keep its stored codes intact.
    const bogota = document.querySelector('#billing_city option[value$="(11001000)"], #billing_city option[value="11001000"]');
    if (bogota) {
      bogota.textContent = 'Bogotá D.C.';
      const placeholder = document.querySelector('#billing_city option[value=""]');
      if (placeholder && placeholder.nextElementSibling !== bogota) {
        const selected = bogota.selected;
        placeholder.after(bogota);
        if (selected) bogota.selected = true;
      }
    }
    $('#billing_city').attr('aria-label', 'Selecciona una ciudad');
    $('#billing_city option:first-child').text('Selecciona una ciudad');
  }

  function clarifyDepartment() {
    $('#billing_state option[value="Cundinamarca"]').text('Bogotá D.C. y Cundinamarca');
  }

  function setupShippingToggle() {
    const $toggle = $('input[name="ship_to_different_address"]');
    const $shippingFields = $('.bsc__shipping-fields');

    $toggle.on('change', () =>
      $toggle.is(':checked') ? $shippingFields.slideDown() : $shippingFields.slideUp()
    );

    $toggle.trigger('change');
  }

  function applyCheckoutAutocompleteHints() {
    const fields = {
      billing_first_name: 'section-billing given-name',
      billing_last_name: 'section-billing family-name',
      billing_email: 'section-billing email',
      billing_phone: 'section-billing tel',
      billing_address_1: 'section-billing address-line1',
      billing_address_2: 'section-billing address-line2',
      billing_city: 'section-billing address-level2',
      billing_state: 'section-billing address-level1',
      billing_postcode: 'section-billing postal-code',
      billing_country: 'section-billing country',
      shipping_first_name: 'section-shipping given-name',
      shipping_last_name: 'section-shipping family-name',
      shipping_address_1: 'section-shipping address-line1',
      shipping_address_2: 'section-shipping address-line2',
      shipping_city: 'section-shipping address-level2',
      shipping_state: 'section-shipping address-level1',
      shipping_postcode: 'section-shipping postal-code',
      shipping_country: 'section-shipping country',
    };
    const form = document.querySelector('form[name="checkout"]');
    if (!form) return;
    Object.entries(fields).forEach(([name, hint]) => {
      const field = form.elements.namedItem(name);
      if (field instanceof Element && !field.getAttribute('autocomplete')) field.setAttribute('autocomplete', hint);
    });
  }

  function init() {
    applyCheckoutAutocompleteHints();
    setupCityLoader();
    setupShippingToggle();
    clarifyDepartment();
    $(document.body).on('country_to_state_changed', clarifyDepartment);
    updateCityPlaceholder();
    toggleShippingVisibility();
  }

  init();

  $(document.body).on('updated_checkout', function (_event, response) {
    applyCheckoutAutocompleteHints();
    toggleShippingVisibility();
    if (!response?.fragments?.['#bsc-review-summary'] && typeof refreshReviewSummary === 'function') {
      refreshReviewSummary();
    }
  });

  const form = document.querySelector('form[name="checkout"]');
  if (!form) return;

  // WooCommerce locks #payment while refreshing. A failed review can leave it
  // locked indefinitely, so keep recovery outside that fragment and never retry an order.
  const $review = $(form).find('#order_review');
  const $status = $('<div>', { class: 'bsc-review-status', role: 'status', hidden: true }).prependTo($review);
  const $message = $('<p>').appendTo($status);
  const $retry = $('<button>', { type: 'button', class: 'bsc-review-retry', text: 'Actualizar total' })
    .on('click', () => {
      $retry.prop('disabled', true);
      $(document.body).trigger('update_checkout');
    }).appendTo($status);
  let activeReview = null;
  let failedReview = false;

  function showReviewStatus(failed) {
    $message.text(failed ? 'No pudimos actualizar el total. Reintenta antes de pagar.' : 'Actualizando el total…');
    $retry.prop('disabled', !failed);
    $status.prop('hidden', false);
  }

  $(document).on('ajaxSend.bscReview', function (_event, xhr, settings) {
    const url = new URL(settings.url, window.location.href);
    if (url.origin !== window.location.origin || url.searchParams.get('wc-ajax') !== 'update_order_review') return;

    activeReview = xhr;
    if (failedReview) showReviewStatus(false);
    let reported = false;
    function failReview() {
      if (xhr !== activeReview) return;
      if (!reported) reportStage('order_review');
      reported = true;
      failedReview = true;
      $(form).addClass('bsc-review-failed');
      showReviewStatus(true);
    }

    const timer = window.setTimeout(failReview, 15000);
    xhr.always(() => window.clearTimeout(timer));
    xhr.fail((_request, reason) => {
      // When a newer change supersedes this request, WooCommerce cancels it first.
      if (reason === 'abort') window.setTimeout(failReview, 0);
      else failReview();
    });
    xhr.done(response => {
      if (xhr !== activeReview || response?.reload === true) return;
      const payment = response?.fragments?.['.woocommerce-checkout-payment'];
      if (typeof payment !== 'string' || !payment.trim() || !form.querySelector('#payment')) {
        failReview();
        return;
      }
      activeReview = null;
      failedReview = false;
      $(form).removeClass('bsc-review-failed');
      $status.prop('hidden', true);
    });
  });

  // Validate before WooCommerce handles submit, including keyboard submissions.
  form.addEventListener('submit', function (event) {
    if (form.querySelector('.bsc-checkout-cart--controls.is-busy, #apply_coupon.bsc-loading, .checkout-cart__item .loading')) {
      event.preventDefault();
      event.stopImmediatePropagation();
      showCheckoutNotice('Espera a que se actualice tu bolsa.', 'error');
      return;
    }
    if (activeReview || failedReview) {
      event.preventDefault();
      event.stopImmediatePropagation();
      if ($status.prop('hidden')) showReviewStatus(false);
      if (!$retry.prop('disabled')) $retry.trigger('focus');
      return;
    }
    if (isReloadingBillingCity || cityLoadFailed) {
      event.preventDefault();
      event.stopImmediatePropagation();
      showCheckoutNotice(cityLoadFailed ? 'Reintenta cargar las ciudades antes de pagar.' : 'Espera a que carguen las ciudades.', 'error');
      const control = document.querySelector('.bsc-city-retry') || document.getElementById('billing_state');
      if (control) control.focus();
      return;
    }
    const $form = $(form);
    $('#bsc-checkout-notice').stop(true).hide();
    if (validateRequiredFields($form)) {
      event.preventDefault();
      event.stopImmediatePropagation();
      scrollToFirstError($form);
      reportStage('form_validation');
      return;
    }
    reportStage('form_validated');
  }, true);
});
