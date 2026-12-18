jQuery(function ($) {
  const shippingToggleSelector = '#ship_to_different_address';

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

    setTimeout(() => $notice.fadeOut(400), 5000);
  }

  function validateRequiredFields($form) {
    let hasError = false;

    // WooCommerce determines which fields are required for this order and country.
    $form.find('.bsc__checkout-form .form-row').each(function () {
      const $input = $(this).find('input:not([type=hidden]):enabled,select:enabled,textarea:enabled').first();
      if (!$input.length || !$input.is(':visible')) return;
      if (!$input.is('[required],[aria-required=true]') && !$(this).hasClass('validate-required')) return;
      if (isFieldEmpty($input)) {
        markError($input);
        hasError = true;
      }
    });

    return hasError;
  }

  function toggleShippingVisibility() {
    const state = $('#billing_state').val();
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

  function cityError() {
    cityLoadFailed = true;
    isReloadingBillingCity = false;
    const $row = $('#billing_city_field');
    $row.removeAttr('aria-busy');
    $row.find('.bsc-city-retry').remove();
    $('<button>', { type: 'button', class: 'bsc-city-retry', text: 'Reintentar cargar ciudades' })
      .on('click', () => $('#billing_state').trigger('change')).appendTo($row);
    showCheckoutNotice('No pudimos cargar las ciudades. Reintenta antes de pagar.', 'error');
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
        data: {
          action: 'bsc_reload_city_fields',
          billing_country: country,
          billing_state: state,
          nonce: bsc_ajax.nonce,
        },
        beforeSend: () => {
          isReloadingBillingCity = true;
          cityLoadFailed = false;
          $('#billing_city_field').attr('aria-busy', 'true').find('.bsc-city-retry').remove();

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
        error: (_xhr, statusText) => {
          if (statusText === 'abort' || requestSequence !== cityReloadSequence) {
            return;
          }

          cityError();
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
    $('#billing_city').attr('aria-label', 'Selecciona una ciudad');
    $('#billing_city option:first-child').text('Selecciona una ciudad');
  }

  function setupShippingToggle() {
    const $toggle = $('input[name="ship_to_different_address"]');
    const $shippingFields = $('.bsc__shipping-fields');

    $toggle.on('change', () =>
      $toggle.is(':checked') ? $shippingFields.slideDown() : $shippingFields.slideUp()
    );

    $toggle.trigger('change');
  }

  function init() {
    setupCityLoader();
    setupShippingToggle();
    updateCityPlaceholder();
    toggleShippingVisibility();
  }

  init();

  $(document.body).on('updated_checkout', function (_event, response) {
    toggleShippingVisibility();
    if (!response?.fragments?.['#bsc-review-summary'] && typeof refreshReviewSummary === 'function') {
      refreshReviewSummary();
    }
  });

  // Validate before WooCommerce handles submit, including keyboard submissions.
  const form = document.querySelector('form[name="checkout"]');
  if (!form) return;
  form.addEventListener('submit', function (event) {
    if (isReloadingBillingCity || cityLoadFailed) {
      event.preventDefault();
      event.stopImmediatePropagation();
      showCheckoutNotice(cityLoadFailed ? 'Reintenta cargar las ciudades antes de pagar.' : 'Espera a que carguen las ciudades.', 'error');
      const control = document.querySelector('.bsc-city-retry') || document.getElementById('billing_state');
      if (control) control.focus();
      return;
    }
    const $form = $(form);
    if (validateRequiredFields($form)) {
      event.preventDefault();
      event.stopImmediatePropagation();
      const first = $form.find('.has-error :input').first();
      const label = first.attr('aria-label') || first.attr('placeholder') || 'campo obligatorio';
      showCheckoutNotice('Revisa el campo «' + label + '».', 'error');
      scrollToFirstError($form);
    }
  }, true);
});
