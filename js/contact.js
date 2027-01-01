(function ($) {
  'use strict';

  $(document).ready(function () {
    var $form = $('#bsc-contact-form');

    if (!$form.length || typeof bsc_ajax === 'undefined') {
      return;
    }

    var $submit = $('#bsc-contact-submit');
    var $notice = $('#bsc-contact-notice');

    // Visible antes de escribir: una región oculta no se anuncia de forma fiable.
    function showNotice(message, isSuccess) {
      $notice
        .removeClass('bsc__contact-notice--success bsc__contact-notice--error')
        .addClass(isSuccess ? 'bsc__contact-notice--success' : 'bsc__contact-notice--error')
        .attr('role', isSuccess ? 'status' : 'alert')
        .show()
        .text(message);
    }

    function markInvalid(field) {
      if (['name', 'email', 'message'].indexOf(field) === -1) {
        return;
      }
      $('#bsc-contact-' + field)
        .attr({ 'aria-invalid': 'true', 'aria-describedby': 'bsc-contact-notice' })
        .trigger('focus');
    }

    $('#bsc-contact-status').on('submit', function (event) {
      event.preventDefault();
      var $result = $(this).find('[role="status"]').text('Consultando…');
      var $button = $(this).find('button').prop('disabled', true);
      $.post(bsc_ajax.ajax_url, {
        action: 'bsc_contact_status',
        nonce: bsc_ajax.nonce,
        ref: $('#bsc-status-ref').val(),
        email: $('#bsc-status-email').val(),
      }).done(function (response) {
        $result.text(response?.data?.message || 'Revisa los datos e intenta de nuevo.');
      }).fail(function () {
        $result.text('No pudimos consultar. Espera un minuto y vuelve a intentarlo.');
      }).always(function () { $button.prop('disabled', false); });
    });

    $form.on('submit', function (event) {
      event.preventDefault();
      $notice.hide();
      $form.find('[aria-invalid]').removeAttr('aria-invalid aria-describedby');
      $submit.prop('disabled', true).text('Enviando…');

      $.post(bsc_ajax.ajax_url, {
        action: 'bsc_contact_form_submit',
        nonce: bsc_ajax.nonce,
        bsc_name: $('#bsc-contact-name').val(),
        bsc_email: $('#bsc-contact-email').val(),
        bsc_type: $('#bsc-contact-type').val(),
        bsc_message: $('#bsc-contact-message').val(),
      })
        .done(function (response) {
          if (response && response.success) {
            $('#bsc-status-ref').val(response.data.ref || '');
            $('#bsc-status-email').val($('#bsc-contact-email').val());
            $('#bsc-contact-status [role="status"]').empty();
            $form[0].reset();
            showNotice(response.data.message, true);
            return;
          }

          var message =
            response && response.data && response.data.message
              ? response.data.message
              : 'Error al enviar. Intenta nuevamente.';

          showNotice(message, false);
          markInvalid(response && response.data && response.data.field);
        })
        .fail(function () {
          showNotice('Error de conexión. Por favor intenta nuevamente.', false);
        })
        .always(function () {
          $submit.prop('disabled', false).text('Enviar mensaje');
        });
    });
  });
})(jQuery);
