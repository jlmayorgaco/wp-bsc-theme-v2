<?php
/**
 * Descriptor de las rutas de demanda perdida y objeciones (NEG09).
 *
 * Conectadas en OPS05 con `Http\DemandController`. Solo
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
		'handler'    => array(
			'class'  => 'BSC\Chat\Http\DemandController',
			'method' => 'lost',
		),
		'method'     => 'GET',
		'path'       => '/demand/lost',
		'capability' => 'bsc_chat_monitor',
		'status'     => 200,
		'query'      => array( 'channel' ) + $range,
	),
	array(
		'operation'  => 'Demand_objections',
		'handler'    => array(
			'class'  => 'BSC\Chat\Http\DemandController',
			'method' => 'objections',
		),
		'method'     => 'GET',
		'path'       => '/demand/objections',
		'capability' => 'bsc_chat_monitor',
		'status'     => 200,
		'query'      => $range,
	),
);
