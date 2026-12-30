<?php
/**
 * Descriptor de las rutas de acciones internas extensibles (OPS06).
 *
 * Sin `handler`: las rutas quedan inertes hasta que el módulo las conecte con `ExtensionsController::bind()`. El
 * marcador `{action}` solo admite minúsculas y guion bajo y se compara con una lista cerrada: no elige clases. La
 * capacidad del descriptor es la base (`bsc_chat_read`); cada acción exige además la suya dentro del caso de uso.
 * Ninguna ruta ejecuta nada sin una vista previa firmada y una clave de solicitud. Contrato en
 * docs/chat-bsc/extensiones.openapi.yaml.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$marker = array( 'action' => '[a-z_]{1,24}' );

$fields = array(
	'reference' => array(
		'type' => 'string',
		'min'  => 1,
		'max'  => 64,
	),
	'quantity'  => array(
		'type'     => 'int',
		'min'      => 0,
		'max'      => 1000,
		'required' => false,
	),
	'option'    => array(
		'type'     => 'string',
		'min'      => 1,
		'max'      => 40,
		'required' => false,
	),
);

return array(
	array(
		'operation'  => 'Extensions_list',
		'method'     => 'GET',
		'path'       => '/extensions',
		'capability' => 'bsc_chat_read',
		'status'     => 200,
	),
	array(
		'operation'  => 'Extensions_preview',
		'method'     => 'POST',
		'path'       => '/extensions/{action}/preview',
		'capability' => 'bsc_chat_read',
		'status'     => 200,
		'markers'    => $marker,
		'body'       => $fields,
	),
	array(
		'operation'  => 'Extensions_confirm',
		'method'     => 'POST',
		'path'       => '/extensions/{action}/confirm',
		'capability' => 'bsc_chat_read',
		'status'     => 200,
		'markers'    => $marker,
		'body'       => $fields + array(
			'version' => array(
				'type' => 'int',
				'min'  => 0,
				'max'  => 4294967295,
			),
			'token'   => array(
				'type' => 'string',
				'min'  => 1,
				'max'  => 80,
			),
			'key'     => array(
				'type' => 'string',
				'min'  => 36,
				'max'  => 36,
			),
		),
	),
);
