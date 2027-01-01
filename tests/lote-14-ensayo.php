<?php
/**
 * Lote 14 · FIN01 (#261), BOT-03 (#185) y BOT-04 (#187): ensayo local, solo por CLI, que nunca da verde con algo sin probar.
 * Un documento declarado no es una prueba: queda como `declarado` y hay que revisarlo.
 *
 * Reúne lo que ya existe (mocks.php, suites del chat, sondas REV02 y `wp bsc-chat preflight`), recorre traspaso, caída,
 * conciliación e interruptores sobre las clases reales y comprueba los requisitos de cada ficha. No escribe archivos del árbol,
 * no activa nada, no cambia autonomía ni tráfico y no cierra fichas. Imprime un JSON sin rutas ni credenciales.
 *
 * Red: los hijos directos corren sin cURL ni sockets salientes. La suite que `run.php` abre en otro proceso no hereda esa
 * restricción: ahí la garantía son sus dobles y el entorno sin credenciales del chat.
 *
 * Uso:  php tests/lote-14-ensayo.php [--semilla=14] [--manifiesto=<archivo.json>] [--preflight=<salida de preflight.json>]
 * Salida: 0 todo ejecutado o cerrado con revisión en el tablero · 1 algo falla · 2 falta un requisito o se omitió una prueba ·
 * 3 nada falta, pero hay evidencia solo declarada por revisar · 64 entrada rechazada.
 * Con los requisitos actuales ninguna ficha llega a 0: cada una tiene requisitos que el ensayo no ejecuta ni lee del tablero.
 *
 * El manifiesto solo admite `cuentas` (identificadores `sintetica-…`) y `evidencias` (requisito => ruta `docs/….md` que
 * contenga una línea `Requisito: <requisito>`). El ensayo comprueba que la evidencia existe, no su contenido.
 * `cuentas` es solo una barrera de entrada: rechaza identificadores reales y ningún escenario los usa.
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) || defined( 'ABSPATH' ) ) {
	exit( 64 );
}

const L14_CANALES = array( 'web', 'whatsapp', 'instagram' );

const L14_CASOS_CANAL     = array( 'envio_base', 'sin_permiso_no_sale', 'toma_detiene_bot', 'asesora_responde', 'toma_ajena_y_doble', 'reintento_seguro', 'caida_sin_reenvio', 'pausa_detiene_y_vuelve' );
const L14_CASOS_PROVEEDOR = array( 'ventana_cerrada_no_sale', 'reanudar_exige_conciliar', 'acuse_no_retrocede' );
const L14_CASOS_CAPACIDAD = array( 'defecto_sugerencia', 'intencion_bloqueada', 'sin_muestra_no_sube', 'apagar_solo_una', 'bajada_por_descartes' );

/** Suite => exige MySQL desechable. OPS09 corre sin base, pero declara omitida su parte SQL. */
const L14_SUITES = array( 'SUP01' => false, 'SUP02' => false, 'OPS09' => false, 'CAN01' => true, 'CAN03' => true, 'IA15' => true, 'CON04' => true );

/** Dependencias de cada ficha según su especificación. Las del tablero Chat se leen de estado.json. */
const L14_DEPENDENCIAS = array(
	'FIN01'  => array( 'REV01', 'REV02', 'OPS11' ),
	'BOT-03' => array( 'BOT-02', 'FIN01', 'STG01', 'QA06', 'QA05', 'VT19', 'LAN01', 'LAN02' ),
	'BOT-04' => array( 'BOT-03', 'OPS-01', 'LAN03', 'LAN04' ),
);

