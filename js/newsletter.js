/**
 * BSC Newsletter subscription form handler.
 * Requires: bsc_ajax (ajax_url, nonce) localized via wp_localize_script.
 */
(function ($) {
  'use strict';

  $(document).ready(function () {
    var $form   = $('#bsc-newsletter-form');
    if (!$form.length) return;

    var $email   = $('#bsc-newsletter-email');
    var $submit  = $('#bsc-newsletter-submit');
    var $error   = $('#bsc-newsletter-error');
    var $success = $('#bsc-newsletter-success');
    var $msg     = $('#bsc-newsletter-success-msg');

    $error.attr('role', 'alert');

    // El mensaje se muestra antes de escribirlo para que el lector de pantalla lo anuncie.
    function showError(message) {
      $error.show().text(message);
      $email.attr({ 'aria-invalid': 'true', 'aria-describedby': 'bsc-newsletter-error' }).trigger('focus');
    }

    $form.on('submit', function (e) {
      e.preventDefault();

      var email = $email.val().trim();
      $error.hide().text('');
      $email.removeAttr('aria-invalid aria-describedby');

      if (!email) {
        showError('Por favor ingresa tu correo electrónico.');
        return;
      }

      // Basic email format check before sending
      var emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
      if (!emailRegex.test(email)) {
        showError('Por favor ingresa un correo electrónico válido.');
        return;
      }

      $submit.prop('disabled', true).val('Enviando…');

      $.post(bsc_ajax.ajax_url, {
        action : 'bsc_newsletter_subscribe',
        email  : email,
        nonce  : bsc_ajax.nonce,
      })
      .done(function (res) {
        if (res && res.success) {
          $form.hide();
          $msg.text(res.data.message || '¡Suscripción exitosa!');
          $success.show();
          // El formulario desaparece: el foco pasa a la confirmación.
          $msg.attr('tabindex', '-1').trigger('focus');
        } else {
          var errMsg = (res && res.data && res.data.message)
            ? res.data.message
            : 'Hubo un error. Intenta nuevamente.';
          $submit.prop('disabled', false).val('¡Quiero Ser Parte !');
          showError(errMsg);
        }
      })
      .fail(function () {
        $submit.prop('disabled', false).val('¡Quiero Ser Parte !');
        showError('Error de conexión. Por favor intenta nuevamente.');
      });
    });
  });
})(jQuery);
