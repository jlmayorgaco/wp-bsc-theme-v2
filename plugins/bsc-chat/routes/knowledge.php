<?php
/**
 * Descriptor de las rutas de la base de conocimiento (IA13).
 *
 * Sin `handler`: las rutas quedan inertes hasta que el módulo las conecte con `Routes::bind()` usando
 * `KnowledgeController`. Lectura con `bsc_chat_read`, escritura con `bsc_chat_configure`. Contrato en
 * docs/chat-bsc/contratos/IA13.yaml.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$topics = array( 'envios', 'devoluciones', 'bubble_points', 'pagos', 'talleres', 'producto' );

$gap_field = array(
	'type'     => 'int',
	'min'      => 0,
	'max'      => 4294967295,
	'required' => false,
);

$entry_fields = array(
	'topic'       => array(
		'type'   => 'enum',
		'values' => $topics,
	),
	'title'       => array(
		'type' => 'string',
		'min'  => 1,
		'max'  => 400,
	),
	'body'        => array(
		'type' => 'string',
		'min'  => 1,
		'max'  => 4000,
	),
	'source'      => array(
		'type' => 'string',
		'min'  => 0,
		'max'  => 600,
	),
	'status'      => array(
		'type'   => 'enum',
		'values' => array( 'draft', 'published' ),
	),
	'valid_from'  => array(
		'type' => 'string',
		'min'  => 0,
		'max'  => 10,
	),
	'valid_until' => array(
		'type' => 'string',
		'min'  => 0,
		'max'  => 10,
	),
	'gap'         => $gap_field,
);

return array(
	array(
		'operation'  => 'Knowledge_list',
		'method'     => 'GET',
		'path'       => '/knowledge',
		'capability' => 'bsc_chat_read',
		'status'     => 200,
		'query'      => array(
			'cursor',
			'limit',
			'topic' => array(
				'type'   => 'enum',
				'values' => $topics,
			),
			'stage' => array(
				'type'   => 'enum',
				'values' => array( 'draft', 'published', 'live', 'expired' ),
			),
		),
	),
	array(
		'operation'  => 'Knowledge_answer',
		'method'     => 'GET',
		'path'       => '/knowledge/answer',
		'capability' => 'bsc_chat_read',
		'status'     => 200,
		'query'      => array(
			'question' => array(
				'type' => 'string',
				'min'  => 1,
				'max'  => 500,
			),
			'topic'    => array(
				'type'   => 'enum',
				'values' => $topics,
			),
		),
	),
	array(
		'operation'  => 'Knowledge_gaps',
		'method'     => 'GET',
		'path'       => '/knowledge/unanswered',
		'capability' => 'bsc_chat_read',
		'status'     => 200,
		'query'      => array(
			'cursor',
			'limit',
			'gap_state' => array(
				'type'   => 'enum',
				'values' => array( 'open', 'resolved', 'dismissed', 'all' ),
			),
		),
	),
	array(
		'operation'  => 'Knowledge_get',
		'method'     => 'GET',
		'path'       => '/knowledge/{entry_id}',
		'capability' => 'bsc_chat_read',
		'status'     => 200,
		'markers'    => array( 'entry_id' => '[0-9]{1,12}' ),
	),
	array(
		'operation'  => 'Knowledge_create',
		'method'     => 'POST',
		'path'       => '/knowledge',
		'capability' => 'bsc_chat_configure',
		'status'     => 201,
		'body'       => $entry_fields,
	),
	array(
		'operation'  => 'Knowledge_update',
		'method'     => 'POST',
		'path'       => '/knowledge/{entry_id}',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
		'markers'    => array( 'entry_id' => '[0-9]{1,12}' ),
		'body'       => $entry_fields + array(
			'version' => array(
				'type' => 'int',
				'min'  => 1,
				'max'  => 4294967295,
			),
		),
	),
	array(
		'operation'  => 'Knowledge_delete',
		'method'     => 'DELETE',
		'path'       => '/knowledge/{entry_id}',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
		'markers'    => array( 'entry_id' => '[0-9]{1,12}' ),
		'body'       => array(
			'version' => array(
				'type' => 'int',
				'min'  => 1,
				'max'  => 4294967295,
			),
		),
	),
	array(
		'operation'  => 'Knowledge_close',
		'method'     => 'POST',
		'path'       => '/knowledge/unanswered/{gap_id}',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
		'markers'    => array( 'gap_id' => '[0-9]{1,12}' ),
		'body'       => array(
			'state'    => array(
				'type'   => 'enum',
				'values' => array( 'open', 'resolved', 'dismissed' ),
			),
			'entry_id' => array(
				'type'     => 'int',
				'min'      => 0,
				'max'      => 4294967295,
				'required' => false,
			),
		),
	),
);
