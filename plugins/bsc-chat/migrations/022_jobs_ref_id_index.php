<?php
/**
 * Índice sobre `jobs.ref_id` (DB05, petición de QA04).
 *
 * Buscar trabajos por referencia (`CartStore`, `EventStore`, `FollowupStore`) recorría la tabla entera. Es el primer paso de
 * migración sobre una tabla existente: un solo KEY simple, que se crea sin bloquear escrituras y sin tocar filas ni claves.
 * Una tabla nueva ya nace con el índice; una tabla vieja lo recibe en `Schema::migrate()`. Hasta entonces el módulo sigue
 * funcionando con la forma anterior (`Schema::pending()` lo lista). Es aditivo: revertir es `DROP INDEX by_ref` y quitar este
 * archivo, sin pérdida de datos.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) && 'cli' !== PHP_SAPI ) {
	exit;
}

return array(
	'@steps' => array(
		'jobs_ref_id_index' => array(
			'table'     => 'jobs',
			'add_index' => 'KEY by_ref (ref_id)',
		),
	),
);