/** Lo que el ensayo no ejecuta ni decide: solo cuenta con evidencia declarada. */
const L14_DECLARADOS = array(
	'FIN01'  => array(
		'activos'                => 'npm run check',
		'suites_completas'       => 'bash tools/chat-test.sh',
		'playwright'             => 'recorridos Playwright de Chat BSC',
		'matriz_qa12'            => 'matriz completa de QA12',
		'instalacion_limpia'     => 'instalación limpia con Practicar sin clave ni gasto',
		'actualizacion_cola'     => 'actualización y cola con el administrador cerrado',
		'desactivacion'          => 'desactivar retira recursos y conserva datos',
		'revision_independiente' => 'revisión independiente enlazada',
	),
	'BOT-03' => array(
		'turnos'          => 'turnos de atención',
		'tiempo_objetivo' => 'tiempo objetivo de respuesta',
		'alertas_cola'    => 'alertas de cola',
		'tope_ia'         => 'tope de gasto de IA',
		'numero_familia'  => 'confirmación del número que usa la familia (sin escribirlo)',
		'plan_retorno'    => 'plan de retorno',
	),
	'BOT-04' => array(
		'cohortes'        => 'Web al 10 % y ampliación por cohortes con grupo comparable',
		'auditoria_hilos' => 'auditoría de los primeros 20 hilos por nivel y de incidentes',
		'p95_checkout'    => 'límite y medición p95 de checkout',
		'cierre_neto'     => 'cierre neto frente a atención habitual',
	),
);

const L14_CODIGOS = array( 'verde' => 0, 'fallo' => 1, 'bloqueado' => 2, 'por_revisar' => 3, 'rechazado' => 64 );

/**
 * @param list<string> $args Argumentos sin el nombre del script.
 * @return array{semilla:int,manifiesto:?string,preflight:?string}|null Null ante cualquier opción no admitida.
 */
function l14_opciones( array $args ): ?array {
	$opciones = array();
	foreach ( $args as $arg ) {
		if ( 1 !== preg_match( '/^--(semilla|manifiesto|preflight)=(.+)$/D', $arg, $m ) || isset( $opciones[ $m[1] ] ) ) {
			return null;
		}
		$opciones[ $m[1] ] = $m[2];
	}
	$semilla = $opciones['semilla'] ?? '14';
	if ( 1 !== preg_match( '/^[0-9]{1,9}$/D', $semilla ) ) {
		return null;
	}
	return array( 'semilla' => (int) $semilla, 'manifiesto' => $opciones['manifiesto'] ?? null, 'preflight' => $opciones['preflight'] ?? null );
}

/** @return array<string,mixed>|null */
function l14_json( string $archivo ): ?array {
	$texto = is_file( $archivo ) ? file_get_contents( $archivo, false, null, 0, 1048576 ) : false;
	$datos = false === $texto ? null : json_decode( ltrim( $texto, "\xEF\xBB\xBF" ), true );
	return is_array( $datos ) ? $datos : null;
}

/**
 * Motivos para no empezar. Solo nombra variables y claves, nunca sus valores.
 *
 * @param array<string,string>     $env        Entorno del proceso.
 * @param array<string,mixed>|null $manifiesto Manifiesto leído.
 * @return list<string>
 */
function l14_rechazos( array $env, ?array $manifiesto ): array {
	$motivos = array();
	foreach ( $env as $nombre => $valor ) {
		$nombre = (string) $nombre;
		if ( ( str_starts_with( $nombre, 'BSC_CHAT_' ) && ! str_starts_with( $nombre, 'BSC_CHAT_TEST_DB_' ) && '' !== $valor )
			|| ( 'BSC_MVP_LIVE' === $nombre && '' !== $valor && '0' !== $valor ) ) {
			$motivos[] = 'El entorno trae ' . preg_replace( '/[^A-Z0-9_]/', '', $nombre ) . ': el ensayo no usa cuentas, banderas ni claves del chat.';
		}
	}
	if ( isset( $env['BSC_CHAT_TEST_DB_DISPOSABLE'] ) && '' !== $env['BSC_CHAT_TEST_DB_DISPOSABLE'] && null === l14_base( $env ) ) {
		$motivos[] = 'La base indicada no es un MySQL desechable de loopback (bsc_chat_test_*, sin root).';
	}
	if ( null === $manifiesto ) {
		return $motivos;
	}
	if ( array() !== array_diff( array_keys( $manifiesto ), array( 'cuentas', 'evidencias' ) ) ) {
		$motivos[] = 'El manifiesto solo admite cuentas y evidencias; autonomía, tráfico y credenciales no se configuran aquí.';
	}
	foreach ( (array) ( $manifiesto['cuentas'] ?? array() ) as $canal => $cuenta ) {
		if ( ! in_array( $canal, L14_CANALES, true ) || ! is_string( $cuenta )
			|| 1 !== preg_match( '/^sintetic[ao]-[a-z0-9-]{1,32}$/D', $cuenta ) || 1 === preg_match( '/[0-9]{7}/', $cuenta ) ) {
			$motivos[] = 'Cuenta no sintética o canal desconocido en el manifiesto.';
			break;
		}
	}
	return $motivos;
}

