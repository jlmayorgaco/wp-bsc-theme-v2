<?php
/**
 * Descriptor de las rutas de avisos al equipo (ADM12, conectadas por OPS07).
 *
 * Cada persona gestiona solo sus propias preferencias y dispositivos. Las conecta NotifyController::bind() desde Module. Contrato en
 * docs/chat-bsc/contratos/OPS07.yaml.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

return array(
	array(
		'operation'  => 'Notify_status',
		'method'     => 'GET',
		'path'       => '/notify',
		'capability' => 'bsc_chat_read',
		'status'     => 200,
	),
	array(
		'operation'  => 'Notify_preferences',
		'method'     => 'POST',
		'path'       => '/notify/preferences',
		'capability' => 'bsc_chat_read',
		'status'     => 200,
		'body'       => array(
			'enabled' => array(
				'type' => 'bool',
			),
			'push'    => array(
				'type' => 'bool',
			),
			'mail'    => array(
				'type' => 'bool',
			),
		),
	),
	array(
		'operation'  => 'Notify_subscribe',
		'method'     => 'POST',
		'path'       => '/notify/subscriptions',
		'capability' => 'bsc_chat_read',
		'status'     => 200,
		'body'       => array(
			'endpoint' => array(
				'type' => 'string',
				'min'  => 10,
				'max'  => 1000,
			),
			'p256dh'   => array(
				'type' => 'string',
				'min'  => 1,
				'max'  => 200,
			),
			'auth'     => array(
				'type' => 'string',
				'min'  => 1,
				'max'  => 100,
			),
		),
	),
	array(
		'operation'  => 'Notify_unsubscribe',
		'method'     => 'POST',
		'path'       => '/notify/subscriptions/delete',
		'capability' => 'bsc_chat_read',
		'status'     => 200,
		'body'       => array(
			'endpoint' => array(
				'type' => 'string',
				'min'  => 10,
				'max'  => 1000,
			),
		),
	),
);
