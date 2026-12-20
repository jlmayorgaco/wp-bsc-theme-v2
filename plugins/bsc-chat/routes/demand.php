<?php
/**
 * Descriptor de las rutas de demanda perdida y objeciones (NEG09).
 *
 * Sin `handler`: las rutas quedan inertes hasta que el módulo las conecte (plan en docs/chat-bsc/evidencia/NEG09.md). Solo
 * lectura de agregados, con la capacidad de consulta de reportes. Ninguna respuesta lleva textos de clientes, hilos ni episodios.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$range = array(
	'from'  => array(
		'type' => 'string',
		'min'  => 10,
		'max'  => 10,
	),
	'until' => array(
		'type' => 'string',
		'min'  => 10,
		'max'  => 10,
	),
	'days'  => array(
		'type' => 'int',
		'min'  => 1,
		'max'  => 92,
	),
);

return array(
	array(
		'operation'  => 'Demand_lost',
		'method'     => 'GET',
		'path'       => '/demand/lost',
		'capability' => 'bsc_chat_monitor',
		'status'     => 200,
		'query'      => array( 'channel' ) + $range,
	),
	array(
		'operation'  => 'Demand_objections',
		'method'     => 'GET',
		'path'       => '/demand/objections',
		'capability' => 'bsc_chat_monitor',
		'status'     => 200,
		'query'      => $range,
	),
);
