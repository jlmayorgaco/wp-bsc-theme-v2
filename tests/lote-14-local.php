<?php
/**
 * Lote 14 (FIN01, BOT-03, BOT-04): pruebas del ensayo. Sin WordPress, sin base y sin red.
 *
 * Los dobles sustituyen a los procesos largos para probar el veredicto; los escenarios, el preflight real y el comando completo
 * se ejecutan aparte, de verdad. Los datos sintéticos viven en un directorio temporal propio que se borra al terminar.
 *
 * Uso: bash tools/chat-test.sh --php tests/lote-14-local.php
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) || defined( 'ABSPATH' ) ) {
	exit( 1 );
}

require __DIR__ . '/lote-14-ensayo.php';

$l14t_raiz   = dirname( __DIR__ );
$l14t_tmp    = sys_get_temp_dir() . '/bsc-l14-' . bin2hex( random_bytes( 8 ) );
$l14t_fallos = 0;
$l14t_total  = 0;

if ( ! mkdir( $l14t_tmp, 0700 ) ) {
	fwrite( STDERR, "Sin directorio temporal.\n" );
	exit( 1 );
}
register_shutdown_function(
	static function () use ( $l14t_tmp ): void {
		$nodos = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $l14t_tmp, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $nodos as $nodo ) {
			$nodo->isDir() ? rmdir( $nodo->getPathname() ) : unlink( $nodo->getPathname() );
		}
		rmdir( $l14t_tmp );
	}
);

function l14t( bool $ok, string $que ): void {
	global $l14t_fallos, $l14t_total;
	++$l14t_total;
	$l14t_fallos += $ok ? 0 : 1;
	fwrite( STDOUT, ( $ok ? 'PASS ' : 'FAIL ' ) . $que . "\n" );
}

function l14t_escribir( string $ruta, string $texto ): string {
	if ( ! is_dir( dirname( $ruta ) ) ) {
		mkdir( dirname( $ruta ), 0700, true );
	}
	file_put_contents( $ruta, $texto );
	return $ruta;
}

function l14t_preflight( array $cambios = array() ): array {
	$canal = array( 'configured' => true, 'pending' => array(), 'verified' => true );
	return array_replace(
		array(
			'mode'       => 'supervised',
			'channels'   => array( 'web' => $canal, 'whatsapp' => $canal, 'instagram' => $canal ),
			'providers'  => array( 'deepseek' => 'disabled', 'vision' => 'disabled', 'voice' => 'disabled' ),
			'budget'     => 'ok',
			'service_ok' => true,
		),
		$cambios
	);
}

function l14t_escenarios( ?string $falla = null, ?string $falta = null ): array {
	$canales = array();
	foreach ( L14_CANALES as $canal ) {
		foreach ( array_merge( L14_CASOS_CANAL, 'web' === $canal ? array() : L14_CASOS_PROVEEDOR, L14_CASOS_CAPACIDAD ) as $caso ) {
			if ( $canal . ':' . $caso !== $falta ) {
				$canales[ $canal ][ $caso ] = $canal . ':' . $caso !== $falla;
			}
		}
	}
	return array( 'codigo' => null === $falla ? 0 : 1, 'salida' => json_encode( array( 'canales' => $canales ) ) . "\n" );
}

/** Ejecutor de dobles. El puente de preflight sí se ejecuta de verdad. */
function l14t_doble( string $raiz, array $cambios = array(), array &$llamadas = array() ): Closure {
	return static function ( string $script, array $args, array $env ) use ( $raiz, $cambios, &$llamadas ): array {
		$clave              = str_ends_with( $script, '/run.php' ) ? $args[0] : basename( $script, '.php' );
		$llamadas[ $clave ] = $env;
		if ( isset( $cambios[ $clave ] ) ) {
			return $cambios[ $clave ];
		}
		return match ( $clave ) {
			'lote-14-preflight'     => l14_ejecutar( $raiz, $script, $args, $env ),
			'mocks'                 => array( 'codigo' => 0, 'salida' => '{"mode":"mock","total":28,"failed":0}' . "\n" ),
			'lote-14-escenarios'    => l14t_escenarios(),
			'privacy-review-probes' => array( 'codigo' => 0, 'salida' => "DESCARTADO REV02-A1 sintético\nGuardias fallidas: 0. Hallazgos abiertos: 0.\n" ),
			default                 => array( 'codigo' => 0, 'salida' => $clave . " OK\n" ),
		};
	};
}

