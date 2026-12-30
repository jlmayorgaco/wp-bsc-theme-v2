(function () {
	'use strict';

	var config = window.bscIntentRoute || {};

	document.addEventListener('click', function (event) {
		var button = event.target.closest ? event.target.closest('[data-bsc-kit-add]') : null;
		if (!button || !config.ajax_url) {
			return;
		}

		var original = button.textContent;
		var body = new URLSearchParams();
		body.set('action', 'bsc_growth_add_products_to_cart');
		body.set('nonce', config.nonce || '');
		body.set('product_ids', button.getAttribute('data-bsc-kit-add'));
		button.disabled = true;

		fetch(config.ajax_url, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (response) { return response.json(); })
			.then(function (result) {
				button.textContent = result && result.success ? 'Agregado a la bolsa' : (result && result.data && result.data.message) || 'No pudimos agregar el kit';
				if (result && result.success && result.data && result.data.checkout_url) {
					window.location.href = result.data.cart_url || result.data.checkout_url;
				}
			})
			.catch(function () { button.textContent = 'No pudimos agregar el kit'; })
			.then(function () {
				button.disabled = false;
				window.setTimeout(function () { button.textContent = original; }, 3000);
			});
	});
})();
