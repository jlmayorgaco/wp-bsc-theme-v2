(function ($) {
  'use strict';

  $(document).ready(function () {
    var $form = $('#bc-creator-form');

    if (!$form.length || typeof bsc_ajax === 'undefined') {
      return;
    }

    var $button = $('#bc-form-submit');
    var $error = $('#bc-form-error');
    var $success = $('#bc-form-success');
    var $successMessage = $('#bc-form-success-msg');
    var socialLinkRules = {
      instagram: {
        host: 'instagram.com',
        message: 'Por favor ingresa un link válido de Instagram.',
      },
      tiktok: {
        host: 'tiktok.com',
        message: 'Por favor ingresa un link válido de TikTok.',
      },
    };

    function isPlatformUrl(value, expectedHost) {
      var parsedUrl;
      var host;

      try {
        parsedUrl = new URL(value);
      } catch (error) {
        return false;
      }

      host = parsedUrl.hostname.toLowerCase();

      return (
        (parsedUrl.protocol === 'https:' || parsedUrl.protocol === 'http:') &&
        (host === expectedHost || host.slice(-expectedHost.length - 1) === '.' + expectedHost)
      );
    }

    // El mensaje se muestra antes de escribirlo para que el lector de pantalla lo anuncie.
    function showError(message, $field) {
      $error.show().text(message);
      if ($field && $field.length) {
        $field.attr({ 'aria-invalid': 'true', 'aria-describedby': 'bc-form-error' }).trigger('focus');
      }
    }

    $form.on('submit', function (event) {
      event.preventDefault();
      $error.hide().text('');
      $form.find('[aria-invalid]').removeAttr('aria-invalid aria-describedby');

      var fields = {
        nombre: $('#bc-name').val().trim(),
        email: $('#bc-email').val().trim(),
        instagram: $('#bc-instagram').val().trim(),
        tiktok: $('#bc-tiktok').val().trim(),
        mensaje: $('#bc-message').val().trim(),
      };
      var $firstEmptyField = $form
        .find('input[required], textarea[required]')
        .filter(function () {
          return !$(this).val().trim();
        })
        .first();

      if ($firstEmptyField.length) {
        showError('Por favor completa todos los campos requeridos.', $firstEmptyField);
        return;
      }

      if (!isPlatformUrl(fields.instagram, socialLinkRules.instagram.host)) {
        showError(socialLinkRules.instagram.message, $('#bc-instagram'));
        return;
      }

      if (!isPlatformUrl(fields.tiktok, socialLinkRules.tiktok.host)) {
        showError(socialLinkRules.tiktok.message, $('#bc-tiktok'));
        return;
      }

      $button.prop('disabled', true).text('Enviando...');

      $.post(bsc_ajax.ajax_url, {
        action: 'bsc_creator_apply',
        nonce: bsc_ajax.nonce,
        nombre: fields.nombre,
        email: fields.email,
        instagram: fields.instagram,
        tiktok: fields.tiktok,
        mensaje: fields.mensaje,
      })
        .done(function (response) {
          if (response && response.success) {
            $form.hide();
            $successMessage.text(response.data.message);
            $success.show();
            // El formulario desaparece: el foco pasa a la confirmación.
            $successMessage.attr('tabindex', '-1').trigger('focus');
            return;
          }

          var data = (response && response.data) || {};
          $button.prop('disabled', false).text('Enviar solicitud');
          showError(
            data.message || 'Hubo un error. Intenta nuevamente.',
            data.field ? $form.find('[name="' + data.field + '"]') : null
          );
        })
        .fail(function () {
          $button.prop('disabled', false).text('Enviar solicitud');
          showError('Error de conexión. Por favor intenta nuevamente.');
        });
    });
  });
})(jQuery);