function l14t_estado( array $informe, string $id ): ?string {
	foreach ( $informe['items'] ?? array() as $item ) {
		if ( $item['id'] === $id ) {
			return $item['estado'];
		}
	}
	return null;
}

// Árbol de datos sintético con todos los requisitos satisfechos.
$l14t_datos      = $l14t_tmp . '/completo';
$l14t_tablero    = array();
$l14t_evidencias = array();
foreach ( L14_DEPENDENCIAS as $l14t_deps ) {
	foreach ( $l14t_deps as $l14t_dep ) {
		if ( str_contains( $l14t_dep, '-' ) ) {
			$l14t_evidencias[ $l14t_dep ] = '';
		} else {
			$l14t_tablero[ $l14t_dep ] = array( 'status' => 'done', 'reviewer' => 'revision-sintetica' );
		}
	}
}
foreach ( L14_DECLARADOS as $l14t_requisitos ) {
	$l14t_evidencias += array_fill_keys( array_keys( $l14t_requisitos ), '' );
}
foreach ( array_keys( $l14t_evidencias ) as $l14t_id ) {
	$l14t_evidencias[ $l14t_id ] = 'docs/chat-bsc/evidencia/sintetica/' . $l14t_id . '.md';
	l14t_escribir( $l14t_datos . '/' . $l14t_evidencias[ $l14t_id ], "# Sintético\n\nRequisito: {$l14t_id}\n" );
}
l14t_escribir( $l14t_datos . '/docs/chat-bsc/plan/estado.json', json_encode( $l14t_tablero ) );
$l14t_manifiesto = l14t_escribir( $l14t_tmp . '/manifiesto.json', json_encode( array( 'cuentas' => array( 'web' => 'sintetica-web', 'whatsapp' => 'sintetica-wa', 'instagram' => 'sintetica-ig' ), 'evidencias' => $l14t_evidencias ) ) );
$l14t_verificado = l14t_escribir( $l14t_tmp . '/preflight.json', json_encode( l14t_preflight() ) );
$l14t_opciones   = array( 'semilla' => 14, 'manifiesto' => $l14t_manifiesto, 'preflight' => $l14t_verificado );
$l14t_base       = array(
	'BSC_CHAT_TEST_DB_DISPOSABLE' => '1',
	'BSC_CHAT_TEST_DB_HOST'       => '127.0.0.1:33406',
	'BSC_CHAT_TEST_DB_NAME'       => 'bsc_chat_test_main',
	'BSC_CHAT_TEST_DB_USER'       => 'bsc_chat_test',
	'BSC_CHAT_TEST_DB_PASSWORD'   => 'clave-sintetica-que-no-debe-salir',
);
$l14t_env        = l14_entorno_hijo( getenv() ) + $l14t_base;

// 0. Entorno de los hijos: nombres de Windows sin distinguir mayúsculas y lista cerrada para todo lo demás.
$l14t_admitido = array( 'SYSTEMROOT' => 'a', 'SystemRoot' => 'b', 'Path' => 'c', 'PHPRC' => 'd' );
$l14t_privado  = array( 'BSC_CHAT_META_TOKEN' => 'e', 'BSC_CHAT_TEST_DB_PASSWORD' => 'f', 'SYSTEMROOT_EXTRA' => 'g', 'HOME' => 'h' );
l14t( l14_entorno_hijo( $l14t_admitido + $l14t_privado ) === $l14t_admitido, 'SYSTEMROOT y SystemRoot llegan a los hijos; claves y contraseña no' );

// 1. Opciones: no existe forma de pedir más autonomía o tráfico.
l14t( null === l14_opciones( array( '--autonomia=drafted' ) ) && null === l14_opciones( array( '--trafico=100' ) ) && null === l14_opciones( array( '--semilla=1', '--semilla=2' ) ) && null === l14_opciones( array( '--semilla=abc' ) ), 'opciones no admitidas, repetidas o inválidas se rechazan' );
l14t( 14 === l14_opciones( array() )['semilla'], 'semilla por omisión declarada' );