/** @return array<string,string>|null Variables de la base desechable, o null si no hay una válida. */
function l14_base( array $env ): ?array {
	$base = array();
	foreach ( array( 'DISPOSABLE', 'HOST', 'NAME', 'USER', 'PASSWORD' ) as $parte ) {
		$base[ 'BSC_CHAT_TEST_DB_' . $parte ] = (string) ( $env[ 'BSC_CHAT_TEST_DB_' . $parte ] ?? '' );
	}
	$valida = '1' === $base['BSC_CHAT_TEST_DB_DISPOSABLE']
		&& 1 === preg_match( '/^127\.0\.0\.1:[1-9][0-9]{3,4}$/D', $base['BSC_CHAT_TEST_DB_HOST'] )
		&& 1 === preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $base['BSC_CHAT_TEST_DB_NAME'] )
		&& ! in_array( strtolower( $base['BSC_CHAT_TEST_DB_USER'] ), array( '', 'root' ), true )
		&& '' !== $base['BSC_CHAT_TEST_DB_PASSWORD'];
	return $valida ? $base : null;
}

/**
 * Entorno cerrado para los procesos hijos. Los nombres se comparan sin distinguir mayúsculas: Git Bash entrega `SYSTEMROOT`
 * y, sin esa variable, Windows puede no abrir sockets, tampoco hacia el MySQL de loopback.
 *
 * @return array<string,string>
 */
function l14_entorno_hijo( array $env ): array {
	$admitidas = array( 'path', 'systemroot', 'windir', 'temp', 'tmp', 'tmpdir', 'phprc', 'lang' );
	return array_filter( $env, static fn( int|string $nombre ): bool => in_array( strtolower( (string) $nombre ), $admitidas, true ), ARRAY_FILTER_USE_KEY );
}

/**
 * @param list<string>         $args Argumentos del hijo.
 * @param array<string,string> $env  Entorno del hijo.
 * @return array{codigo:int,salida:string}
 */
function l14_ejecutar( string $raiz, string $script, array $args, array $env ): array {
	$log = tmpfile();
	if ( false === $log || ! is_file( $raiz . '/' . $script ) ) {
		return array( 'codigo' => 127, 'salida' => '' );
	}
	$cmd  = array_merge(
		array( PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'auto_append_file=', '-d', 'allow_url_fopen=0', '-d', 'disable_functions=curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,socket_connect', $raiz . '/' . $script ),
		$args
	);
	$proc = proc_open( $cmd, array( 0 => STDIN, 1 => $log, 2 => $log ), $pipes, $raiz, $env );
	$code = is_resource( $proc ) ? proc_close( $proc ) : 127;
	rewind( $log );
	$salida = (string) stream_get_contents( $log );
	fclose( $log );
	return array( 'codigo' => $code, 'salida' => $salida );
}

/** @return array<string,mixed>|null Última línea JSON de una salida. */
function l14_linea_json( string $salida ): ?array {
	foreach ( array_reverse( preg_split( '/\R/', trim( $salida ) ) ) as $linea ) {
		$datos = str_starts_with( $linea, '{' ) ? json_decode( $linea, true ) : null;
		if ( is_array( $datos ) ) {
			return $datos;
		}
	}
	return null;
}

/** @return array{id:string,fichas:list<string>,estado:string,motivo:string} */
function l14_item( string $id, array $fichas, string $estado, string $motivo = '' ): array {
	return array( 'id' => $id, 'fichas' => $fichas, 'estado' => $estado, 'motivo' => $motivo );
}

