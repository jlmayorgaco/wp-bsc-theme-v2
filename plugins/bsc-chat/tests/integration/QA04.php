<?php
/**
 * QA04: ensayo de carga y restauración (versión corta para el runner).
 *
 * Ejecuta `tests/performance/pilot.php` con el perfil `short` (diez chats concurrentes, dos paneles, un proveedor de IA simulado y
 * lento, una caja de referencia, una caída del proveedor y de un trabajador) y la restauración de un respaldo, todo sobre el MySQL
 * desechable de `tools/chat-test.sh`. Cada actor es un proceso PHP propio con su conexión.
 *
 * Aquí se afirman invariantes de datos, no solo tiempos:
 * - sin duplicados (un mensaje de cliente por aviso único, ninguna respuesta del bot detrás de otra, una sola entrega por respuesta);
 * - sin respuestas perdidas ni dobles, tampoco tras un reintento: un turno reintentado responde exactamente una vez (H2 corregido, sonda determinista);
 * - la cola drena, y los trabajos del trabajador caído se recuperan;
 * - la caja no vende de más ni de menos la unidad escasa y cada cotización suma sus líneas;
 * - la restauración es idéntica: filas, sumas, `CHECKSUM TABLE` y lectura descifrada de los hilos.
 *
 * Los umbrales de tiempo son holgados a propósito: guardan contra regresiones graves, no certifican el objetivo de acuse de menos
 * de 1 s ni el de degradación de la caja. Ese veredicto sale del piloto completo (`QA04_PROFILE=full`) y de `protocol.md`.
 * H1 (revisar un carrito bloqueaba la cola y la bitácora), H2 (un turno reintentado nunca respondía) y H3 (abrazo mortal en la
 * primera cotización) están corregidos: cualquier hallazgo de esas familias que el piloto informe hace fallar esta suite.
 *
 * Variables opcionales: `QA04_PROFILE=full` corre el piloto completo (unos 3 minutos) y `QA04_JSON=ruta` guarda el informe.
 * `QA04_PROBE=oversell` y `QA04_PROBE=bad_restore` son pruebas de sensibilidad: la suite debe fallar.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' )
	|| ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host ) || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name )
	|| '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass ) {
	fwrite( STDERR, "QA04 requiere la configuración MySQL desechable autorizada (bash tools/chat-test.sh QA04).\n" );
	exit( 1 );
}

/** @param bool $ok Condición esperada. @param string $message Diagnóstico. @throws RuntimeException Si falla. */
function qa04_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