// 2. Rechazos: sin ejecutar nada y sin repetir valores.
$l14t_rechazos = array(
	'clave de proveedor'       => array( array( 'BSC_CHAT_META_TOKEN' => 'valor-privado' ), null, 'valor-privado' ),
	'bandera de canal'         => array( array( 'BSC_CHAT_WEB_ENABLED' => '1' ), null, null ),
	'modo real'                => array( array( 'BSC_MVP_LIVE' => '1' ), null, null ),
	'base fuera de loopback'   => array( array_replace( $l14t_base, array( 'BSC_CHAT_TEST_DB_HOST' => 'db.example.invalid:3306' ) ), null, 'clave-sintetica-que-no-debe-salir' ),
	'teléfono como cuenta'     => array( array(), array( 'cuentas' => array( 'whatsapp' => '573001234567' ) ), '573001234567' ),
	'teléfono disfrazado'      => array( array(), array( 'cuentas' => array( 'whatsapp' => 'sintetica-573001234567' ) ), '573001234567' ),
	'autonomía en manifiesto'  => array( array(), array( 'autonomia' => 'drafted' ), null ),
);
foreach ( $l14t_rechazos as $l14t_nombre => $l14t_caso ) {
	$l14t_llamadas = array();
	$l14t_opc      = $l14t_opciones;
	if ( null !== $l14t_caso[1] ) {
		$l14t_opc['manifiesto'] = l14t_escribir( $l14t_tmp . '/rechazo.json', json_encode( $l14t_caso[1] ) );
	}
	$l14t_r = l14_ensayar( $l14t_opc, $l14t_raiz, $l14t_datos, $l14t_caso[0], l14t_doble( $l14t_raiz, array(), $l14t_llamadas ) );
	l14t( 64 === $l14t_r['codigo'] && array() === $l14t_llamadas && ( null === $l14t_caso[2] || ! str_contains( json_encode( $l14t_r['informe'] ), $l14t_caso[2] ) ), 'rechaza ' . $l14t_nombre );
}
$l14t_r = l14_ensayar( array_replace( $l14t_opciones, array( 'manifiesto' => $l14t_tmp . '/no-existe.json' ) ), $l14t_raiz, $l14t_datos, array(), l14t_doble( $l14t_raiz ) );
l14t( 64 === $l14t_r['codigo'], 'rechaza un manifiesto ilegible' );

// 3. Requisitos ausentes: nunca verde.
$l14t_vacio = l14_ensayar( array( 'semilla' => 14, 'manifiesto' => null, 'preflight' => null ), $l14t_raiz, $l14t_tmp . '/vacio', l14_entorno_hijo( getenv() ), l14t_doble( $l14t_raiz ) );
$l14t_i     = $l14t_vacio['informe'];
l14t( 2 === $l14t_vacio['codigo'] && 'bloqueado' === $l14t_i['resultado'] && array( 'bloqueado' ) === array_values( array_unique( $l14t_i['fichas'] ) ), 'sin requisitos: salida 2 en las tres fichas' );
l14t( 'pendiente' === l14t_estado( $l14t_i, 'dep:REV01' ) && 'pendiente' === l14t_estado( $l14t_i, 'dep:OPS-01' ) && 'omitido' === l14t_estado( $l14t_i, 'playwright' ) && 'omitido' === l14t_estado( $l14t_i, 'suite:CAN03' ) && 'omitido' === l14t_estado( $l14t_i, 'preflight' ), 'cada ausencia aparece con su estado' );
l14t( array() === array_filter( $l14t_i['items'], static fn( array $item ): bool => 'ok' !== $item['estado'] && '' === $item['motivo'] ), 'todo lo no aprobado lleva motivo' );

