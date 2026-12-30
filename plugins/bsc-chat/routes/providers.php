<?php
/**
 * Descriptor de las rutas de claves de proveedores (ADM20).
 *
 * Sin `handler`: las rutas quedan inertes hasta que el módulo las conecte con `Routes::bind()` usando
 * `ProviderKeysController`. Todas piden `bsc_chat_configure` y, además, `manage_options` (lo comprueba el controlador).
 * Ninguna respuesta incluye el valor de una clave. Contrato en docs/chat-bsc/contratos/ADM20.yaml.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$confirm = array(
	'confirm' => array( 'type' => 'bool' ),
);

return array(
	array(
		'operation'  => 'Providers_status',
		'method'     => 'GET',
		'path'       => '/providers',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
	),
	array(
		'operation'  => 'Providers_save',
		'method'     => 'PUT',
		'path'       => '/providers/{provider}',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
		'markers'    => array( 'provider' => '[a-z_]{3,20}' ),
		'body'       => array(
			'value' => array(
				'type' => 'string',
				'min'  => 8,
				'max'  => 512,
			),
		),
	),
	array(
		'operation'  => 'Providers_delete',
		'method'     => 'DELETE',
		'path'       => '/providers/{provider}',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
		'markers'    => array( 'provider' => '[a-z_]{3,20}' ),
		'body'       => $confirm,
	),
	array(
		'operation'  => 'Providers_generate',
		'method'     => 'POST',
		'path'       => '/providers/encryption/generate',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
		'body'       => $confirm,
	),
);