/** Sin elementos, o con algo pendiente u omitido, está bloqueado. Lo solo declarado nunca es verde. */
function l14_veredicto( array $items ): string {
	$estados = array_column( $items, 'estado' );
	if ( in_array( 'fallo', $estados, true ) ) {
		return 'fallo';
	}
	if ( array() === $estados || array() !== array_diff( $estados, array( 'ok', 'declarado' ) ) ) {
		return 'bloqueado';
	}
	return in_array( 'declarado', $estados, true ) ? 'por_revisar' : 'verde';
}

/** El código de salida 0 no basta: una suite muda, con avisos o que declara omisiones no cuenta como aprobada. */
function l14_suite( string $id, array $r ): array {
	$fichas = array( 'FIN01', 'BOT-03', 'BOT-04' );
	$ver    = 'Ver detalle con «bash tools/chat-test.sh ' . $id . '».';
	if ( 0 !== $r['codigo'] ) {
		return l14_item( 'suite:' . $id, $fichas, 'fallo', 'Salida ' . $r['codigo'] . '. ' . $ver );
	}
	if ( '' === trim( $r['salida'] ) || 1 === preg_match( '/^(?:PHP )?(?:Warning|Fatal error|Parse error|Notice):/m', $r['salida'] ) ) {
		return l14_item( 'suite:' . $id, $fichas, 'fallo', 'Sin salida o con avisos de PHP. ' . $ver );
	}
	if ( 1 === preg_match( '/^\s*(?:SKIP\b|[A-Z]+[0-9]{2}\b.*\bomitid[oa]s?\b)/mi', $r['salida'] ) ) {
		return l14_item( 'suite:' . $id, $fichas, 'omitido', 'La suite declaró pruebas omitidas. ' . $ver );
	}
	return l14_item( 'suite:' . $id, $fichas, 'ok' );
}

/** @return list<array<string,mixed>> */
function l14_escenarios( int $semilla, array $r ): array {
	$datos = l14_linea_json( $r['salida'] );
	$items = array();
	$mal   = false;
	foreach ( L14_CANALES as $canal ) {
		$casos = array_merge( L14_CASOS_CANAL, 'web' === $canal ? array() : L14_CASOS_PROVEEDOR, L14_CASOS_CAPACIDAD );
		foreach ( $casos as $caso ) {
			$valor   = $datos['canales'][ $canal ][ $caso ] ?? null;
			$fichas  = in_array( $caso, L14_CASOS_CAPACIDAD, true ) ? array( 'FIN01', 'BOT-04' ) : array( 'FIN01', 'BOT-03' );
			$estado  = true === $valor ? 'ok' : ( false === $valor ? 'fallo' : 'omitido' );
			$mal     = $mal || 'fallo' === $estado;
			$items[] = l14_item( 'canal:' . $canal . ':' . $caso, $fichas, $estado, 'ok' === $estado ? '' : 'Repetir: php tests/lote-14-escenarios.php ' . $semilla );
		}
	}
	if ( null === $datos || ( 0 !== $r['codigo'] && ! $mal ) ) {
		$items[] = l14_item( 'escenarios', array( 'FIN01', 'BOT-03', 'BOT-04' ), 'fallo', 'Los escenarios terminaron sin un resultado válido.' );
	}
	return $items;
}

/** Evidencia declarada: un documento propio del repositorio que nombre el requisito. */
function l14_declarado( string $datos, ?array $manifiesto, string $id ): ?string {
	$ruta = $manifiesto['evidencias'][ $id ] ?? null;
	if ( ! is_string( $ruta ) || 1 !== preg_match( '#^docs/[A-Za-z0-9_/-]+\.md$#D', $ruta ) || ! is_file( $datos . '/' . $ruta ) ) {
		return null;
	}
	$texto = (string) file_get_contents( $datos . '/' . $ruta, false, null, 0, 1048576 );
	return 1 === preg_match( '/^Requisito: ' . preg_quote( $id, '/' ) . '\r?$/m', $texto ) ? $ruta : null;
}

