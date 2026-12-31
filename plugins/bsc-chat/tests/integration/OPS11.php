<?php
/**
 * OPS11: capacidad local con semilla fija y recuperación del entorno, sobre el MySQL desechable de `tools/chat-test.sh`.
 *
 * - El plan de carga es determinista: misma semilla, misma huella; otra semilla, otra huella. Los límites se rechazan.
 * - Sin la base desechable autorizada el ensayo se niega a correr (no mezcla entornos).
 * - El perfil corto de `tests/performance/ops11-load.php` (apto para CI: unos segundos) pasa todas sus invariantes: cron detenido,
 *   ráfaga de diez avisos en un lote, historia extensa, interrupción a mitad de un turno, reanudación y reentrega sin duplicados.
 *   Sus tablas desaparecen al terminar y el informe no contiene la credencial.
 * - `tests/performance/ops11-env.php` siembra, detecta una siembra interrumpida, la repara y limpia, de forma idempotente.
 *
 * Los tiempos solo se comparan con guardas holgadas. Son medidas locales, no de producción: ver docs/chat-bsc/pruebas/capacidad-local.md.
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
	|| ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint ) || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name )
	|| '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass ) {
	fwrite( STDERR, "OPS11 requiere la configuración MySQL desechable autorizada (bash tools/chat-test.sh OPS11).\n" );
	exit( 1 );
}

$pass_count = 0;
/** @param bool $ok Condición. @param string $label Comprobación. @param string $detail Detalle. @throws RuntimeException Si falla. */
function ops11_suite_check( bool $ok, string $label, string $detail = '' ): void {
	global $pass_count;
	if ( ! $ok ) {
		throw new RuntimeException( $label . ( '' === $detail ? '' : ' — ' . $detail ) );
	}
	++$pass_count;
	echo 'PASS ' . $label . ( '' === $detail ? '' : ' · ' . $detail ) . "\n";
}

/**
 * Ejecuta un script PHP de `tests/performance` en un proceso aparte.
 *
 * @param string                     $script Nombre del script.
 * @param list<string>               $args Argumentos.
 * @param array<string,string>|null  $env Entorno; null hereda el actual.
 * @return array{code:int,out:string,err:string}
 */
