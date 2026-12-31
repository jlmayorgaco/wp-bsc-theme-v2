<?php
/**
 * OPS11: siembra, salud y limpieza de datos sintéticos en el MySQL desechable. Lo invoca `tools/chat-env.sh`.
 *
 *   php ops11-env.php seed   [--prefix=ops11seed_] [--threads=5] [--messages=6] [--history=200] [--interrupt-after=N]
 *   php ops11-env.php health [--prefix=ops11seed_]
 *   php ops11-env.php clean  [--prefix=ops11seed_]
 *
 * Idempotente: `seed` borra y recrea solo las tablas de su prefijo y escribe el manifiesto al final, de modo que una siembra
 * interrumpida (`--interrupt-after`) deja la salud en rojo hasta repetirla. No toca otros prefijos ni la base de `bsc.local`.
 * Imprime solo conteos agregados: los textos son sintéticos y nunca se muestran.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

require __DIR__ . '/ops11-lib.php';

const OPS11_SEED_VERSION = 'ops11-seed-1';

/** @param array<string,string> $o Opciones. @return array<string,int> */
function ops11_env_shape( array $o ): array {
	$shape = array();
	foreach ( array( 'threads' => array( 5, 0, 50 ), 'messages' => array( 6, 2, 40 ), 'history' => array( 200, 0, 1000 ), 'interrupt-after' => array( -1, -1, 50 ) ) as $k => [ $default, $min, $max ] ) {
		$v = $o[ $k ] ?? (string) $default;
		if ( ! preg_match( '/^-?[0-9]+$/D', $v ) || (int) $v < $min || (int) $v > $max ) {
			fwrite( STDERR, "--{$k} debe ser un entero entre {$min} y {$max}.\n" );
			exit( 2 );
		}
		$shape[ $k ] = (int) $v;
	}
	$shape['messages'] += $shape['messages'] % 2;
	$shape['history']  += $shape['history'] % 2;
	return $shape;
}

/** Siembra desde cero. @param array<string,int> $shape Forma. */
function ops11_env_seed( mysqli $conn, string $prefix, array $shape ): int {
	$dropped = ops11_drop( $conn, $prefix );
	ops11_install( $conn, $prefix );
	ops11_check( true === $conn->query( "CREATE TABLE `{$prefix}ops11_manifest` (k VARCHAR(32) NOT NULL PRIMARY KEY, v VARCHAR(64) NOT NULL) ENGINE=InnoDB" ), $conn->error );
	$stack = ops11_stack( $conn, $prefix );
	for ( $i = 0; $i < $shape['threads']; ++$i ) {
		if ( $i === $shape['interrupt-after'] ) {
			echo "Siembra interrumpida a propósito tras {$i} hilos: sin manifiesto.\n";
			return 3;
		}
		ops11_seed_history( $stack, 'seed-' . $i, $shape['messages'] );
	}
	if ( $shape['history'] > 0 ) {
		ops11_seed_history( $stack, 'seed-hist', $shape['history'] );
	}
	$expected = array(
		'version'  => OPS11_SEED_VERSION,
		'threads'  => (string) ( $shape['threads'] + ( $shape['history'] > 0 ? 1 : 0 ) ),
		'messages' => (string) ( $shape['threads'] * $shape['messages'] + $shape['history'] ),
		'jobs'     => '0',
	);
	foreach ( $expected as $k => $v ) {
		ops11_check( true === $conn->query( "INSERT INTO `{$prefix}ops11_manifest` (k,v) VALUES ('" . $conn->real_escape_string( $k ) . "','" . $conn->real_escape_string( $v ) . "')" ), $conn->error );
	}
	echo 'Sembrado ' . $prefix . ': ' . $expected['threads'] . ' hilos, ' . $expected['messages'] . ' mensajes sintéticos' . ( $dropped > 0 ? ' (reemplazó ' . $dropped . ' tablas previas)' : '' ) . ".\n";
	return 0;
}

