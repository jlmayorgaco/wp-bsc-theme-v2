<?php
/** Búsqueda de pedido exacto en el hilo autorizado (UX13). */
declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

return array(
	array(
		'operation' => 'Search_order',
		'method' => 'GET',
		'path' => '/threads/{thread_id}/search-order',
		'capability' => 'bsc_chat_orders',
		'status' => 200,
		'query' => array( 'query' ),
	),
);
