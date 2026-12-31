/** Rellena inicio y fin con la sugerencia elegida del calendario comercial. */
(function () {
  'use strict';
  document.addEventListener('change', function (event) {
    var select = event.target;
    if (select.id === 'bsc_offer_campaign') {
      var link = document.getElementById('bsc_offer_url');
      link.value = select.value;
      link.hidden = !select.value;
      return;
    }
    if (!select.matches || !select.matches('[data-bsc-offer-suggestion]')) return;
    var option = select.options[select.selectedIndex];
    var starts = document.getElementById('bsc_offer_starts_at');
    var ends = document.getElementById('bsc_offer_ends_at');
    if (!option || !option.value) return;
    if (starts) starts.value = option.getAttribute('data-starts') || '';
    if (ends) ends.value = option.getAttribute('data-ends') || '';
  });
})();
