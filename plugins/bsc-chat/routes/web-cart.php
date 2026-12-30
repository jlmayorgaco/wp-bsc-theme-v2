<?php
/**
 * Descriptor de las rutas públicas de contexto de página y carrito del chat web (WEB03).
 *
 * Las cuatro son públicas: sin sesión de WordPress ni capacidad. La guardia y el manejador son
 * `WebCartController`: exige la sesión firmada del chat (WEB01) en el cuerpo, un origen del propio sitio,
 * límite de frecuencia por IP y por sesión, y no atiende nada con el módulo o el canal web apagados. El carrito
 * es el de la sesión de WooCommerce de la petición (su cookie); el cuerpo no puede nombrar uno. Contrato en
 * docs/chat-bsc/contratos/WEB03.yaml.
 *
 * Quedan inertes hasta que el módulo resuelva `BSC\Chat\Http\WebCartController` (ver el plan de conexión en
 * docs/chat-bsc/evidencia/WEB03.md): mientras el resolvedor no la conozca, `Routes` rechaza este archivo con su
 * nombre y no registra ninguna ruta.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$controller = 'BSC\Chat\Http\WebCartController';
$session    = array(
	'type' => 'string',
	'min'  => 20,
	'max'  => 200,
);
$product    = array(
	'type' => 'int',
	'min'  => 1,
	'max'  => 2147483647,
);
$line       = array(
	'product_id'   => $product,
	'variation_id' => array(
		'type'     => 'int',
		'min'      => 1,
		'max'      => 2147483647,
		'required' => false,
	),
	'variant_key'  => array(
		'type'     => 'string',
		'min'      => 1,
		'max'      => 128,
		'required' => false,
	),
	'quantity'     => array(
		'type'     => 'int',
		'min'      => 1,
		'max'      => 5,
		'required' => false,
	),
);

return array(
	array(
		'operation' => 'Web_context',
		'method'    => 'POST',
		'path'      => '/web/context',
		'access'    => 'public',
		'guard'     => $controller,
		'status'    => 200,
		'body'      => array(
			'session' => $session,
			'kind'    => array(
				'type'   => 'enum',
				'values' => array( 'product', 'category' ),
			),
			'id'      => $product,
		),
		'handler'   => array(
			'class'  => $controller,
			'method' => 'context',
		),
	),
	array(
		'operation' => 'Web_cartOffer',
		'method'    => 'POST',
		'path'      => '/web/cart/offer',
		'access'    => 'public',
		'guard'     => $controller,
		'status'    => 200,
		'body'      => array( 'session' => $session ) + $line,
		'handler'   => array(
			'class'  => $controller,
			'method' => 'offer',
		),
	),
	array(
		'operation' => 'Web_cartAdd',
		'method'    => 'POST',
		'path'      => '/web/cart/items',
		'access'    => 'public',
		'guard'     => $controller,
		'status'    => 200,
		'body'      => array(
			'session'     => $session,
			'key'         => array(
				'type' => 'string',
				'min'  => 36,
				'max'  => 36,
			),
			'ticket'      => array(
				'type' => 'string',
				'min'  => 1,
				'max'  => 100,
			),
			'confirm'     => array( 'type' => 'bool' ),
			'price_cents' => array(
				'type' => 'int',
				'min'  => 1,
				'max'  => 100000000000,
			),
		) + $line,
		'handler'   => array(
			'class'  => $controller,
			'method' => 'add',
		),
	),
	array(
		'operation' => 'Web_nudge',
		'method'    => 'POST',
		'path'      => '/web/nudge',
		'access'    => 'public',
		'guard'     => $controller,
		'status'    => 200,
		'body'      => array(
			'page'   => array(
				'type'   => 'enum',
				'values' => array( 'product', 'category', 'home', 'other' ),
			),
			'signal' => array(
				'type'   => 'enum',
				'values' => array( 'settled', 'dwell' ),
			),
		),
		'handler'   => array(
			'class'  => $controller,
			'method' => 'nudge',
		),
	),
	array(
		'operation' => 'Web_cartCheckout',
		'method'    => 'POST',
		'path'      => '/web/cart/checkout',
		'access'    => 'public',
		'guard'     => $controller,
		'status'    => 200,
		'body'      => array(
			'session' => $session,
			'confirm' => array(
				'type'     => 'bool',
				'required' => false,
			),
			'key'     => array(
				'type'     => 'string',
				'min'      => 36,
				'max'      => 36,
				'required' => false,
			),
			'after'   => array(
				'type'     => 'int',
				'min'      => 0,
				'max'      => 1000000000,
				'required' => false,
			),
		),
		'handler'   => array(
			'class'  => $controller,
			'method' => 'checkout',
		),
	),
);
