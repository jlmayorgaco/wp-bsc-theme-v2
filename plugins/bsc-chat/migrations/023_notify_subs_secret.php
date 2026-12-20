<?php
/**
 * Sobre cifrado de las suscripciones push (SEC05, hallazgo QA07-H01).
 *
 * Añade `notify_subs.secret`: el extremo, la clave pública y el secreto de autenticación de cada dispositivo viajan juntos,
 * cifrados con el contexto `notify:<persona>`. Las columnas `endpoint`, `client_key` y `auth_key` (NOT NULL, de la migración
 * 012) quedan vacías en las filas nuevas; `endpoint_hash` sigue siendo la clave de búsqueda y de baja. Las filas anteriores
 * se cifran con `NotifyStore::protect_legacy()` (mantenimiento y `install`) o al leerlas.
 *
 * Aditivo y compatible hacia atrás: la columna es NULL, el código anterior sigue insertando sin ella. Revertir: devolver el
 * código anterior; las filas con sobre tienen las columnas en claro vacías, así que antes habría que pedir a cada persona
 * que vuelva a registrar su dispositivo. No se borra nada.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) && 'cli' !== PHP_SAPI ) {
	exit;
}

return array(
	'@steps' => array(
		'notify_subs_secret' => array(
			'table'      => 'notify_subs',
			'add_column' => 'secret MEDIUMTEXT NULL',
		),
	),
);
