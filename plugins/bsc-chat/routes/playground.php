<?php
/**
 * Descriptor de las rutas del campo de pruebas con explicación (ADM06).
 *
 * Sin `handler`: las rutas quedan inertes hasta que el módulo las conecte con `Routes::bind()` usando un controlador
 * que arme el turno con el transporte y el modelo simulados (ver docs/chat-bsc/evidencia/ADM06.md). Todas piden
 * `bsc_chat_configure`. Ninguna crea hilos, clientes, pedidos, reservas ni envíos, y ninguna llama a un proveedor real:
 * con `BSC_CHAT_SIMULATE` apagado `Playground_turn` responde 409. `Playground_save` es la única que escribe: agrega un
 * caso al corpus de IA21. Los topes del descriptor son los del dominio (`ExplainTurn::MAX_CASE_TEXT`) y las listas de
 * texto admiten hasta 128 caracteres por elemento, de ahí el recorte del historial. Contrato en
 * docs/chat-bsc/contratos/ADM06.yaml.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

return array(
	array(
		'operation'  => 'Playground_state',
		'method'     => 'GET',
		'path'       => '/playground',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
	),
	array(
		'operation'  => 'Playground_turn',
		'method'     => 'POST',
		'path'       => '/playground/turn',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
		'body'       => array(
			'text'        => array(
				'type' => 'string',
				'min'  => 1,
				'max'  => 600,
			),
			'channel'     => array(
				'type'   => 'enum',
				'values' => array( 'whatsapp', 'instagram', 'web' ),
			),
			'personality' => array(
				'type'   => 'enum',
				'values' => array( 'published', 'draft' ),
			),
			'guides'      => array(
				'type'   => 'enum',
				'values' => array( 'published', 'draft' ),
			),
			'history'     => array(
				'type'  => 'list',
				'items' => 'string',
				'min'   => 0,
				'max'   => 5,
			),
		),
	),
	array(
		'operation'  => 'Playground_save',
		'method'     => 'POST',
		'path'       => '/playground/cases',
		'capability' => 'bsc_chat_configure',
		'status'     => 201,
		'body'       => array(
			'text'         => array(
				'type' => 'string',
				'min'  => 1,
				'max'  => 600,
			),
			'channel'      => array(
				'type'   => 'enum',
				'values' => array( 'whatsapp', 'instagram', 'web' ),
			),
			'category'     => array(
				'type'   => 'enum',
				'values' => array( 'saludo', 'seguridad', 'traspaso', 'salud', 'reclamo', 'precio', 'venta', 'otro' ),
			),
			'expect_route' => array(
				'type'   => 'enum',
				'values' => array( 'reply', 'clarify', 'decline', 'handoff' ),
			),
			'critical'     => array( 'type' => 'bool' ),
		),
	),
);
