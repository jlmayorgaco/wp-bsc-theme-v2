/**
 * DEM-05: invitacion de primera compra (solo se carga con el interruptor encendido).
 * Usa bsc_ajax (ajax_url, nonce) y el mismo endpoint de la Newsletter.
 */
(function ($) {
  'use strict';

  var STORE_KEY = 'bsc_fpo_dismissed_until';
  var DAYS = 30;

  function dismissedUntil() {
    try { return parseInt(window.localStorage.getItem(STORE_KEY), 10) || 0; } catch (e) { return 0; }
  }

  $(function () {
    var $bar = $('[data-bsc-fpo-bar]');
    if ($bar.length && dismissedUntil() < Date.now()) {
      $bar.prop('hidden', false);
    }

    $bar.on('click', '[data-bsc-fpo-dismiss]', function () {
      $bar.prop('hidden', true);
      try { window.localStorage.setItem(STORE_KEY, String(Date.now() + DAYS * 86400000)); } catch (e) { /* sin almacenamiento */ }
    });

    $bar.on('click', '[data-bsc-fpo-go]', function (e) {
      var $email = $('#bsc-fpo-email');
      if (!$email.length) return;
      e.preventDefault();
      $email[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
      $email.trigger('focus');
    });

    var $form = $('[data-bsc-fpo-form]');
    if (!$form.length || typeof bsc_ajax === 'undefined') return;

    var $feedback = $form.find('[data-bsc-fpo-feedback]');
    var $submit = $form.find('button[type="submit"]');

    function say(text, isError) {
      $feedback.toggleClass('bsc-fpo__feedback--error', !!isError).text(text);
    }

    $form.on('submit', function (e) {
      e.preventDefault();
      var email = $.trim($form.find('input[name="email"]').val());
      if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
        say('Escribe un correo válido.', true);
        return;
      }
      if (!$form.find('input[name="bsc_fpo_consent"]').is(':checked')) {
        say('Marca la casilla de autorización para recibir tu cupón.', true);
        return;
      }
      $submit.prop('disabled', true);
      say('Enviando…', false);

      $.post(bsc_ajax.ajax_url, {
        action: 'bsc_newsletter_subscribe',
        nonce: bsc_ajax.nonce,
        email: email,
        bsc_first_purchase_offer: 1,
        bsc_fpo_consent: 1
      }).done(function (res) {
        if (res && res.success) {
          say(res.data.message || 'Listo.', false);
          $form.addClass('bsc-fpo__form--done').find('input').prop('disabled', true);
        } else {
          say((res && res.data && res.data.message) || 'Hubo un error. Inténtalo de nuevo.', true);
          $submit.prop('disabled', false);
        }
      }).fail(function () {
        say('No pudimos conectar. Inténtalo de nuevo.', true);
        $submit.prop('disabled', false);
      });
    });
  });
})(jQuery);