/** @return list<array<string,mixed>> Dependencias y decisiones de cada ficha. */
function l14_requisitos( string $datos, ?array $manifiesto ): array {
	$tablero = l14_json( $datos . '/docs/chat-bsc/plan/estado.json' ) ?? array();
	$items   = array();
	foreach ( L14_DEPENDENCIAS as $ficha => $dependencias ) {
		foreach ( $dependencias as $dep ) {
			$del_tablero = 1 === preg_match( '/^[A-Z]+[0-9]{2}$/D', $dep );
			if ( $del_tablero ) {
				$cerrada = 'done' === ( $tablero[ $dep ]['status'] ?? null ) && '' !== (string) ( $tablero[ $dep ]['reviewer'] ?? '' );
				$items[] = l14_item( 'dep:' . $dep, array( $ficha ), $cerrada ? 'ok' : 'pendiente', $cerrada ? '' : $dep . ' no tiene cierre revisado en estado.json.' );
				continue;
			}
			$ruta    = l14_declarado( $datos, $manifiesto, $dep );
			$items[] = l14_item( 'dep:' . $dep, array( $ficha ), null === $ruta ? 'pendiente' : 'declarado', null === $ruta ? 'Falta evidencia de ' . $dep . '.' : 'Declarado en ' . $ruta . ' (contenido sin verificar).' );
		}
	}
	foreach ( L14_DECLARADOS as $ficha => $requisitos ) {
		foreach ( $requisitos as $id => $descripcion ) {
			$ruta    = l14_declarado( $datos, $manifiesto, $id );
			$estado  = null !== $ruta ? 'declarado' : ( 'FIN01' === $ficha ? 'omitido' : 'pendiente' );
			$motivo  = null !== $ruta ? 'Declarado en ' . $ruta . ' (contenido sin verificar).' : ( 'FIN01' === $ficha ? 'No ejecutado por el ensayo: ' : 'Falta decidir o medir: ' ) . $descripcion . '.';
			$items[] = l14_item( $id, array( $ficha ), $estado, $motivo );
		}
	}
	return $items;
}

/**
 * Criterios de `wp bsc-chat preflight --check` sobre una salida guardada. Exige los tres canales: el comando por sí solo
 * daría por buena una lista vacía.
 *
 * @return array{0:array<string,mixed>,1:array<string,string>} Elemento y estado de verificación por canal.
 */
function l14_preflight( ?string $archivo, callable $ejecutor, array $env ): array {
	$sin_dato = array_fill_keys( L14_CANALES, 'sin_dato' );
	$item     = static fn( string $estado, string $motivo = '' ): array => l14_item( 'preflight', array( 'BOT-03' ), $estado, $motivo );
	if ( null === $archivo ) {
		return array( $item( 'omitido', 'Falta la salida de «wp bsc-chat preflight» de una copia de ensayo (--preflight).' ), $sin_dato );
	}
	$datos  = l14_json( $archivo );
	$forma  = null !== $datos && is_string( $datos['mode'] ?? null ) && is_array( $datos['channels'] ?? null )
		&& is_array( $datos['providers'] ?? null ) && is_string( $datos['budget'] ?? null ) && is_bool( $datos['service_ok'] ?? null );
	if ( ! $forma ) {
		return array( $item( 'fallo', 'El archivo no es una salida de preflight.' ), $sin_dato );
	}
	$canales = $sin_dato;
	$faltan  = array();
	foreach ( L14_CANALES as $canal ) {
		$c = $datos['channels'][ $canal ] ?? null;
		if ( ! is_array( $c ) || ! is_bool( $c['verified'] ?? null ) ) {
			$faltan[] = $canal . ' ausente';
			continue;
		}
		$canales[ $canal ] = $c['verified'] ? 'verificado' : 'sin_verificar';
		if ( ! $c['verified'] ) {
			$pasos    = preg_grep( '/^[a-z0-9_]{1,40}$/D', array_filter( (array) ( $c['pending'] ?? array() ), 'is_string' ) );
			$faltan[] = $canal . ' sin verificar' . ( array() === $pasos ? '' : ' (' . implode( ', ', $pasos ) . ')' );
		}
	}
	$r = $ejecutor( 'tests/lote-14-preflight.php', array( (string) realpath( $archivo ) ), l14_entorno_hijo( $env ) );
	if ( 0 === $r['codigo'] && array() === $faltan ) {
		return array( $item( 'ok' ), $canales );
	}
	if ( ! in_array( $r['codigo'], array( 0, 1 ), true ) ) {
		return array( $item( 'fallo', 'No se pudo evaluar el preflight.' ), $canales );
	}
	$motivo = array() === $faltan ? 'revisar modo supervisado, servicio, proveedores y presupuesto' : implode( '; ', $faltan );
	return array( $item( 'pendiente', 'El preflight no pasa --check: ' . $motivo . '.' ), $canales );
}

