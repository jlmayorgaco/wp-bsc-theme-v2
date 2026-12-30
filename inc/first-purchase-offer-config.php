<?php
/**
 * DEM-05: reglas editables del descuento de primera compra.
 *
 * Este es el unico archivo que hay que tocar para cambiar la oferta.
 * El interruptor general vive en BSC > Configuracion
 * («Descuento de primera compra (pendiente de aprobación de la dueña)») y
 * esta apagado por defecto: mientras este apagado nada se muestra ni se crea.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

return array(
	// Porcentaje de descuento sobre la primera compra (1 a 100).
	'percent'      => 10,

	// Tope del descuento en pesos (COP). 0 = sin tope.
	// Se aplica reduciendo el porcentaje efectivo cuando el carrito es grande.
	'cap_cop'      => 50000,

	// Dias de vigencia del cupon desde que la persona se inscribe.
	'expiry_days'  => 15,

	// Subtotal minimo del carrito (COP) para usar el cupon. 0 = sin minimo.
	// Recomendacion: dejarlo en 0 para no restringir la compra.
	'min_subtotal' => 0,

	// Prefijo del codigo del cupon.
	'code_prefix'  => 'BIENVENIDA-',
);
