<?php
/**
 * Descriptor de las rutas del equipo, horarios y reparto (ADM11).
 *
 * Sin `handler`: las rutas quedan inertes hasta que el módulo las conecte con `Routes::bind()` usando
 * `AutoAssign` (roster, save_shift y save_settings). Contrato en docs/chat-bsc/contratos/ADM11.yaml.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

return array(
	array(
		'operation'  => 'Team_roster',
		'method'     => 'GET',
		'path'       => '/team',
		'capability' => 'bsc_chat_assign',
		'status'     => 200,
	),
	array(
		'operation'  => 'Team_shift',
		'method'     => 'POST',
		'path'       => '/team/shifts',
		'capability' => 'bsc_chat_assign',
		'status'     => 200,
		'body'       => array(
			'user_id'   => array(
				'type' => 'int',
				'min'  => 1,
				'max'  => 4294967295,
			),
			'timezone'  => array(
				'type' => 'string',
				'min'  => 1,
				'max'  => 48,
			),
			'available' => array(
				'type' => 'bool',
			),
			'windows'   => array(
				'type'  => 'list',
				'items' => 'string',
				'min'   => 0,
				'max'   => 28,
			),
		),
	),
	array(
		'operation'  => 'Team_settings',
		'method'     => 'POST',
		'path'       => '/team/settings',
		'capability' => 'bsc_chat_assign',
		'status'     => 200,
		'body'       => array(
			'auto_assign'      => array(
				'type' => 'bool',
			),
			'max_wait_seconds' => array(
				'type' => 'int',
				'min'  => 60,
				'max'  => 86400,
			),
		),
	),
);
