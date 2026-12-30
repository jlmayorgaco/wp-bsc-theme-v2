(function () {
  'use strict';

  var cfg = window.bscCampaignLinks || {};

  function syncDestination(select) {
    document.querySelectorAll('[data-bsc-destination-panel]').forEach(function (panel) {
      panel.hidden = panel.getAttribute('data-bsc-destination-panel') !== select.value;
    });
  }

  var destination = document.querySelector('[data-bsc-destination]');
  if (destination) {
    syncDestination(destination);
    destination.addEventListener('change', function () {
      syncDestination(destination);
    });
  }

  // Product search: only available products come back from the server.
  var search = document.getElementById('bsc-campaign-product-search');
  var results = document.querySelector('[data-bsc-product-results]');
  var hidden = document.querySelector('input[name="destination_product"]');
  var selected = document.querySelector('[data-bsc-product-selected]');
  var timer = null;
  if (search && results && hidden && selected) {
    search.addEventListener('input', function () {
      window.clearTimeout(timer);
      var term = search.value.trim();
      if (term.length < 2) {
        results.textContent = '';
        return;
      }
      timer = window.setTimeout(function () {
        var url = cfg.ajaxUrl + '?action=bsc_campaign_product_search&nonce=' + encodeURIComponent(cfg.nonce) + '&q=' + encodeURIComponent(term);
        fetch(url, { credentials: 'same-origin' })
          .then(function (response) { return response.json(); })
          .then(function (payload) {
            results.textContent = '';
            var products = (payload && payload.data && payload.data.products) || [];
            if (!products.length) {
              var empty = document.createElement('li');
              empty.textContent = 'Sin productos disponibles con ese nombre.';
              results.appendChild(empty);
              return;
            }
            products.forEach(function (product) {
              var item = document.createElement('li');
              var button = document.createElement('button');
              button.type = 'button';
              button.className = 'button-link';
              button.textContent = product.title;
              button.addEventListener('click', function () {
                hidden.value = String(product.id);
                selected.textContent = 'Producto elegido: ' + product.title;
                results.textContent = '';
              });
              item.appendChild(button);
              results.appendChild(item);
            });
          });
      }, 250);
    });
  }

  document.querySelectorAll('[data-bsc-copy]').forEach(function (button) {
    button.addEventListener('click', function () {
      var input = document.getElementById(button.getAttribute('data-bsc-copy'));
      if (!input) return;
      var original = button.textContent;
      var done = function () {
        button.textContent = 'Copiado';
        window.setTimeout(function () { button.textContent = original; }, 1500);
      };
      input.select();
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(input.value).then(done, function () { document.execCommand('copy'); done(); });
      } else {
        document.execCommand('copy');
        done();
      }
    });
  });
})();