function ops11_suite_run( string $script, array $args, ?array $env = null ): array {
	$path = realpath( __DIR__ . '/../performance/' . $script );
	if ( false === $path || is_link( $path ) ) {
		throw new RuntimeException( 'No se encuentra ' . $script . '.' );
	}
	$pipes = array();
	$proc  = proc_open(
		array_merge( array( PHP_BINARY, '-d', 'allow_url_fopen=0', '-d', 'auto_prepend_file=', '-d', 'auto_append_file=', $path ), $args ),
		array( 0 => array( 'file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ),
		$pipes,
		null,
		$env
	);
	if ( ! is_resource( $proc ) ) {
		throw new RuntimeException( 'No se pudo lanzar ' . $script . '.' );
	}
	$out = (string) stream_get_contents( $pipes[1] );
	$err = (string) stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	return array( 'code' => proc_close( $proc ), 'out' => $out, 'err' => $err );
}

$tmp    = '';
$prefix = 'ops11t' . bin2hex( random_bytes( 4 ) ) . '_';
$conn   = null;
try {
	// Plan determinista y límites, sin base de datos.
	$p1 = ops11_suite_run( 'ops11-load.php', array( '--plan-only', '--seed=11' ) );
	$p2 = ops11_suite_run( 'ops11-load.php', array( '--plan-only', '--seed=11' ) );
	$p3 = ops11_suite_run( 'ops11-load.php', array( '--plan-only', '--seed=12' ) );
	$h1 = json_decode( trim( $p1['out'] ), true );
	$h3 = json_decode( trim( $p3['out'] ), true );
	ops11_suite_check( 0 === $p1['code'] && is_array( $h1 ) && 64 === strlen( (string) $h1['hash'] ) && $p1['out'] === $p2['out'], 'misma semilla, mismo plan', substr( (string) ( $h1['hash'] ?? '' ), 0, 12 ) . ', ' . ( $h1['unique'] ?? '?' ) . ' avisos' );
	ops11_suite_check( is_array( $h3 ) && $h3['hash'] !== $h1['hash'] && $h3['unique'] === $h1['unique'], 'otra semilla cambia el contenido, no el volumen' );
	foreach ( array( '--chats=31', '--workers=5', '--clients=7', '--history=1001', '--burst=11', '--reps=4', '--seed=x', '--think-min=900' ) as $bad ) {
		$r = ops11_suite_run( 'ops11-load.php', array( '--plan-only', $bad ) );
		ops11_suite_check( 2 === $r['code'], 'rechaza ' . $bad );
	}

	// Sin la base desechable autorizada se niega (no mezcla entornos).
	$base = array_filter( getenv(), static fn( string $k ): bool => ! str_starts_with( $k, 'BSC_CHAT_TEST_DB_' ), ARRAY_FILTER_USE_KEY );
	foreach (
		array(
			'sin marca de base desechable' => $base,
			'host fuera de loopback'       => $base + array( 'BSC_CHAT_TEST_DB_DISPOSABLE' => '1', 'BSC_CHAT_TEST_DB_HOST' => '10.0.0.5:' . $endpoint[1], 'BSC_CHAT_TEST_DB_NAME' => $name, 'BSC_CHAT_TEST_DB_USER' => $user, 'BSC_CHAT_TEST_DB_PASSWORD' => (string) $pass ),
			'base que no es de prueba'     => $base + array( 'BSC_CHAT_TEST_DB_DISPOSABLE' => '1', 'BSC_CHAT_TEST_DB_HOST' => $host, 'BSC_CHAT_TEST_DB_NAME' => 'local', 'BSC_CHAT_TEST_DB_USER' => $user, 'BSC_CHAT_TEST_DB_PASSWORD' => (string) $pass ),
			'usuario root'                 => $base + array( 'BSC_CHAT_TEST_DB_DISPOSABLE' => '1', 'BSC_CHAT_TEST_DB_HOST' => $host, 'BSC_CHAT_TEST_DB_NAME' => $name, 'BSC_CHAT_TEST_DB_USER' => 'root', 'BSC_CHAT_TEST_DB_PASSWORD' => (string) $pass ),
		) as $label => $env
	) {
		$r = ops11_suite_run( 'ops11-load.php', array( '--quiet' ), $env );
		$e = ops11_suite_run( 'ops11-env.php', array( 'seed', '--prefix=' . $prefix ), $env );
		ops11_suite_check( 1 === $r['code'] && 1 === $e['code'] && str_contains( $r['err'], 'desechable' ), 'se niega a correr: ' . $label );
	}

	// Perfil corto con informe.
	$tmp = (string) tempnam( sys_get_temp_dir(), 'ops11-' );
	$run = ops11_suite_run( 'ops11-load.php', array( '--profile=short', '--json=' . $tmp ) );
	$raw = (string) file_get_contents( $tmp );
	$rep = json_decode( $raw, true );
	ops11_suite_check( 0 === $run['code'] && is_array( $rep ) && array() === $rep['failures'], 'el perfil corto termina sin fallos', 'código ' . $run['code'] . ( is_array( $rep ) && array() !== $rep['failures'] ? ': ' . implode( ' | ', $rep['failures'] ) : '' ) . ( 0 !== $run['code'] ? ' ' . substr( $run['err'] . $run['out'], -600 ) : '' ) );
	ops11_suite_check( $rep['plan']['hash'] === $h1['hash'], 'el ensayo ejecutó el plan sembrado' );
	$required = array( 'estado limpio', 'A: la cola se vacía', 'B: con el cron detenido', 'B: la cola retiene', 'C: la cola se vacía al reanudar', 'C: la interrupción ocurrió', 'C: el turno abandonado', 'D: reentregar', 'D: reanudar otra vez', 'cada aviso planificado', 'sin duplicados', 'un hilo por conversación', 'cada hilo termina', 'sin respuestas duplicadas', 'un envío por respuesta', 'ningún trabajo vivo', 'todos los procesos', 'sin errores', 'los avisos repetidos' );
	$seen     = array();
	foreach ( $rep['reps'][0]['checks'] as $c ) {
		ops11_suite_check( true === $c['ok'], 'invariante: ' . $c['name'], $c['detail'] );
		foreach ( $required as $needle ) {
			$seen[ $needle ] = ( $seen[ $needle ] ?? false ) || str_starts_with( $c['name'], $needle );
		}
	}
	ops11_suite_check( array() === array_keys( array_filter( $seen, static fn( bool $v ): bool => ! $v ) ), 'el ensayo evaluó todas las invariantes obligatorias', implode( ', ', array_keys( array_filter( $seen, static fn( bool $v ): bool => ! $v ) ) ) );
	$m = $rep['reps'][0]['metrics'];
	ops11_suite_check( $m['ack_ms']['n'] >= 16 && 1 === $m['burst_ack_ms']['n'] && $m['turn_ms_normal']['n'] >= 8 && $m['turn_ms_resume']['n'] >= 8 && $m['history_detail_ms']['n'] >= 2, 'muestras suficientes', 'acuses ' . $m['ack_ms']['n'] . ', turnos ' . $m['turn_ms_normal']['n'] . '+' . $m['turn_ms_resume']['n'] . ', hilo extenso ' . $m['history_detail_ms']['n'] );
	ops11_suite_check( $m['queue']['B']['pending_max'] >= 19 && $m['queue']['C']['pending_max'] >= 1, 'la cola creció con el cron detenido', 'pendientes máx. ' . $m['queue']['B']['pending_max'] );
	foreach ( $rep['limits'] as $l ) {
		ops11_suite_check( true === $l['ok'], 'guarda: ' . $l['name'], $l['value'] . ' ≤ ' . $l['limit'] );
	}
	ops11_suite_check( ! str_contains( $raw . $run['out'] . $run['err'], (string) $pass ) && str_contains( (string) $rep['warning'], 'No representa producción' ), 'informe sin credencial y con la advertencia de medición local' );

	mysqli_report( MYSQLI_REPORT_OFF );
	$conn = mysqli_connect( '127.0.0.1', $user, (string) $pass, $name, (int) $endpoint[1] );
	ops11_suite_check( $conn instanceof mysqli, 'conecta con la base desechable' );
	$left = static function ( string $p ) use ( $conn ): int {
		$r = $conn->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$p}'))='{$p}'" );
		return (int) $r->fetch_row()[0];
	};
	ops11_suite_check( 0 === $left( (string) $rep['reps'][0]['prefix'] ), 'el ensayo borró sus tablas' );

	// Recuperación del entorno sobre un prefijo propio de esta suite.
	$seed = static fn( array $extra = array() ): array => ops11_suite_run( 'ops11-env.php', array_merge( array( 'seed', '--prefix=' . $prefix, '--threads=3', '--messages=4', '--history=40' ), $extra ) );
	$heal = static fn(): array => ops11_suite_run( 'ops11-env.php', array( 'health', '--prefix=' . $prefix ) );
	$s1   = $seed();
	$k1   = $heal();
	ops11_suite_check( 0 === $s1['code'] && 0 === $k1['code'] && str_contains( $k1['out'], 'conteos 4 hilos, 52 mensajes, 0 trabajos' ), 'siembra desde cero y salud correcta' );
	$s2 = $seed();
	$k2 = $heal();
	ops11_suite_check( 0 === $s2['code'] && 0 === $k2['code'] && str_contains( $s2['out'], 'reemplazó' ) && str_contains( $k2['out'], 'conteos 4 hilos, 52 mensajes' ), 'sembrar otra vez es idempotente' );
	$s3 = $seed( array( '--interrupt-after=1' ) );
	$k3 = $heal();
	ops11_suite_check( 3 === $s3['code'] && 1 === $k3['code'] && str_contains( $k3['out'], 'FAIL manifiesto' ), 'la salud detecta una siembra interrumpida' );
	$s4 = $seed();
	$k4 = $heal();
	ops11_suite_check( 0 === $s4['code'] && 0 === $k4['code'], 'repetir la siembra tras la interrupción la repara' );
	ops11_suite_check( 1 === preg_match( '/^(PASS|FAIL|INFO) |^Entorno /', ltrim( $k4['out'] ) ) && ! str_contains( $k4['out'], 'Consulta sintética' ), 'la salud solo imprime agregados' );
	$c = ops11_suite_run( 'ops11-env.php', array( 'clean', '--prefix=' . $prefix ) );
	$k5 = $heal();
	ops11_suite_check( 0 === $c['code'] && 0 === $left( $prefix ) && 1 === $k5['code'], 'limpiar borra solo el prefijo y la salud vuelve a rojo' );
	ops11_suite_check( 2 === ops11_suite_run( 'ops11-env.php', array( 'clean', '--prefix=p123456789a_' ) )['code'], 'limpiar rechaza prefijos ajenos a OPS11' );

	echo "OPS11 OK: {$pass_count} comprobaciones\n";
	$code = 0;
} catch ( Throwable $e ) {
	fwrite( STDERR, 'FAIL ' . $e->getMessage() . "\nOPS11 FALLÓ tras {$pass_count} comprobaciones.\n" );
	$code = 1;
} finally {
	if ( '' !== $tmp ) {
		@unlink( $tmp );
	}
	if ( $conn instanceof mysqli ) {
		$r = $conn->query( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" );
		while ( $r instanceof mysqli_result && ( $row = $r->fetch_row() ) ) {
			$conn->query( 'DROP TABLE IF EXISTS `' . $row[0] . '`' );
		}
	} else {
		ops11_suite_run( 'ops11-env.php', array( 'clean', '--prefix=' . $prefix ) );
	}
}
exit( $code );
