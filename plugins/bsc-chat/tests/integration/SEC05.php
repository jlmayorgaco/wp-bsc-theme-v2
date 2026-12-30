<?php
/**
 * SEC05: privacidad de las suscripciones push y permiso antes que objeto.
 *
 * Reutiliza el arranque real de QA07 (módulo, rutas, base desechable y matriz de roles) y le suma escenarios propios, que se
 * ejecutan en ambos órdenes. La matriz de QA07 ya no admite los hallazgos H01 ni H02.
 *
 * Comprueba:
 * - sin la capacidad de la ruta, la respuesta es la misma con un hilo existente o inexistente y con un cuerpo válido o inválido;
 * - las rutas de configuración del asistente exigen configurar, con cuerpo válido o inválido;
 * - la suscripción push se guarda cifrada: ninguna columna lleva el extremo ni las claves centinela, ni tampoco los registros;
 * - el sobre está atado a la persona, una baja no se deshace con el reintento de la misma petición y borrar la persona borra
 *   sus dispositivos;
 * - las filas guardadas en claro antes de SEC05 se cifran, sin repetir ni perder nada, y sin clave no se guarda nada.
 *
 * Datos sintéticos y base desechable. Sin red.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

use BSC\Chat\Infrastructure\Db\NotifyStore;

/** Misma respuesta: código, estado, mensaje y datos, sin contar la referencia de la petición. */
function sec05_same_response( mixed $a, mixed $b, string $label ): void {
	qa07_check( $a instanceof WP_Error && $b instanceof WP_Error, $label . ': ambas respuestas deben ser error, llegó ' . qa07_label( $a ) . ' y ' . qa07_label( $b ) );
	qa07_check(
		$a->code === $b->code && $a->message === $b->message && array_diff_key( $a->data, array( 'request_id' => 1 ) ) === array_diff_key( $b->data, array( 'request_id' => 1 ) ),
		$label . ': las respuestas se distinguen: ' . qa07_label( $a ) . ' frente a ' . qa07_label( $b )
	);
}

/** Texto de todas las columnas de las suscripciones, para buscar valores centinela. */
function sec05_dump(): string {
	$rows = $GLOBALS['wpdb']->get_results( 'SELECT user_id, HEX(endpoint_hash) AS h, endpoint, client_key, auth_key, secret FROM `' . qa07_table( 'notify_subs' ) . '`', ARRAY_A );
	return (string) json_encode( $rows );
}

/** Almacén como el del módulo: con el cifrado real de la prueba. */
function sec05_store(): NotifyStore {
	return new NotifyStore( $GLOBALS['wpdb'], BSC\Chat\Module::encryption() );
}