// 4. Con todo presente y en verde, lo declarado sigue por revisar. La base llega a las suites y a nadie más.
$l14t_llamadas = array();
$l14t_ok       = l14_ensayar( $l14t_opciones, $l14t_raiz, $l14t_datos, $l14t_env, l14t_doble( $l14t_raiz, array(), $l14t_llamadas ) );
l14t( 3 === $l14t_ok['codigo'] && 'por_revisar' === $l14t_ok['informe']['resultado'] && array( 'por_revisar' ) === array_values( array_unique( $l14t_ok['informe']['fichas'] ) ), 'con todo declarado y los procesos en verde: por revisar, nunca verde' );
$l14t_declarables = array_merge( array( 'dep:BOT-02', 'dep:BOT-03', 'dep:OPS-01' ), ...array_values( array_map( 'array_keys', L14_DECLARADOS ) ) );
l14t( array( 'declarado' ) === array_values( array_unique( array_map( static fn( string $id ): ?string => l14t_estado( $l14t_ok['informe'], $id ), $l14t_declarables ) ) ), 'ningún documento declarado cuenta como ok' );
l14t( 'ok' === l14t_estado( $l14t_ok['informe'], 'dep:REV01' ), 'un cierre revisado en el tablero sí cuenta como ok' );
$l14t_item = static fn( string ...$estados ): array => array_map( static fn( string $estado ): array => array( 'estado' => $estado ), $estados );
l14t( 'verde' === l14_veredicto( $l14t_item( 'ok' ) ) && 'por_revisar' === l14_veredicto( $l14t_item( 'ok', 'declarado' ) ) && 'bloqueado' === l14_veredicto( $l14t_item( 'declarado', 'omitido' ) ) && 'fallo' === l14_veredicto( $l14t_item( 'declarado', 'omitido', 'fallo' ) ) && 'bloqueado' === l14_veredicto( array() ), 'precedencia: fallo, bloqueado, por revisar y verde' );
l14t( isset( $l14t_llamadas['CAN03']['BSC_CHAT_TEST_DB_PASSWORD'] ) && ! isset( $l14t_llamadas['mocks']['BSC_CHAT_TEST_DB_PASSWORD'] ) && ! isset( $l14t_llamadas['lote-14-preflight']['BSC_CHAT_TEST_DB_PASSWORD'] ), 'la base desechable solo llega a las suites' );
l14t( ! str_contains( json_encode( $l14t_ok['informe'] ), 'clave-sintetica-que-no-debe-salir' ), 'la clave de la base no sale en el informe' );
l14t( 'verificado' === $l14t_ok['informe']['actas']['instagram']['preflight'] && 'ok' === $l14t_ok['informe']['actas']['web']['comprobaciones']['toma_detiene_bot'], 'hay acta por canal' );

// 5. Omisiones y huecos: salida 2, aunque el proceso haya salido con 0.
$l14t_correr = static fn( array $cambios ): array => l14_ensayar( $l14t_opciones, $l14t_raiz, $l14t_datos, $l14t_env, l14t_doble( $l14t_raiz, $cambios ) );
$l14t_r      = $l14t_correr( array( 'OPS09' => array( 'codigo' => 0, 'salida' => "OPS09 OK\nOPS09 SQL omitido, requiere MySQL desechable autorizado.\n" ) ) );
l14t( 2 === $l14t_r['codigo'] && 'omitido' === l14t_estado( $l14t_r['informe'], 'suite:OPS09' ), 'una suite que sale en 0 pero omite SQL no es verde' );
$l14t_r = $l14t_correr( array( 'CAN01' => array( 'codigo' => 0, 'salida' => "CAN01 OK\nCAN01 casos SQL omitidos.\n" ) ) );
l14t( 2 === $l14t_r['codigo'] && 'omitido' === l14t_estado( $l14t_r['informe'], 'suite:CAN01' ), 'una omisión en plural tampoco es verde' );
$l14t_r = $l14t_correr( array( 'lote-14-escenarios' => l14t_escenarios( null, 'whatsapp:caida_sin_reenvio' ) ) );
l14t( 2 === $l14t_r['codigo'] && 'omitido' === l14t_estado( $l14t_r['informe'], 'canal:whatsapp:caida_sin_reenvio' ), 'un caso que no corrió queda omitido' );
$l14t_r = $l14t_correr( array( 'privacy-review-probes' => array( 'codigo' => 0, 'salida' => "CONFIRMADO REV02-A1 sintético\nGuardias fallidas: 0. Hallazgos abiertos: 1.\n" ) ) );
l14t( 2 === $l14t_r['codigo'] && 'bloqueado' === $l14t_r['informe']['fichas']['BOT-04'] && 'por_revisar' === $l14t_r['informe']['fichas']['BOT-03'], 'REV02-A1 abierto bloquea BOT-04' );
$l14t_sin_marca = l14t_escribir( $l14t_datos . '/' . $l14t_evidencias['turnos'], "# Documento que no nombra el requisito\n" );
$l14t_r         = $l14t_correr( array() );
l14t( 2 === $l14t_r['codigo'] && 'pendiente' === l14t_estado( $l14t_r['informe'], 'turnos' ), 'apuntar a un documento cualquiera no satisface un requisito' );
l14t_escribir( $l14t_sin_marca, "Requisito: turnos\nEstado: pendiente de decidir.\n" );
$l14t_r = $l14t_correr( array() );
l14t( 3 === $l14t_r['codigo'] && 'declarado' === l14t_estado( $l14t_r['informe'], 'turnos' ), 'un documento que dice «pendiente» no da ok' );
l14t_escribir( $l14t_sin_marca, "Requisito: turnos\n" );

