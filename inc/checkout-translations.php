<?php
/** Spanish fallback for storefronts without a WooCommerce language pack. */
defined( 'ABSPATH' ) || exit;

function bsc_use_storefront_spanish(): bool {
	if ( is_admin() && ! wp_doing_ajax() ) {
		return false;
	}
	$locale = get_locale();
	return 'en_US' === $locale || 'es' === $locale || str_starts_with( $locale, 'es_' );
}

function bsc_checkout_spanish_fallback( string $translation, string $text ): string {
	static $strings = array(
		'(estimated for %s)' => '(estimado para %s)',
		'&ldquo;%s&rdquo; has been removed from your cart' => 'Quitamos «%s» de tu bolsa',
		'%1$s ending in %2$s' => '%1$s que termina en %2$s',
		'A link to set a new password will be sent to your email address.' => 'Te enviaremos un enlace por correo para crear tu contraseña.',
		'Account pages' => 'Páginas de mi cuenta',
		'Add payment method' => 'Agregar medio de pago',
		'Additional information' => 'Información adicional',
		'Apply coupon' => 'Aplicar cupón',
		'Available downloads' => 'Descargas disponibles',
		'Available on backorder' => 'Disponible por encargo',
		'Billing address' => 'Dirección de facturación',
		'Browse products' => 'Ver productos',
		'Calculate shipping' => 'Calcular envío',
		'Cart totals' => 'Total de la bolsa',
		'Change address' => 'Cambiar dirección',
		'Checkout' => 'Finalizar compra',
		'City' => 'Ciudad',
		'City:' => 'Ciudad',
		'Click here to enter your code' => 'Ingresa aquí el código',
		'Country / region:' => 'País o región',
		'Coupon code' => 'Código del cupón',
		'Coupon:' => 'Cupón',
		'Date' => 'Fecha',
		'Email address' => 'Correo electrónico',
		'Enter a different address' => 'Ingresa otra dirección',
		'Enter your address to view shipping options.' => 'Ingresa tu dirección para ver las opciones de envío.',
		'Enter your coupon code' => 'Ingresa el código de tu cupón',
		'Have a coupon?' => '¿Tienes un cupón?',
		'Log in' => 'Iniciar sesión',
		'Login' => 'Iniciar sesión',
		'Lost your password?' => '¿Olvidaste tu contraseña?',
		'New payment methods can only be added during checkout. Please contact us if you require assistance.' => 'Puedes agregar un medio de pago al finalizar tu compra. Escríbenos si necesitas ayuda.',
		'No downloads available yet.' => 'Todavía no hay descargas disponibles.',
		'No products in the cart.' => 'Tu bolsa está vacía.',
		'No saved methods found.' => 'No tienes medios de pago guardados.',
		'No shipping options were found for %s.' => 'No encontramos opciones de envío para %s.',
		'Order' => 'Pedido',
		'Password' => 'Contraseña',
		'Payment methods' => 'Medios de pago',
		'Postcode / ZIP' => 'Código postal',
		'Postcode / ZIP:' => 'Código postal',
		'Price' => 'Precio',
		'Proceed to checkout' => 'Finalizar compra',
		'Product' => 'Producto',
		'Quantity' => 'Cantidad',
		'Recent orders' => 'Pedidos recientes',
		'Register' => 'Registrarme',
		'Remember me' => 'Recordarme',
		'Remove %s from cart' => 'Quitar %s de la bolsa',
		'Remove item' => 'Quitar producto',
		'required' => 'obligatorio',
		'Required' => 'Obligatorio',
		'Return to cart' => 'Volver a la bolsa',
		'Return to shop' => 'Volver a la tienda',
		'Select a country / region&hellip;' => 'Selecciona un país o región…',
		'Ship to a different address?' => '¿Enviar a otra dirección?',
		'Shipping' => 'Envío',
		'Shipping address' => 'Dirección de envío',
		'Shipping costs are calculated during checkout.' => 'Calculamos el costo de envío al finalizar la compra.',
		'Shipping options will be updated during checkout.' => 'Actualizaremos las opciones de envío al finalizar la compra.',
		'Shipping to %s.' => 'Envío a %s.',
		'State / County' => 'Departamento',
		'State / County:' => 'Departamento',
		'Status' => 'Estado',
		'Thank you. Your order has been received.' => 'Gracias por tu compra. Recibimos tu pedido.',
		'There are no shipping options available. Please ensure that your address has been entered correctly, or contact us if you need any help.' => 'No hay opciones de envío disponibles. Revisa la dirección o escríbenos si necesitas ayuda.',
		'There are some issues with the items in your cart. Please go back to the cart page and resolve these issues before checking out.' => 'Revisa los productos de tu bolsa antes de finalizar la compra.',
		'Thumbnail image' => 'Imagen del producto',
		'To view this page, you must either %1$slogin%2$s or verify the email address associated with the order.' => 'Para ver esta página, %1$sinicia sesión%2$s o verifica el correo electrónico del pedido.',
		'Update' => 'Actualizar',
		'Update cart' => 'Actualizar bolsa',
		'Username' => 'Nombre de usuario',
		'Username or email address' => 'Usuario o correo electrónico',
		'Verify' => 'Verificar',
		'We were unable to verify the email address you provided. Please try again.' => 'No pudimos verificar tu correo electrónico. Inténtalo de nuevo.',
		'You may be interested in&hellip;' => 'También te puede interesar…',
		'You must be logged in to checkout.' => 'Inicia sesión para finalizar la compra.',
		'Your order' => 'Tu pedido',
		'Select an option&hellip;' => 'Selecciona una opción…',
		'Select an option…' => 'Selecciona una opción…',
		'Select an option...' => 'Selecciona una opción…',
		'Select a state&hellip;' => 'Selecciona un departamento…',
		'Select a state / county&hellip;' => 'Selecciona un departamento…',
		'Select a country / region…' => 'Selecciona un país o región…',
		'Select a state / county…' => 'Selecciona un departamento…',
		'First name' => 'Nombre',
		'Last name' => 'Apellido',
		'Company name' => 'Empresa',
		'Country / Region' => 'País o región',
		'Street address' => 'Dirección',
		'House number and street name' => 'Calle y número',
		'Apartment, suite, unit, etc. (optional)' => 'Apartamento, interior u oficina (opcional)',
		'Town / City' => 'Ciudad o municipio',
		'Phone' => 'Teléfono',
		'(optional)' => '(opcional)',
		'optional' => 'opcional',
		'Order notes' => 'Notas del pedido',
		'Account username' => 'Usuario de la cuenta',
		'Create account password' => 'Crea una contraseña',
		'Order items could not be saved. Please try again.' => 'No pudimos guardar los productos del pedido. Inténtalo de nuevo.',
		'%s is not a valid postcode / ZIP.' => 'Revisa el código postal de %s.',
		'%s is not a valid phone number.' => 'Revisa el número de teléfono en %s.',
		'%s is not a valid email address.' => 'Revisa el correo electrónico en %s.',
		'%1$s is not valid. Please enter one of the following: %2$s' => 'Revisa %1$s. Elige una de estas opciones, %2$s.',
		'%s is a required field.' => 'El campo %s es obligatorio.',
		'Please read and accept the terms and conditions to proceed with your order.' => 'Lee y acepta los términos y condiciones para continuar con tu pedido.',
		'Please enter an address to continue.' => 'Ingresa una dirección para continuar.',
		'No shipping method has been selected. Please double check your address, or contact us if you need any help.' => 'Falta elegir el método de envío. Revisa tu dirección o escríbenos si necesitas ayuda.',
		'Invalid payment method.' => 'Elige un medio de pago válido.',
		'An account is already registered with your email address. <a href="#" class="showlogin">Please log in.</a>' => 'Ya existe una cuenta con este correo. <a href="#" class="showlogin">Inicia sesión.</a>',
		'Sorry, your session has expired. <a href="%s" class="wc-backward">Return to shop</a>' => 'Tu sesión venció. <a href="%s" class="wc-backward">Volver a la tienda</a>',
		'We were unable to process your order, please try again.' => 'No pudimos procesar tu pedido. Inténtalo de nuevo.',
		'Unable to create order.' => 'No pudimos crear el pedido.',
		'Place order' => 'Hacer pedido',
		'Pay for order' => 'Pagar pedido',
		'Order details' => 'Detalles del pedido',
		'Payment method:' => 'Medio de pago',
		'Order number:' => 'Número de pedido',
		'Billing %s' => '%s de facturación',
		'Shipping %s' => '%s de envío',
		'Coupon has been removed.' => 'Quitamos el cupón.',
		'Coupon code applied successfully.' => 'Aplicamos tu cupón.',
		'Please enter a coupon code.' => 'Ingresa el código del cupón.',
		'Your cart is currently empty.' => 'Tu bolsa está vacía.',
		'View cart' => 'Ver bolsa',
		'Add to cart' => 'Agregar a la bolsa',
		'Cart' => 'Bolsa',
		'Dashboard' => 'Inicio',
		'Orders' => 'Pedidos',
		'Downloads' => 'Descargas',
		'Addresses' => 'Direcciones',
		'Account details' => 'Datos de la cuenta',
		'Log out' => 'Cerrar sesión',
		'Edit' => 'Editar',
		'View' => 'Ver',
		'Pay' => 'Pagar',
		'Cancel' => 'Cancelar',
	);

	if ( $text !== $translation || ! isset( $strings[ $text ] ) || ! bsc_use_storefront_spanish() ) {
		return $translation;
	}
	return $strings[ $text ];
}
add_filter( 'gettext_woocommerce', 'bsc_checkout_spanish_fallback', 30, 2 );

