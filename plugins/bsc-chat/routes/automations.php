<?php
/**
 * Descriptor de las rutas de automatizaciones (ADM08).
 *
 * Sin `handler`: las rutas quedan inertes hasta que el módulo cree el controlador sobre `AutomationQueries` y lo conecte (plan en
 * docs/chat-bsc/evidencia/ADM08.md). Leer usa `bsc_chat_followup`; cambiar el interruptor, la espera o la plantilla usa
 * `bsc_chat_configure`. Ninguna ruta recibe ni devuelve datos de una persona. Contrato en docs/chat-bsc/contratos/ADM08.yaml.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

return array(
	array(
		'operation'  => 'Automations_list',
		'method'     => 'GET',
		'path'       => '/automations',
		'capability' => 'bsc_chat_followup',
		'status'     => 200,
	),
	array(
		'operation'  => 'Automations_update',
		'method'     => 'PUT',
		'path'       => '/automations/{automation_key}',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
		'body'       => array(
			'version'       => array(
				'type' => 'int',
				'min'  => 1,
				'max'  => 4294967295,
			),
			'enabled'       => array(
				'type'     => 'bool',
				'required' => false,
			),
			'delay_minutes' => array(
				'type'     => 'int',
				'min'      => 15,
				'max'      => 129600,
				'required' => false,
			),
			'template_name' => array(
				'type'     => 'string',
				'min'      => 1,
				'max'      => 128,
				'required' => false,
			),
		),
	),
);