// 6. Fallos: salida 1.
$l14t_malos = array(
	'contratos en rojo'          => array( 'mocks' => array( 'codigo' => 1, 'salida' => '{"total":28,"failed":1}' ) ),
	'contratos sin resultado'    => array( 'mocks' => array( 'codigo' => 0, 'salida' => '' ) ),
	'toma que no detiene al bot' => array( 'lote-14-escenarios' => l14t_escenarios( 'web:toma_detiene_bot' ) ),
	'escenarios interrumpidos'   => array( 'lote-14-escenarios' => array( 'codigo' => 255, 'salida' => 'corte' ) ),
	'suite muda'                 => array( 'SUP01' => array( 'codigo' => 0, 'salida' => '' ) ),
	'suite con aviso de PHP'     => array( 'SUP02' => array( 'codigo' => 0, 'salida' => "Warning: sintético\nSUP02 OK\n" ) ),
	'suite en rojo'              => array( 'CAN01' => array( 'codigo' => 1, 'salida' => 'x' ) ),
	'guardia de autonomía'       => array( 'privacy-review-probes' => array( 'codigo' => 1, 'salida' => 'Guardias fallidas: 1.' ) ),
);
foreach ( $l14t_malos as $l14t_nombre => $l14t_cambios ) {
	l14t( 1 === $l14t_correr( $l14t_cambios )['codigo'], 'fallo detectado: ' . $l14t_nombre );
}
$l14t_r     = $l14t_correr( array( 'mocks' => array( 'codigo' => 1, 'salida' => '{"total":28,"failed":1,"checks":{"atribucion":{"integration/BI09":false},"chat_web":{"unit/IA94":true}}}' ) ) );
$l14t_mocks = array_column( $l14t_r['informe']['items'], 'motivo', 'id' )['mocks'];
l14t( str_contains( $l14t_mocks, 'integration/BI09' ) && ! str_contains( $l14t_mocks, 'IA94' ), 'el informe nombra solo el contrato que falla' );

// 7. Reintento: sin estado guardado; tras un fallo, la repetición limpia da lo mismo que la primera.
l14t( $l14t_correr( array() ) === $l14t_ok, 'reintento tras fallos: mismo informe' );

// 8. Preflight con el comando real.
$l14t_pre = static function ( string $texto ) use ( $l14t_tmp, $l14t_opciones, $l14t_raiz, $l14t_datos, $l14t_env ): array {
	$opciones = array_replace( $l14t_opciones, array( 'preflight' => l14t_escribir( $l14t_tmp . '/pre.json', $texto ) ) );
	return l14_ensayar( $opciones, $l14t_raiz, $l14t_datos, $l14t_env, l14t_doble( $l14t_raiz ) )['informe'];
};
l14t( 'ok' === l14t_estado( $l14t_pre( "\xEF\xBB\xBF" . json_encode( l14t_preflight() ) ), 'preflight' ), 'un preflight válido guardado con BOM pasa' );
l14t( 'ok' === l14t_estado( $l14t_pre( str_repeat( ' ', 70000 ) . json_encode( l14t_preflight() ) ), 'preflight' ), 'un preflight válido de más de 64 KB pasa' );
$l14t_dos = l14t_preflight()['channels'];
unset( $l14t_dos['instagram'] );
l14t( 'pendiente' === l14t_estado( $l14t_pre( json_encode( l14t_preflight( array( 'mode' => 'simulation' ) ) ) ), 'preflight' ), 'simulación no acredita los canales' );
l14t( 'pendiente' === l14t_estado( $l14t_pre( json_encode( l14t_preflight( array( 'service_ok' => false ) ) ) ), 'preflight' ), 'servicio con problemas queda pendiente' );
l14t( 'pendiente' === l14t_estado( $l14t_pre( json_encode( l14t_preflight( array( 'budget' => 'exhausted' ) ) ) ), 'preflight' ), 'presupuesto agotado queda pendiente' );
l14t( 'pendiente' === l14t_estado( $l14t_pre( json_encode( l14t_preflight( array( 'channels' => $l14t_dos ) ) ) ), 'preflight' ), 'falta un canal' );
l14t( 'pendiente' === l14t_estado( $l14t_pre( json_encode( l14t_preflight( array( 'channels' => array() ) ) ) ), 'preflight' ), 'lista de canales vacía no pasa' );
l14t( 'fallo' === l14t_estado( $l14t_pre( 'no es json' ), 'preflight' ), 'archivo inválido falla' );

