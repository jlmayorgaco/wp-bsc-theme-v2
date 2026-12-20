<?php
/**
 * Descriptor de las rutas de reportes agregados (BI10, conectado en OPS05).
 *
 * Solo lectura sobre los hechos que asientan BI03 a BI08. `Reports_get` usa `bsc_chat_monitor`; la exportación CSV agregada usa
 * `bsc_chat_configure` y deja constancia de auditoría antes de entregar el archivo. El tipo (`campaigns`, `service`, `products`,
 * `hours`, `comments`) lo valida el controlador. Una ruta literal nueva bajo `/reports/` (p. ej. la de retención de BI12) debe
 * declararse en otro archivo que se lea antes por orden alfabético y no encajar en `{kind}`: ese marcador acepta de 4 a 9 letras.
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
);

return array(
	array(
		'operation'  => 'Reports_get',
		'method'     => 'GET',
		'path'       => '/reports/{kind}',
		'markers'    => array( 'kind' => '[a-z]{4,9}' ),
		'capability' => 'bsc_chat_monitor',
		'status'     => 200,
		'query'      => array( 'channel' ) + $range,
		'handler'    => array(
			'class'  => 'BSC\Chat\Http\ReportsController',
			'method' => 'get',
		),
	),
	array(
		'operation'  => 'Reports_export',
		'method'     => 'GET',
		'path'       => '/reports/{kind}/export',
		'markers'    => array( 'kind' => '[a-z]{4,9}' ),
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
		'query'      => array( 'channel' ) + $range,
		'handler'    => array(
			'class'  => 'BSC\Chat\Http\ReportsController',
			'method' => 'export',
		),
	),
);