/** Commit de HEAD leído de los archivos de Git, sin ejecutar Git. No refleja cambios sin confirmar. */
function l14_commit( string $raiz ): ?string {
	$git = $raiz . '/.git';
	if ( is_file( $git ) && 1 === preg_match( '/^gitdir: (.+)$/m', (string) file_get_contents( $git ), $m ) ) {
		$git = trim( $m[1] );
		$git = 1 === preg_match( '#^(?:/|[A-Za-z]:)#', $git ) ? $git : $raiz . '/' . $git;
	}
	$head = is_file( $git . '/HEAD' ) ? trim( (string) file_get_contents( $git . '/HEAD' ) ) : '';
	if ( str_starts_with( $head, 'ref: ' ) ) {
		$ref    = substr( $head, 5 );
		$comun  = is_file( $git . '/commondir' ) ? $git . '/' . trim( (string) file_get_contents( $git . '/commondir' ) ) : $git;
		$head   = '';
		foreach ( array( $git . '/' . $ref, $comun . '/' . $ref ) as $archivo ) {
			if ( is_file( $archivo ) ) {
				$head = trim( (string) file_get_contents( $archivo ) );
				break;
			}
		}
		if ( '' === $head && is_file( $comun . '/packed-refs' )
			&& 1 === preg_match( '#^([0-9a-f]{40}) ' . preg_quote( $ref, '#' ) . '$#m', (string) file_get_contents( $comun . '/packed-refs' ), $p ) ) {
			$head = $p[1];
		}
	}
	return 1 === preg_match( '/^[0-9a-f]{40}$/D', $head ) ? $head : null;
}

/** Huella de los PHP que influyen en el resultado: chat, suites, analítica del tema y el ensayo, confirmados o no. */
function l14_huella( string $raiz ): string {
	$archivos = array_merge( glob( $raiz . '/tests/lote-14-*.php' ) ?: array(), glob( $raiz . '/tests/privacy-review-probes.php' ) ?: array() );
	foreach ( array( 'plugins/bsc-chat/src', 'plugins/bsc-chat/generated', 'plugins/bsc-chat/migrations', 'plugins/bsc-chat/tests', 'inc/analytics' ) as $carpeta ) {
		if ( ! is_dir( $raiz . '/' . $carpeta ) ) {
			continue;
		}
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $raiz . '/' . $carpeta, FilesystemIterator::SKIP_DOTS ) ) as $archivo ) {
			if ( 'php' === $archivo->getExtension() ) {
				$archivos[] = $archivo->getPathname();
			}
		}
	}
	$lineas = array();
	foreach ( $archivos as $archivo ) {
		$nombre   = str_replace( '\\', '/', substr( $archivo, strlen( $raiz ) + 1 ) );
		$lineas[] = $nombre . ':' . hash( 'sha256', str_replace( "\r\n", "\n", (string) file_get_contents( $archivo ) ) );
	}
	sort( $lineas );
	return hash( 'sha256', implode( "\n", $lineas ) );
}