$GLOBALS['sec05_passed']    = 0;
$GLOBALS['sec05_scenarios'] = array(
	// Sin capacidad: el permiso va antes que el hilo, el cuerpo y la configuración.
	'sec05_permiso_antes_que_objeto' => static function (): void {
		$get     = array( 'operation' => 'Inbox_get', 'method' => 'GET', 'path' => '/threads/{thread_id}' );
		$create  = array( 'operation' => 'Knowledge_create', 'method' => 'POST', 'path' => '/knowledge' );
		$real    = qa07_thread( 'sec05-real', 'Hola', QA07_USER['asesora'] );
		$ghost   = qa07_uuid();
		$nobody  = QA07_USER['cliente'];
		$bare    = qa07_user_with( array() );
		foreach ( array( 'cliente' => $nobody, 'sin capacidades' => $bare ) as $label => $user ) {
			foreach ( array( false, true ) as $run ) {
				$on_real  = qa07_call( $get, $user, 'valid', null, array(), array( 'thread_id' => $real ), $run );
				$on_ghost = qa07_call( $get, $user, 'valid', null, array(), array( 'thread_id' => $ghost ), $run );
				qa07_error( $on_real, 'forbidden', 403, 'GET de un hilo real · ' . $label );
				sec05_same_response( $on_real, $on_ghost, 'GET real o inexistente · ' . $label );
				$valid   = qa07_call( $create, $user, 'valid', qa07_body( $create ), array(), array(), $run );
				$invalid = qa07_call( $create, $user, 'valid', array( 'tema' => 1 ), array(), array(), $run );
				qa07_error( $valid, 'forbidden', 403, 'POST de conocimiento con cuerpo válido · ' . $label );
				sec05_same_response( $valid, $invalid, 'POST de conocimiento válido o inválido · ' . $label );
			}
		}
		// Quien sí puede leer un hilo existente sigue entrando, y uno inexistente da 404: el permiso no oculta lo demás.
		qa07_ok( qa07_call( $get, QA07_USER['asesora'], 'valid', null, array(), array( 'thread_id' => $real ), true ), 200, 'la responsable lee su hilo' );
		qa07_error( qa07_call( $get, QA07_USER['asesora'], 'valid', null, array(), array( 'thread_id' => $ghost ), true ), 'not_found', 404, 'hilo inexistente con permiso' );
		// Sin sesión no hay comparación posible: 401 igual con hilo real o inexistente.
		qa07_error( qa07_call( $get, 0, 'valid', null, array(), array( 'thread_id' => $real ) ), 'unauthenticated', 401, 'sin sesión, hilo real' );
		qa07_error( qa07_call( $get, 0, 'valid', null, array(), array( 'thread_id' => $ghost ) ), 'unauthenticated', 401, 'sin sesión, hilo inexistente' );
		++$GLOBALS['sec05_passed'];
	},

	// Las rutas de configuración del asistente exigen configurar, con cualquier cuerpo.
	'sec05_asistente_exige_configurar' => static function (): void {
		$rows = array(
			array( 'operation' => 'Assistant_get', 'method' => 'GET', 'path' => '/settings' ),
			array( 'operation' => 'Assistant_save', 'method' => 'POST', 'path' => '/settings/drafts' ),
			array( 'operation' => 'Assistant_simulate', 'method' => 'POST', 'path' => '/settings/{version}/simulate' ),
			array( 'operation' => 'Assistant_publish', 'method' => 'POST', 'path' => '/settings/{version}/publish' ),
		);
		$all_but = qa07_user_with( array_values( array_diff( \BSC\Chat\Admin\Capabilities::ALL, array( 'bsc_chat_configure' ) ) ) );
		foreach ( array( 'asesora' => QA07_USER['asesora'], 'supervisora' => QA07_USER['supervisora'], 'todas menos configurar' => $all_but, 'cliente' => QA07_USER['cliente'] ) as $label => $user ) {
			foreach ( $rows as $row ) {
				$params  = array( 'version' => '1' );
				$valid   = qa07_call( $row, $user, 'valid', null, array(), $params, true );
				$invalid = qa07_call( $row, $user, 'valid', 'GET' === $row['method'] ? null : array( 'tema' => 1 ), array(), array( 'version' => 'x' ), true );
				qa07_error( $valid, 'forbidden', 403, $row['operation'] . ' · ' . $label );
				sec05_same_response( $valid, $invalid, $row['operation'] . ' válido o inválido · ' . $label );
			}
		}
		qa07_check( true === qa07_call( $rows[0], QA07_USER['administradora'], 'valid' ), 'quien configura sí entra a la configuración' );
		++$GLOBALS['sec05_passed'];
	},

	// La suscripción nunca queda en claro; el sobre está atado a la persona; la baja no se deshace con un reintento.
	'sec05_suscripcion_cifrada' => static function (): void {
		$sub    = array( 'operation' => 'Notify_subscribe', 'method' => 'POST', 'path' => '/notify/subscriptions' );
		$unsub  = array( 'operation' => 'Notify_unsubscribe', 'method' => 'POST', 'path' => '/notify/subscriptions/delete' );
		$db     = $GLOBALS['wpdb'];
		$ana    = QA07_USER['asesora'];
		$beto   = QA07_USER['asesora_b'];
		$edge   = 'https://fcm.googleapis.com/fcm/send/CENTINELA-EXTREMO-5150';
		$body   = array( 'endpoint' => $edge, 'p256dh' => 'CENTINELA-CLAVE-PUBLICA-5150', 'auth' => 'CENTINELA-AUTH-5150' );
		$log    = tempnam( sys_get_temp_dir(), 'sec05-log-' );
		$before = ini_set( 'error_log', $log );
		$key    = qa07_uuid();
		qa07_ok( qa07_call( $sub, $ana, 'valid', $body, array(), array(), true, $key ), 200, 'alta de la suscripción' );
		qa07_same( qa07_count( 'notify_subs', 'user_id=' . $ana ), 1, 'una suscripción guardada' );
		$dump = sec05_dump();
		foreach ( array( 'CENTINELA-EXTREMO-5150', 'CENTINELA-CLAVE-PUBLICA-5150', 'CENTINELA-AUTH-5150', 'fcm.googleapis.com' ) as $needle ) {
			qa07_check( ! str_contains( $dump, $needle ), 'el valor «' . $needle . '» no está en ninguna columna de la tabla' );
		}
		$row = $db->get_row( 'SELECT endpoint, client_key, auth_key, secret, HEX(endpoint_hash) AS h FROM `' . qa07_table( 'notify_subs' ) . '` WHERE user_id=' . $ana, ARRAY_A );
		qa07_same( array( $row['endpoint'], $row['client_key'], $row['auth_key'] ), array( '', '', '' ), 'las columnas en claro quedan vacías' );
		qa07_check( is_string( $row['secret'] ) && str_starts_with( $row['secret'], 'v1.' ), 'el sobre cifrado está guardado' );
		qa07_same( strtolower( $row['h'] ), hash( 'sha256', $edge ), 'la búsqueda es por la huella del extremo' );
		$store = sec05_store();
		qa07_same( $store->endpoints( $ana ), array( $edge ), 'la dueña recupera su extremo para enviar' );
		// Repetir el alta con otra llave no duplica; con la misma llave devuelve el recibo.
		qa07_ok( qa07_call( $sub, $ana, 'valid', $body, array(), array(), true ), 200, 'alta repetida' );
		qa07_same( qa07_count( 'notify_subs', 'user_id=' . $ana ), 1, 'el alta repetida no duplica' );
		// El sobre copiado a otra persona no se abre: está atado a su dueña.
		$db->query( 'INSERT INTO `' . qa07_table( 'notify_subs' ) . '` (user_id,endpoint_hash,endpoint,client_key,auth_key,secret,created_at) SELECT ' . $beto . ",endpoint_hash,'','','',secret,created_at FROM `" . qa07_table( 'notify_subs' ) . '` WHERE user_id=' . $ana );
		qa07_same( $store->endpoints( $beto ), array(), 'el sobre de otra persona no se abre' );
		$db->query( 'DELETE FROM `' . qa07_table( 'notify_subs' ) . '` WHERE user_id=' . $beto );
		// Baja: otra persona no la hace; la dueña sí; repetir el alta con la misma llave no la deshace.
		qa07_ok( qa07_call( $unsub, $beto, 'valid', array( 'endpoint' => $edge ), array(), array(), true ), 200, 'baja ajena' );
		qa07_same( qa07_count( 'notify_subs', 'user_id=' . $ana ), 1, 'la baja ajena no borra' );
		qa07_same( qa07_ok( qa07_call( $unsub, $ana, 'valid', array( 'endpoint' => $edge ), array(), array(), true ), 200, 'baja propia' )['removed'], true, 'la baja propia retira el dispositivo' );
		qa07_same( qa07_count( 'notify_subs', 'user_id=' . $ana ), 0, 'sin dispositivos tras la baja' );
		qa07_ok( qa07_call( $sub, $ana, 'valid', $body, array(), array(), true, $key ), 200, 'reintento de la misma petición' );
		qa07_same( qa07_count( 'notify_subs', 'user_id=' . $ana ), 0, 'el reintento de la misma petición no revive la suscripción' );
		qa07_same( $store->endpoints( $ana ), array(), 'sin extremos para enviar' );
		// Quien se vuelve a suscribir a propósito (llave nueva) sí queda.
		qa07_ok( qa07_call( $sub, $ana, 'valid', $body, array(), array(), true ), 200, 'nueva alta voluntaria' );
		qa07_same( qa07_count( 'notify_subs', 'user_id=' . $ana ), 1, 'la nueva alta voluntaria queda' );
		ini_set( 'error_log', false === $before ? '' : $before );
		$logged = (string) file_get_contents( $log );
		unlink( $log );
		foreach ( array( 'CENTINELA-EXTREMO-5150', 'CENTINELA-CLAVE-PUBLICA-5150', 'CENTINELA-AUTH-5150' ) as $needle ) {
			qa07_check( ! str_contains( $logged, $needle ), 'el valor «' . $needle . '» no aparece en los registros' );
		}
		// Borrar la persona borra sus dispositivos y no toca los de otra.
		qa07_ok( qa07_call( $sub, $beto, 'valid', array( 'endpoint' => 'https://fcm.googleapis.com/fcm/send/CENTINELA-BETO', 'p256dh' => 'k', 'auth' => 'a' ), array(), array(), true ), 200, 'alta de otra persona' );
		qa07_same( $store->delete_user( $ana ), 1, 'borrar a la persona retira su dispositivo' );
		qa07_same( array( qa07_count( 'notify_subs', 'user_id=' . $ana ), qa07_count( 'notify_subs', 'user_id=' . $beto ) ), array( 0, 1 ), 'el dispositivo de la otra persona sigue' );
		// El mantenimiento retira los dispositivos de una cuenta que ya no existe en WordPress.
		qa07_same( BSC\Chat\Module::forget_removed_accounts(), 0, 'una cuenta que existe conserva sus dispositivos' );
		$kept_caps = $GLOBALS['caps'][ $beto ];
		unset( $GLOBALS['caps'][ $beto ] );
		qa07_same( BSC\Chat\Module::forget_removed_accounts(), 1, 'una cuenta borrada pierde sus dispositivos' );
		qa07_same( qa07_count( 'notify_subs', 'user_id=' . $beto ), 0, 'ya no quedan dispositivos de la cuenta borrada' );
		$GLOBALS['caps'][ $beto ] = $kept_caps;
		++$GLOBALS['sec05_passed'];
	},

	// Filas guardadas en claro antes de SEC05: se cifran al leerlas o con el mantenimiento, sin perder ni repetir; sin clave no se guarda nada.
	'sec05_migracion_y_sin_clave' => static function (): void {
		$db    = $GLOBALS['wpdb'];
		$table = qa07_table( 'notify_subs' );
		$ana   = QA07_USER['asesora'];
		$old   = static function ( int $user, string $edge, string $client, string $auth ) use ( $db, $table ): void {
			$db->query( $db->prepare( "INSERT INTO `{$table}` (user_id,endpoint_hash,endpoint,client_key,auth_key,created_at) VALUES (%d,UNHEX(%s),%s,%s,%s,%d)", $user, hash( 'sha256', $edge ), $edge, $client, $auth, 1700000000 ) );
		};
		$edge1 = 'https://fcm.googleapis.com/fcm/send/ANTIGUO-UNO-7';
		$edge2 = 'https://updates.push.services.mozilla.com/wpush/v2/ANTIGUO-DOS-7';
		$old( $ana, $edge1, 'ANTIGUA-CLAVE-UNO-7', 'ANTIGUO-AUTH-UNO-7' );
		$old( QA07_USER['asesora_b'], $edge2, 'ANTIGUA-CLAVE-DOS-7', 'ANTIGUO-AUTH-DOS-7' );
		qa07_check( str_contains( sec05_dump(), 'ANTIGUO-UNO-7' ), 'punto de partida: las filas anteriores están en claro' );
		$store = sec05_store();
		// Leer una fila antigua sigue funcionando y la protege en el acto.
		qa07_same( $store->endpoints( $ana ), array( $edge1 ), 'la fila antigua se lee' );
		qa07_check( ! str_contains( sec05_dump(), 'ANTIGUO-UNO-7' ) && ! str_contains( sec05_dump(), 'ANTIGUA-CLAVE-UNO-7' ), 'la fila leída quedó cifrada' );
		qa07_same( $store->endpoints( $ana ), array( $edge1 ), 'y se sigue leyendo igual después' );
		// El mantenimiento protege el resto; repetirlo no cambia nada.
		qa07_same( $store->protect_legacy(), 1, 'el mantenimiento protege la fila que faltaba' );
		qa07_same( $store->protect_legacy(), 0, 'repetirlo no hace nada' );
		qa07_check( ! str_contains( sec05_dump(), 'ANTIGUO' ) && ! str_contains( sec05_dump(), 'ANTIGUA' ), 'ninguna fila conserva valores en claro' );
		qa07_same( $store->endpoints( QA07_USER['asesora_b'] ), array( $edge2 ), 'la segunda fila también se recupera' );
		qa07_same( array( qa07_count( 'notify_subs' ), $store->subscriptions( $ana ) ), array( 2, 1 ), 'no se perdió ni se repitió ninguna' );
		// Interrupción: una fila antigua nueva queda en claro hasta el siguiente mantenimiento; nada se pierde.
		$edge3 = 'https://fcm.googleapis.com/fcm/send/ANTIGUO-TRES-7';
		$old( $ana, $edge3, 'ANTIGUA-CLAVE-TRES-7', 'ANTIGUO-AUTH-TRES-7' );
		qa07_same( $store->protect_legacy( 1 ), 1, 'un lote parcial protege una fila' );
		qa07_same( count( $store->endpoints( $ana ) ), 2, 'los dos dispositivos de la persona están' );
		// Sin cifrado no se guarda ninguna suscripción, ni en claro.
		$plain = new NotifyStore( $db );
		$count = qa07_count( 'notify_subs' );
		$threw = false;
		try {
			$plain->subscribe( $ana, 'https://fcm.googleapis.com/fcm/send/SIN-CLAVE-7', 'k', 'a', 1700000001 );
		} catch ( RuntimeException $error ) {
			$threw = 'notify_encryption_unavailable' === $error->getMessage();
		}
		qa07_check( $threw, 'sin clave de cifrado el alta se rechaza con un código fijo' );
		qa07_same( array( qa07_count( 'notify_subs' ), str_contains( sec05_dump(), 'SIN-CLAVE-7' ) ), array( $count, false ), 'y no deja ninguna fila' );
		// Una fila con el sobre alterado se omite: no hay aviso a una dirección dudosa.
		$db->query( "UPDATE `{$table}` SET secret=CONCAT('v1.', REPEAT('0', 100)) WHERE user_id=" . QA07_USER['asesora_b'] );
		qa07_same( $store->endpoints( QA07_USER['asesora_b'] ), array(), 'un sobre alterado no se usa' );
		++$GLOBALS['sec05_passed'];
	},

	// F5: las capacidades se asignan fuera del código; la salud dice cuáles no tiene ningún rol.
	'sec05_mapa_de_capacidades' => static function (): void {
		$health = BSC\Chat\Module::capability_health();
		qa07_check( in_array( $health['state'], array( 'ok', 'missing', 'unknown' ), true ) && is_array( $health['unassigned'] ), 'la salud informa el estado de las capacidades' );
		qa07_check( array() === array_diff( $health['unassigned'], \BSC\Chat\Admin\Capabilities::ALL ), 'solo informa capacidades del módulo' );
		$matrix = $GLOBALS['qa07_matrix']['roles'];
		$held   = array_unique( array_merge( ...array_values( $matrix ) ) );
		qa07_same( array_values( array_diff( \BSC\Chat\Admin\Capabilities::ALL, $held ) ), array(), 'el mapa versionado (matrix.json) cubre todas las capacidades del módulo' );
		qa07_same( array_values( array_diff( array_filter( $held, static fn( string $c ): bool => str_starts_with( $c, 'bsc_chat_' ) ), \BSC\Chat\Admin\Capabilities::ALL ) ), array(), 'y no nombra capacidades que el módulo no conoce' );
		$doc = (string) file_get_contents( dirname( __DIR__, 4 ) . '/docs/chat-bsc/operacion/capacidades.md' );
		foreach ( \BSC\Chat\Admin\Capabilities::ALL as $capability ) {
			qa07_check( str_contains( $doc, '`' . $capability . '`' ), 'la guía de capacidades documenta ' . $capability );
		}
		++$GLOBALS['sec05_passed'];
	},
);

register_shutdown_function(
	static function (): void {
		// QA07 termina con `exit`; el resultado propio se anuncia solo si ambos órdenes pasaron los escenarios de SEC05.
		if ( 0 === ( $GLOBALS['exit'] ?? 1 ) && 2 * count( $GLOBALS['sec05_scenarios'] ) === $GLOBALS['sec05_passed'] ) {
			echo 'SEC05 OK: ' . count( $GLOBALS['sec05_scenarios'] ) . ' escenarios en ambos órdenes, además de la matriz de QA07' . "\n";
		}
	}
);

$GLOBALS['sec01_scenarios'] = ( $GLOBALS['sec01_scenarios'] ?? array() ) + $GLOBALS['sec05_scenarios'];

require __DIR__ . '/QA07.php';