// 9. Escenarios reales sobre las clases del chat.
foreach ( array( '14', '2027' ) as $l14t_semilla ) {
	$l14t_r = l14_ejecutar( $l14t_raiz, 'tests/lote-14-escenarios.php', array( $l14t_semilla ), l14_entorno_hijo( getenv() ) );
	$l14t_j = l14_linea_json( $l14t_r['salida'] );
	$l14t_e = array_column( l14_escenarios( (int) $l14t_semilla, $l14t_r ), 'estado', 'id' );
	$l14t_m = array_keys( array_filter( $l14t_e, static fn( string $estado ): bool => 'ok' !== $estado ) );
	l14t( 0 === $l14t_r['codigo'] && array() === $l14t_m && 3 === count( $l14t_j['canales'] ?? array() ), 'escenarios reales, semilla ' . $l14t_semilla . ( array() === $l14t_m ? '' : ': ' . implode( ', ', $l14t_m ) . ' ' . $l14t_r['salida'] ) );
	l14t( ! isset( $l14t_j['canales']['web']['reanudar_exige_conciliar'] ) && ! isset( $l14t_j['canales']['web']['ventana_cerrada_no_sale'] ), 'web no simula una conciliación ni una ventana que el producto no tiene' );
	l14t( true === ( $l14t_j['canales']['web']['sin_permiso_no_sale'] ?? null ) && true === ( $l14t_j['canales']['whatsapp']['ventana_cerrada_no_sale'] ?? null ) && true === ( $l14t_j['canales']['instagram']['ventana_cerrada_no_sale'] ?? null ), 'sin permiso o con la ventana cerrada no sale nada' );
	l14t( l14_ejecutar( $l14t_raiz, 'tests/lote-14-escenarios.php', array( $l14t_semilla ), l14_entorno_hijo( getenv() ) ) === $l14t_r, 'misma semilla, misma salida' );
}

// 10. Comando completo sobre este árbol, sin dobles.
$l14t_r = l14_ejecutar( $l14t_raiz, 'tests/lote-14-ensayo.php', array( '--semilla=14' ), l14_entorno_hijo( getenv() ) );
$l14t_j = json_decode( (string) strstr( $l14t_r['salida'], '{' ), true );
l14t( is_array( $l14t_j ) && in_array( $l14t_r['codigo'], array( 1, 2 ), true ) && L14_CODIGOS[ $l14t_j['resultado'] ] === $l14t_r['codigo'], 'sin base ni preflight el comando nunca sale en 0' );
l14t( 14 === ( $l14t_j['semilla'] ?? null ) && 64 === strlen( $l14t_j['version']['huella'] ?? '' ) && array_key_exists( 'commit', $l14t_j['version'] ?? array() ) && count( $l14t_j['comandos'] ?? array() ) > 3, 'incluye versión, semilla y comandos' );
// En JSON una barra invertida viaja doble: primero se reducen las dobles.
$l14t_plano = str_replace( array( '\\\\', '\\' ), '/', $l14t_r['salida'] );
l14t( ! str_contains( $l14t_plano, str_replace( '\\', '/', $l14t_raiz ) ), 'la salida no contiene rutas locales' );
$l14t_rojos = array_column( array_filter( $l14t_j['items'] ?? array(), static fn( array $item ): bool => 'fallo' === $item['estado'] ), 'motivo', 'id' );
foreach ( $l14t_rojos as $l14t_id => $l14t_motivo ) {
	fwrite( STDERR, 'AVISO: en fallo en este árbol: ' . $l14t_id . '. ' . $l14t_motivo . "\n" );
}
l14t( array() === $l14t_rojos, 'las comprobaciones locales que sí corren están en verde en este árbol' );
$l14t_r = l14_ejecutar( $l14t_raiz, 'tests/lote-14-ensayo.php', array( '--elevar-autonomia=1' ), l14_entorno_hijo( getenv() ) );
l14t( 64 === $l14t_r['codigo'], 'el comando rechaza opciones de elevación' );

fwrite( STDOUT, ( $l14t_total - $l14t_fallos ) . '/' . $l14t_total . " comprobaciones del lote 14.\n" );
exit( 0 === $l14t_fallos ? 0 : 1 );