$profile = 'full' === getenv( 'QA04_PROFILE' ) ? 'full' : 'short';
$json    = (string) ( getenv( 'QA04_JSON' ) ?: '' );
$limits  = array(
	// Guardas contra regresiones graves (holgadas). El objetivo real es 1 s de acuse.
	'ack_p95_ms'      => 9000.0,
	'checkout_p95_ms' => 15000.0,
	'queue_age_s'     => 40.0,
	'drain_s'         => 35.0,
	'mem_mb'          => 128.0,
	'restore_s'       => 60.0,
);
try {
	$pilot = realpath( __DIR__ . '/../performance/pilot.php' );
	qa04_check( false !== $pilot && is_file( $pilot ) && ! is_link( $pilot ), 'No se encuentra pilot.php.' );
	$tmp = tempnam( sys_get_temp_dir(), 'qa04-' );
	qa04_check( false !== $tmp, 'Sin archivo temporal.' );
	$args    = array( PHP_BINARY, '-d', 'allow_url_fopen=0', '-d', 'auto_prepend_file=', '-d', 'auto_append_file=', $pilot, '--profile=' . $profile, '--json=' . $tmp );
	$pipes   = array();
	$started = microtime( true );
	$process = proc_open( $args, array( 0 => array( 'file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
	qa04_check( is_resource( $process ), 'No se pudo lanzar el piloto.' );
	$out = '';
	while ( false !== ( $line = fgets( $pipes[1] ) ) ) {
		if ( ! str_starts_with( $line, 'RESULT_JSON ' ) ) {
			$out .= $line;
		}
	}
	$err  = (string) stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$code = proc_close( $process );
	echo $out;
	if ( '' !== trim( $err ) ) {
		fwrite( STDERR, $err );
	}
	$raw = (string) file_get_contents( $tmp );
	if ( '' !== $json ) {
		file_put_contents( $json, $raw );
	}
	@unlink( $tmp );
	$r = json_decode( $raw, true );
	qa04_check( is_array( $r ), 'El piloto no entregó informe (código ' . $code . ').' );
	qa04_check( 0 === $code && true === $r['ok'] && array() === $r['failures'], 'El piloto reportó fallas: ' . implode( ' | ', $r['failures'] ?? array( 'código ' . $code ) ) );
	qa04_check( 0 === (int) ( $r['residue_tables'] ?? 1 ), 'Quedaron tablas con el prefijo del ensayo.' );

	// Las comprobaciones obligatorias existen (el piloto no puede saltárselas en silencio) y pasan.
	$required = array( 'sin duplicados', 'sin respuestas duplicadas', 'sin respuestas perdidas', 'la cola drena', 'toda respuesta fue entregada', 'un envío por respuesta', 'la caja no vende', 'existencias y asignaciones', 'cada cotización suma', 'cada aviso confirmado', 'los avisos repetidos', 'el ensayo de caída del trabajador', 'la caída del proveedor' );
	$seen     = array();
	$phases   = array();
	foreach ( $r['reps'] as $rep ) {
		$phases[] = $rep['base']['invariants']['checks'];
		$phases[] = $rep['load']['invariants']['checks'];
	}
	$phases[] = $r['fault']['invariants']['checks'];
	foreach ( $phases as $checks ) {
		foreach ( $checks as $c ) {
			qa04_check( true === $c['ok'], 'Invariante rota: ' . $c['name'] . ' — ' . $c['detail'] );
			foreach ( $required as $needle ) {
				if ( str_starts_with( $c['name'], $needle ) ) {
					$seen[ $needle ] = true;
				}
			}
		}
	}
	foreach ( $required as $needle ) {
		qa04_check( isset( $seen[ $needle ] ), 'El piloto no evaluó «' . $needle . '».' );
	}

	// Muestras suficientes para que los percentiles signifiquen algo (con la reserva de que son pocas).
	$load = $r['reps'][0]['load'];
	qa04_check( $load['ack']['n'] >= 10 && $load['sent'] >= 10, 'Muy pocos acuses: ' . $load['ack']['n'] );
	qa04_check( $load['checkout']['n'] >= 20 && $r['reps'][0]['base']['checkout']['n'] >= 20, 'Muy pocas cajas medidas.' );
	qa04_check( $load['panel_list']['n'] >= 5 && 0 === (int) $load['panel_errors'], 'Los paneles no leyeron lo suficiente o fallaron.' );
	qa04_check( 0 === (int) $load['dup_mismatch'], 'Un aviso repetido devolvió otra referencia.' );
	qa04_check( (int) $load['hot_reserved'] === min( 15, (int) $load['hot_attempts'] ), 'La unidad escasa no se vendió exactamente una vez.' );

	// H2: la sonda determinista (un mensaje, un fallo del proveedor, un reintento) debe terminar con exactamente una respuesta.
	$h2 = $r['h2_probe'] ?? null;
	qa04_check( is_array( $h2 ), 'El piloto no ejecutó la sonda H2.' );
	qa04_check( 1 === (int) $h2['messages'] && (int) $h2['provider_failures'] >= 1, 'La sonda H2 no ejerció el reintento: mensajes ' . $h2['messages'] . ', fallos del proveedor ' . $h2['provider_failures'] . '.' );
	qa04_check( 1 === (int) $h2['replies'] && false === $h2['reproduced'], 'H2: el turno reintentado debe responder exactamente una vez; respuestas: ' . $h2['replies'] . '.' );

	// H1, H2 y H3 están corregidos: el piloto no debe informar ningún síntoma de ellos (ni en las fases con carga ni en los fallos).
	$open = array_values( array_filter( $r['findings'], static fn( string $line ): bool => 1 === preg_match( '/\bH[123]\b/', $line ) ) );
	qa04_check( array() === $open, 'Hallazgos H1/H2/H3 reaparecieron: ' . implode( ' | ', $open ) );

	// Umbrales holgados.
	foreach ( $r['reps'] as $i => $rep ) {
		$l = $rep['load'];
		qa04_check( null !== $l['ack']['p95'] && $l['ack']['p95'] < $limits['ack_p95_ms'], 'Acuse p95 fuera de la guarda (' . $l['ack']['p95'] . ' ms).' );
		qa04_check( null !== $l['checkout']['p95'] && $l['checkout']['p95'] < $limits['checkout_p95_ms'], 'Caja p95 fuera de la guarda (' . $l['checkout']['p95'] . ' ms).' );
		qa04_check( $l['ages_max'] < $limits['queue_age_s'] && $l['drain_s'] < $limits['drain_s'], 'Cola demasiado vieja o lenta en vaciarse.' );
		foreach ( $l['mem'] as $role => $m ) {
			qa04_check( $m['peak_alloc_mb'] < $limits['mem_mb'], 'Memoria pico de ' . $role . ' fuera de la guarda: ' . $m['peak_alloc_mb'] . ' MB.' );
		}
	}
	qa04_check( (int) $r['fault']['provider']['failures'] > 0 && is_array( $r['fault']['killed'] ), 'El ensayo de fallos no ejerció la caída del proveedor y del trabajador.' );

	// Restauración idéntica.
	$s = $r['restore'];
	qa04_check( true === $s['ok'] && array() === $s['different_tables'] && $s['identical_tables'] === $s['tables'] && $s['tables'] >= 10, 'La restauración no es idéntica: ' . implode( ',', $s['different_tables'] ) );
	qa04_check( $s['rows_before'] === $s['rows_after'] && $s['sums_before'] === $s['sums_after'], 'Conteos o sumas distintos tras restaurar.' );
	qa04_check( $s['checksum_equal'] === $s['tables'], 'CHECKSUM TABLE distinto tras restaurar.' );
	qa04_check( count( $s['damaged_tables'] ) >= 3 && $s['dump_bytes'] > 10000 && $s['dump_inserts'] > 0, 'El respaldo estaba vacío o el daño no se produjo.' );
	qa04_check( (int) $s['rows_before']['bsc_chat_messages'] > 0 && (int) $s['rows_before']['bsc_chat_jobs'] > 0, 'El respaldo no tenía datos.' );
	qa04_check( $s['restore_s'] < $limits['restore_s'] && $s['readable_messages'] > 0, 'Restauración lenta o ilegible.' );

	echo 'QA04 invariantes: sin duplicados, sin respuestas perdidas sin causa conocida, cola vaciada, caja exacta, restauración idéntica (' . $s['identical_tables'] . ' de ' . $s['tables'] . " tablas)\n";
	echo sprintf( "QA04 medido (%s): acuse p50 %.1f ms, p95 %.1f ms; caja p95 %.1f ms (línea base %.1f ms); edad máxima de la cola %.2f s; %d consultas, %.1f s en total\n", $profile, $load['ack']['p50'], $load['ack']['p95'], $load['checkout']['p95'], $r['reps'][0]['base']['checkout']['p95'], $load['ages_max'], $load['db_all']['queries'], microtime( true ) - $started );
	foreach ( $r['findings'] as $line ) {
		echo 'QA04 HALLAZGO: ' . $line . "\n";
	}
	echo "QA04 OK\n";
	exit( 0 );
} catch ( Throwable $e ) {
	fwrite( STDERR, 'QA04 FALLÓ: ' . $e->getMessage() . "\n" );
	exit( 1 );
}
