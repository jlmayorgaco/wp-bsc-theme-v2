<?php
/**
 * Descriptor de las rutas públicas del chat web (WEB01).
 *
 * Las tres son públicas: sin sesión de WordPress ni capacidad. La guardia y el manejador son
 * `WebChatController`, que exige una sesión firmada en el cuerpo, aplica límite de frecuencia por
 * IP y por sesión y no atiende nada con el módulo o el canal apagados. Nunca llevan la sesión en la
 * URL. Contrato en docs/chat-bsc/contratos/WEB01.yaml.
 *
 * Quedan inertes hasta que el módulo resuelva `BSC\Chat\Http\WebChatController` (ver el plan de
 * conexión en docs/chat-bsc/evidencia/WEB01.md): mientras el resolvedor no la conozca, `Routes` rechaza
 * este archivo con su nombre y no registra ninguna ruta.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$controller = 'BSC\Chat\Http\WebChatController';
$session    = array(
	'type' => 'string',
	'min'  => 20,
	'max'  => 200,
);

return array(
	array(
		'operation' => 'Web_open',
		'method'    => 'POST',
		'path'      => '/web/sessions',
		'access'    => 'public',
		'guard'     => $controller,
		'status'    => 201,
		'body'      => array(
			'page' => array(
				'type' => 'string',
				'min'  => 1,
				'max'  => 200,
			),
		),
		'handler'   => array(
			'class'  => $controller,
			'method' => 'open',
		),
	),
	array(
		'operation' => 'Web_send',
		'method'    => 'POST',
		'path'      => '/web/messages',
		'access'    => 'public',
		'guard'     => $controller,
		'status'    => 202,
		'body'      => array(
			'session' => $session,
			'key'     => array(
				'type' => 'string',
				'min'  => 36,
				'max'  => 36,
			),
			'text'    => array(
				'type' => 'string',
				'min'  => 1,
				'max'  => 1000,
			),
		),
		'handler'   => array(
			'class'  => $controller,
			'method' => 'send',
		),
	),
	array(
		'operation' => 'Web_poll',
		'method'    => 'POST',
		'path'      => '/web/poll',
		'access'    => 'public',
		'guard'     => $controller,
		'status'    => 200,
		'body'      => array(
			'session' => $session,
			'after'   => array(
				'type'     => 'int',
				'min'      => 0,
				'max'      => 1000000000,
				'required' => false,
			),
		),
		'handler'   => array(
			'class'  => $controller,
			'method' => 'poll',
		),
	),
	array(
		'operation' => 'Web_contact',
		'method'    => 'POST',
		'path'      => '/web/contact',
		'access'    => 'public',
		'guard'     => $controller,
		'status'    => 200,
		'body'      => array(
			'session'         => $session,
			'action'          => array( 'type' => 'string', 'required' => true, 'min' => 4, 'max' => 8 ),
			'phone'           => array( 'type' => 'string', 'required' => false, 'min' => 10, 'max' => 24 ),
			'preference'      => array( 'type' => 'string', 'required' => false, 'min' => 4, 'max' => 8 ),
			'consent'         => array( 'type' => 'bool', 'required' => false ),
			'consent_version' => array( 'type' => 'string', 'required' => false, 'min' => 1, 'max' => 64 ),
			'consent_hash'    => array( 'type' => 'string', 'required' => false, 'min' => 64, 'max' => 64 ),
		),
		'handler'   => array( 'class' => $controller, 'method' => 'contact' ),
	),
	array(
		'operation' => 'Web_continue',
		'method'    => 'POST',
		'path'      => '/web/continue',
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
		),
		'handler'   => array(
			'class'  => $controller,
			'method' => 'continue',
		),
	),
);