/**
 * @param array{semilla:int,manifiesto:?string,preflight:?string} $opciones Opciones ya validadas.
 * @param string                                                  $raiz     Árbol cuyo código se ensaya.
 * @param string                                                  $datos    Árbol del que se leen tablero y evidencias.
 * @param array<string,string>                                    $env      Entorno del proceso.
 * @param callable(string,list<string>,array<string,string>):array{codigo:int,salida:string} $ejecutor Lanza un PHP del árbol.
 * @return array{codigo:int,informe:array<string,mixed>}
 */
function l14_ensayar( array $opciones, string $raiz, string $datos, array $env, callable $ejecutor ): array {
	$manifiesto = null === $opciones['manifiesto'] ? null : l14_json( $opciones['manifiesto'] );
	$motivos    = null !== $opciones['manifiesto'] && null === $manifiesto ? array( 'No se pudo leer el manifiesto.' ) : l14_rechazos( $env, $manifiesto );
	if ( array() !== $motivos ) {
		return array( 'codigo' => L14_CODIGOS['rechazado'], 'informe' => array( 'ensayo' => 'lote-14', 'resultado' => 'rechazado', 'motivos' => $motivos ) );
	}

	$semilla  = $opciones['semilla'];
	$todas    = array( 'FIN01', 'BOT-03', 'BOT-04' );
	$hijo     = l14_entorno_hijo( $env );
	$comandos = array( 'php tests/lote-14-ensayo.php --semilla=' . $semilla . ( null === $manifiesto ? '' : ' --manifiesto=<archivo>' ) . ( null === $opciones['preflight'] ? '' : ' --preflight=<archivo>' ) );
	$items    = array();

	$faltan = array_values( array_filter( array( 'mbstring', 'sodium' ), static fn( string $ext ): bool => ! extension_loaded( $ext ) ) );
	if ( PHP_VERSION_ID < 80200 ) {
		$faltan[] = 'PHP 8.2';
	}
	$items[] = l14_item( 'entorno', $todas, array() === $faltan ? 'ok' : 'pendiente', array() === $faltan ? 'PHP ' . PHP_VERSION : 'Falta: ' . implode( ', ', $faltan ) . '.' );

	$comandos[] = 'php plugins/bsc-chat/tests/mocks.php --json';
	$r          = $ejecutor( 'plugins/bsc-chat/tests/mocks.php', array( '--json' ), $hijo );
	$mocks      = l14_linea_json( $r['salida'] );
	$bien       = 0 === $r['codigo'] && 0 === ( $mocks['failed'] ?? null ) && ( $mocks['total'] ?? 0 ) > 0;
	$rojos      = array();
	foreach ( (array) ( $mocks['checks'] ?? array() ) as $grupo ) {
		$rojos = array_merge( $rojos, array_keys( array_filter( (array) $grupo, static fn( mixed $paso ): bool => true !== $paso ) ) );
	}
	$items[] = l14_item( 'mocks', $todas, $bien ? 'ok' : 'fallo', $bien ? $mocks['total'] . ' contratos con dobles.' : 'Fallan contratos o no hubo resultado' . ( array() === $rojos ? '' : ': ' . implode( ', ', $rojos ) ) . '. Ver «php plugins/bsc-chat/tests/mocks.php».' );

	$comandos[] = 'php tests/lote-14-escenarios.php ' . $semilla;
	$items      = array_merge( $items, l14_escenarios( $semilla, $ejecutor( 'tests/lote-14-escenarios.php', array( (string) $semilla ), $hijo ) ) );

	$base = l14_base( $env );
	foreach ( L14_SUITES as $suite => $exige_base ) {
		if ( $exige_base && null === $base ) {
			$items[] = l14_item( 'suite:' . $suite, $todas, 'omitido', 'Requiere MySQL desechable: ejecutar con las variables BSC_CHAT_TEST_DB_* de tools/chat-test.sh.' );
			continue;
		}
		$comandos[] = 'php plugins/bsc-chat/tests/run.php ' . $suite;
		$items[]    = l14_suite( $suite, $ejecutor( 'plugins/bsc-chat/tests/run.php', array( $suite ), null === $base ? $hijo : $hijo + $base ) );
	}

	$comandos[] = 'php tests/privacy-review-probes.php';
	$r          = $ejecutor( 'tests/privacy-review-probes.php', array(), $hijo );
	$guardias   = 0 === $r['codigo'] && str_contains( $r['salida'], 'Guardias fallidas: 0.' );
	$items[]    = l14_item( 'rev02:guardias', $todas, $guardias ? 'ok' : 'fallo', $guardias ? '' : 'Ver «php tests/privacy-review-probes.php».' );
	if ( 1 === preg_match( '/^CONFIRMADO REV02-A1\b/m', $r['salida'] ) ) {
		$items[] = l14_item( 'rev02:A1', array( 'BOT-04' ), 'pendiente', 'Bajar el nivel no retira mensajes del bot ya encolados; usar además la pausa del canal.' );
	} else {
		$descartado = 1 === preg_match( '/^DESCARTADO REV02-A1\b/m', $r['salida'] );
		$items[]    = l14_item( 'rev02:A1', array( 'BOT-04' ), $descartado ? 'ok' : 'omitido', $descartado ? '' : 'La sonda REV02-A1 no informó.' );
	}

	$items                  = array_merge( $items, l14_requisitos( $datos, $manifiesto ) );
	[ $preflight, $canales ] = l14_preflight( $opciones['preflight'], $ejecutor, $env );
	$items[]                = $preflight;

	$actas = array();
	foreach ( L14_CANALES as $canal ) {
		$actas[ $canal ] = array( 'preflight' => $canales[ $canal ], 'comprobaciones' => array() );
		foreach ( $items as $item ) {
			if ( str_starts_with( $item['id'], 'canal:' . $canal . ':' ) ) {
				$actas[ $canal ]['comprobaciones'][ substr( $item['id'], strlen( 'canal:' . $canal . ':' ) ) ] = $item['estado'];
			}
		}
	}
	$fichas = array();
	foreach ( $todas as $ficha ) {
		$fichas[ $ficha ] = l14_veredicto( array_filter( $items, static fn( array $item ): bool => in_array( $ficha, $item['fichas'], true ) ) );
	}

	$estilo    = is_file( $raiz . '/style.css' ) ? (string) file_get_contents( $raiz . '/style.css', false, null, 0, 2048 ) : '';
	$resultado = l14_veredicto( $items );
	return array(
		'codigo'  => L14_CODIGOS[ $resultado ],
		'informe' => array(
			'ensayo'    => 'lote-14',
			'resultado' => $resultado,
			'semilla'   => $semilla,
			'version'   => array(
				'tema'   => 1 === preg_match( '/^Version:\s*([0-9A-Za-z.-]+)/m', $estilo, $v ) ? $v[1] : 'desconocida',
				'commit' => l14_commit( $raiz ),
				'huella' => l14_huella( $raiz ),
			),
			'comandos'  => $comandos,
			'fichas'    => $fichas,
			'actas'     => $actas,
			'items'     => $items,
			'alcance'   => 'Local y con dobles. No valida cuentas externas ni trabajo sin integrar en este árbol, no sustituye la revisión independiente y no cierra fichas.',
		),
	);
}

if ( isset( $argv[0] ) && realpath( $argv[0] ) === realpath( __FILE__ ) ) {
	$l14_opciones = l14_opciones( array_slice( $argv, 1 ) );
	if ( null === $l14_opciones ) {
		fwrite( STDERR, "Opción no admitida. Solo --semilla, --manifiesto y --preflight. El ensayo no cambia autonomía ni tráfico.\n" );
		exit( L14_CODIGOS['rechazado'] );
	}
	$l14_raiz     = dirname( __DIR__ );
	$l14_ejecucion = l14_ensayar(
		$l14_opciones,
		$l14_raiz,
		$l14_raiz,
		getenv(),
		static fn( string $script, array $args, array $env ): array => l14_ejecutar( $l14_raiz, $script, $args, $env )
	);
	echo json_encode( $l14_ejecucion['informe'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . PHP_EOL;
	exit( $l14_ejecucion['codigo'] );
}