/**
 * Field prefix in checkout errors, translated with a context that gettext_woocommerce skips.
 *
 * The billing form is the only address most customers see, so its errors use the field
 * label as written above the input. The alternative address keeps "de envío".
 */
function bsc_checkout_validation_prefix( string $translation, string $text, string $context ): string {
	$strings = array(
		'Billing %s'  => '%s',
		'Shipping %s' => '%s de envío',
	);
	if ( 'checkout-validation' !== $context || $text !== $translation || ! isset( $strings[ $text ] ) || ! bsc_use_storefront_spanish() ) {
		return $translation;
	}
	return $strings[ $text ];
}
add_filter( 'gettext_with_context_woocommerce', 'bsc_checkout_validation_prefix', 30, 3 );

function bsc_checkout_spanish_plural( string $translation, string $single, string $plural, $number ): string {
	if ( ( $translation !== $single && $translation !== $plural ) || ! bsc_use_storefront_spanish() ) {
		return $translation;
	}
	if ( '%1$s for %2$s item' === $single && '%1$s for %2$s items' === $plural ) {
		return 1 === (int) $number ? '%1$s por %2$s producto' : '%1$s por %2$s productos';
	}
	if ( '%s download remaining' === $single && '%s downloads remaining' === $plural ) {
		return 1 === (int) $number ? '%s descarga disponible' : '%s descargas disponibles';
	}
	return $translation;
}
add_filter( 'ngettext_woocommerce', 'bsc_checkout_spanish_plural', 30, 4 );