/** Salud del entorno sembrado. */
function ops11_env_health( mysqli $conn, string $prefix ): int {
	$ok    = true;
	$line  = static function ( bool $pass, string $text ) use ( &$ok ): void {
		$ok = $ok && $pass;
		echo ( $pass ? 'PASS ' : 'FAIL ' ) . $text . "\n";
	};
	$r       = $conn->query( 'SELECT VERSION(), DATABASE(), @@global.read_only' );
	$row     = $r instanceof mysqli_result ? $r->fetch_row() : array( '?', '?', '?' );
	$line( str_starts_with( (string) $row[0], '8.' ), 'MySQL ' . $row[0] . ' responde' );
	$line( 1 === preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', (string) $row[1] ), 'base desechable ' . $row[1] );
	$line( '0' === (string) $row[2], 'admite escritura' );
	$tables = ops11_tables( $conn, $prefix );
	$want   = count( OPS11_TABLES ) + 1;
	$line( count( $tables ) === $want, 'tablas del prefijo ' . $prefix . ': ' . count( $tables ) . ' de ' . $want );
	$manifest = array();
	if ( in_array( $prefix . 'ops11_manifest', $tables, true ) ) {
		$r = $conn->query( "SELECT k,v FROM `{$prefix}ops11_manifest`" );
		while ( $r instanceof mysqli_result && ( $m = $r->fetch_row() ) ) {
			$manifest[ (string) $m[0] ] = (string) $m[1];
		}
	}
	$line( OPS11_SEED_VERSION === ( $manifest['version'] ?? '' ), 'manifiesto de siembra ' . ( $manifest['version'] ?? 'ausente (siembra incompleta o interrumpida)' ) );
	if ( count( $tables ) === $want && isset( $manifest['version'] ) ) {
		$threads  = ops11_int( $conn, "SELECT COUNT(*) FROM `{$prefix}bsc_chat_threads`" );
		$messages = ops11_int( $conn, "SELECT COUNT(*) FROM `{$prefix}bsc_chat_messages`" );
		$jobs     = ops11_int( $conn, "SELECT COUNT(*) FROM `{$prefix}bsc_chat_jobs`" );
		$line( (string) $threads === $manifest['threads'] && (string) $messages === $manifest['messages'] && (string) $jobs === $manifest['jobs'], "conteos {$threads} hilos, {$messages} mensajes, {$jobs} trabajos (esperados {$manifest['threads']}, {$manifest['messages']}, {$manifest['jobs']})" );
		$stack = ops11_stack( $conn, $prefix );
		try {
			$rows  = $stack['reader']->threads( 1, 1 );
			$read  = 0;
			foreach ( $rows as $t ) {
				$read += count( $stack['reader']->messages( 1, $t['thread']->id, null, 20, false ) );
			}
			$line( count( $rows ) > 0 && $read > 0, 'la bandeja lista ' . count( $rows ) . ' hilos y descifra ' . $read . ' mensajes' );
		} catch ( Throwable $e ) {
			$line( false, 'la bandeja no pudo leer: ' . $e->getMessage() );
		}
		$bad = ops11_int( $conn, "SELECT COUNT(*) FROM `{$prefix}bsc_chat_messages` m LEFT JOIN `{$prefix}bsc_chat_threads` t ON t.id=m.thread_id WHERE t.id IS NULL" );
		$line( 0 === $bad, 'sin mensajes huérfanos' );
	}
	// Informativo: otros prefijos pueden ser suites en curso de otras ejecuciones. No se tocan.
	$other = ops11_int( $conn, "SELECT COUNT(DISTINCT SUBSTRING_INDEX(TABLE_NAME,'bsc_chat_',1)) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))<>'{$prefix}'" );
	echo 'INFO otros prefijos en la base desechable: ' . $other . " (no se tocan)\n";
	echo $ok ? "Entorno sano.\n" : "Entorno con fallos: ejecutar bash tools/chat-env.sh seed (o reset).\n";
	return $ok ? 0 : 1;
}

$cmd  = $argv[1] ?? '';
$opts = array();
foreach ( array_slice( $argv, 2 ) as $arg ) {
	if ( ! preg_match( '/^--([a-z-]+)=(.*)$/Ds', $arg, $m ) ) {
		fwrite( STDERR, "Argumento no reconocido.\n" );
		exit( 2 );
	}
	$opts[ $m[1] ] = $m[2];
}
$prefix = $opts['prefix'] ?? 'ops11seed_';
if ( ! in_array( $cmd, array( 'seed', 'health', 'clean' ), true ) || ! ops11_prefix_ok( $prefix ) || ! str_starts_with( $prefix, 'ops11' ) ) {
	fwrite( STDERR, "Uso: php ops11-env.php seed|health|clean [--prefix=ops11...]\n" );
	exit( 2 );
}
$shape = ops11_env_shape( $opts );
$conn  = ops11_connect( ops11_env() );
try {
	exit(
		match ( $cmd ) {
			'seed'   => ops11_env_seed( $conn, $prefix, $shape ),
			'health' => ops11_env_health( $conn, $prefix ),
			'clean'  => ( static function () use ( $conn, $prefix ): int {
				echo 'Borradas ' . ops11_drop( $conn, $prefix ) . ' tablas de ' . $prefix . ".\n";
				return 0;
			} )(),
		}
	);
} catch ( Throwable $e ) {
	fwrite( STDERR, 'OPS11 entorno: ' . $e->getMessage() . "\n" );
	exit( 1 );
}
