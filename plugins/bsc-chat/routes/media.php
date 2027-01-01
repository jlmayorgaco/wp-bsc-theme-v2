<?php
/**
 * Descriptor de la vista protegida de una foto (IA33).
 *
 * Privada, de lectura y sin recibos de repetición: los bytes nunca se guardan como respuesta de un comando.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

return array(
	array(
		'operation'  => 'Media_view',
		'method'     => 'GET',
		'path'       => '/threads/{thread_id}/media/{event}',
		'markers'    => array( 'event' => '[0-9a-f-]{36}' ),
		'capability' => 'bsc_chat_reply',
		'query'      => array(
			'purpose' => array(
				'type'   => 'enum',
				'values' => array( 'atencion' ),
			),
		),
		'status'     => 200,
		'handler'    => array(
			'class'  => 'BSC\Chat\Http\MediaViewController',
			'method' => 'show',
		),
	),
);
