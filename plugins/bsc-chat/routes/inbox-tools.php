<?php
/**
 * Descriptor de las rutas de productividad de la bandeja (CX06).
 *
 * Sin `handler`: las rutas quedan inertes hasta que el módulo las conecte con
 * `Routes::bind()` usando QuickReplies, Snooze y Tags. Contrato en
 * docs/chat-bsc/contratos/CX06.yaml.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$reply_marker = array( 'reply_id' => '[0-9a-f-]{36}' );

return array(
	array(
		'operation'  => 'QuickReplies_list',
		'method'     => 'GET',
		'path'       => '/quick-replies',
		'capability' => 'bsc_chat_reply',
		'status'     => 200,
		'query'      => array(
			'q' => array(
				'type' => 'string',
				'max'  => 33,
			),
		),
	),
	array(
		'operation'  => 'QuickReplies_save',
		'method'     => 'POST',
		'path'       => '/quick-replies',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
		'body'       => array(
			'shortcut' => array(
				'type' => 'string',
				'min'  => 2,
				'max'  => 33,
			),
			'body'     => array(
				'type' => 'string',
				'min'  => 1,
				'max'  => 1000,
			),
			'id'       => array(
				'type'     => 'string',
				'min'      => 36,
				'max'      => 36,
				'required' => false,
			),
			'version'  => array(
				'type'     => 'int',
				'min'      => 1,
				'max'      => 1000000,
				'required' => false,
			),
		),
	),
	array(
		'operation'  => 'QuickReplies_delete',
		'method'     => 'POST',
		'path'       => '/quick-replies/{reply_id}/delete',
		'markers'    => $reply_marker,
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
		'body'       => array(
			'confirm' => array(
				'type' => 'bool',
			),
		),
	),
	array(
		'operation'  => 'Inbox_snooze',
		'method'     => 'POST',
		'path'       => '/threads/{thread_id}/snooze',
		'capability' => 'bsc_chat_reply',
		'status'     => 200,
		'body'       => array(
			'until' => array(
				'type' => 'int',
				'min'  => 1,
				'max'  => 4102444800,
			),
		),
	),
	array(
		'operation'  => 'Inbox_unsnooze',
		'method'     => 'POST',
		'path'       => '/threads/{thread_id}/unsnooze',
		'capability' => 'bsc_chat_reply',
		'status'     => 200,
		'body'       => array(
			'confirm' => array(
				'type' => 'bool',
			),
		),
	),
	array(
		'operation'  => 'Inbox_tag',
		'method'     => 'POST',
		'path'       => '/threads/{thread_id}/tags',
		'capability' => 'bsc_chat_reply',
		'status'     => 200,
		'body'       => array(
			'action' => array(
				'type'   => 'enum',
				'values' => array( 'add', 'remove' ),
			),
			'tag'    => array(
				'type' => 'string',
				'min'  => 1,
				'max'  => 40,
			),
		),
	),
	array(
		'operation'  => 'Attachments_product',
		'method'     => 'GET',
		'path'       => '/attachments/product',
		'capability' => 'bsc_chat_reply',
		'status'     => 200,
		'query'      => array(
			'product_id'   => array(
				'type' => 'int',
				'min'  => 1,
				'max'  => 4294967295,
			),
			'variation_id' => array(
				'type' => 'int',
				'min'  => 1,
				'max'  => 4294967295,
			),
		),
	),
	array(
		'operation'  => 'Attachments_coupon',
		'method'     => 'GET',
		'path'       => '/attachments/coupon',
		'capability' => 'bsc_chat_reply',
		'status'     => 200,
		'query'      => array(
			'code' => array(
				'type' => 'string',
				'max'  => 40,
			),
		),
	),
	array(
		'operation'  => 'Filters_list',
		'method'     => 'GET',
		'path'       => '/filters',
		'capability' => 'bsc_chat_read',
		'status'     => 200,
	),
	array(
		'operation'  => 'Filters_save',
		'method'     => 'POST',
		'path'       => '/filters',
		'capability' => 'bsc_chat_read',
		'status'     => 200,
		'body'       => array(
			'name'  => array(
				'type' => 'string',
				'min'  => 1,
				'max'  => 40,
			),
			'state' => array(
				'type'     => 'enum',
				'values'   => array( 'bot', 'waiting', 'human', 'resolved' ),
				'required' => false,
			),
			'tag'   => array(
				'type'     => 'string',
				'min'      => 1,
				'max'      => 40,
				'required' => false,
			),
			'mine'  => array(
				'type'     => 'bool',
				'required' => false,
			),
			'query' => array(
				'type'     => 'string',
				'min'      => 1,
				'max'      => 80,
				'required' => false,
			),
		),
	),
	array(
		'operation'  => 'Filters_delete',
		'method'     => 'POST',
		'path'       => '/filters/delete',
		'capability' => 'bsc_chat_read',
		'status'     => 200,
		'body'       => array(
			'name' => array(
				'type' => 'string',
				'min'  => 1,
				'max'  => 40,
			),
		),
	),
);
