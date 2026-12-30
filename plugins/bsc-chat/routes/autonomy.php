<?php
/**
 * Descriptor de las rutas de autonomía por intención y canal (ADM02).
 *
 * Sin `handler`: las rutas quedan inertes hasta que el módulo las conecte con `Routes::bind()` usando
 * `AutonomyController`. Todas piden `bsc_chat_configure`. El parámetro de consulta `via` es el canal
 * de los ejemplos: `channel` está reservado al contrato inicial (WhatsApp e Instagram). Contrato en
 * docs/chat-bsc/contratos/ADM02.yaml.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

return array(
	array(
		'operation'  => 'Autonomy_matrix',
		'method'     => 'GET',
		'path'       => '/autonomy',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
	),
	array(
		'operation'  => 'Autonomy_examples',
		'method'     => 'GET',
		'path'       => '/autonomy/examples',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
		'query'      => array(
			'intent' => array(
				'type' => 'string',
				'min'  => 1,
				'max'  => 32,
			),
			'via'    => array(
				'type' => 'string',
				'min'  => 1,
				'max'  => 12,
			),
		),
	),
	array(
		'operation'  => 'Autonomy_change',
		'method'     => 'POST',
		'path'       => '/autonomy/levels',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
		'body'       => array(
			'intent'    => array(
				'type' => 'string',
				'min'  => 1,
				'max'  => 32,
			),
			'channel'   => array(
				'type' => 'string',
				'min'  => 1,
				'max'  => 12,
			),
			'level'     => array(
				'type'   => 'enum',
				'values' => array( 'suggest', 'template', 'drafted' ),
			),
			'version'   => array(
				'type' => 'int',
				'min'  => 0,
				'max'  => 4294967295,
			),
			'confirmed' => array(
				'type' => 'bool',
			),
		),
	),
);
