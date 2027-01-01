<?php
/**
 * Lote 16: regla única de precio (#315) y prevalidación de solo lectura (VEN-12, #143).
 * Sin WordPress, base ni red. Datos sintéticos. Uso: php tests/lote-16-local.php
 */

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
error_reporting( E_ALL );

$root = dirname( __DIR__ );
$ok   = 0;
$bad  = 0;
$c    = static function ( bool $result, string $label ) use ( &$ok, &$bad ): void {
	echo ( $result ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
	$result ? ++$ok : ++$bad;
};

// ---------------------------------------------------------------------------
// #315. Se cargan las funciones reales de cada archivo, sin ejecutar sus hooks.
// ---------------------------------------------------------------------------
function bsc16_load_function( string $file, string $name ): void {
	$tokens = token_get_all( (string) file_get_contents( $file ) );
	$total  = count( $tokens );
	for ( $i = 0; $i < $total; $i++ ) {
		if ( ! is_array( $tokens[ $i ] ) || T_FUNCTION !== $tokens[ $i ][0] || ! isset( $tokens[ $i + 2 ][1] ) || $name !== $tokens[ $i + 2 ][1] ) {
			continue;
		}
		$source = '';
		$depth  = 0;
		for ( $j = $i; $j < $total; $j++ ) {
			$text    = is_array( $tokens[ $j ] ) ? $tokens[ $j ][1] : $tokens[ $j ];
			$source .= $text;
			if ( '{' === $text || '${' === $text ) {
				++$depth;
			} elseif ( '}' === $text && 0 === --$depth ) {
				eval( $source ); // phpcs:ignore -- Código del propio repositorio.
				return;
			}
		}
	}
	throw new RuntimeException( 'No se encontró ' . $name . ' en ' . $file );
}

// Dobles de las funciones de WordPress y WooCommerce que usa la regla.
$decimals = 0;
function sanitize_text_field( $value ): string {
	return trim( preg_replace( '/\s+/', ' ', strip_tags( (string) $value ) ) );
}
function wc_get_price_decimals(): int {
	return $GLOBALS['decimals'];
}
function wc_format_decimal( $value, $dp ): string {
	return number_format( (float) $value, (int) $dp, '.', '' );
}

bsc16_load_function( $root . '/admin/bsc-products-page.php', 'bsc_sanitize_product_price_value' );
bsc16_load_function( $root . '/inc/woocommerce.php', 'bsc_product_variant_bool' );
bsc16_load_function( $root . '/admin/bsc-product-edit-page.php', 'bsc_product_edit_sanitize_variant_row_values' );

// Antes de cargar la regla canónica, los consumidores no pueden resolver un precio por su cuenta.
foreach ( array(
	'tabla de productos' => static fn() => bsc_sanitize_product_price_value( '1000' ),
	'editor de variantes' => static fn() => bsc_product_edit_sanitize_variant_row_values( array( 'regular_price' => '1000' ), 'A' ),
) as $consumer => $call ) {
	try {
		$call();
		$c( false, 'La ' . $consumer . ' no mantiene una copia propia de la regla.' );
	} catch ( Error $error ) {
		$c( false !== strpos( $error->getMessage(), 'bsc_product_variants_sanitize_price_value' ), 'Regla única usada por: ' . $consumer . '.' );
	}
}
bsc16_load_function( $root . '/inc/woocommerce.php', 'bsc_product_variants_sanitize_price_value' );

// Comportamiento fijado a partir de las copias retiradas.
$cases = array(
	array( null, '' ),
	array( '', '' ),
	array( '   ', '' ),
	array( '0', '0' ),
	array( ' 12000 ', '12000' ),
	array( '12000,4', '12000' ),
	array( '<b>5000</b>', '5000' ),
	array( '-1', null ),
	array( 'abc', null ),
	array( '12.000,50', null ),
);
foreach ( $cases as $case ) {
	$c( bsc_sanitize_product_price_value( $case[0] ) === $case[1], 'Precio ' . var_export( $case[0], true ) . ' → ' . var_export( $case[1], true ) );
}
$decimals = 2;
$c( '1500.50' === bsc_sanitize_product_price_value( '1500,5' ), 'Respeta los decimales configurados.' );
$decimals = 0;

$errors = array();
$row    = bsc_product_edit_sanitize_variant_row_values(
	array(
		'regular_price' => '50000',
		'sale_price'    => '40000,0',
		'stock_bodega'  => '2',
		'stock_tienda'  => '-3',
	),
	'A',
	$errors
);
$c( array() === $errors && '40000' === $row['price'] && '50000' === $row['regular_price'] && 2 === $row['stock_bodega'] && 0 === $row['stock_tienda'] && true === $row['enabled'], 'Variante válida conserva precios, existencias y estado.' );
$errors = array();
$row    = bsc_product_edit_sanitize_variant_row_values( array( 'price' => '7000' ), 'A', $errors );
$c( '7000' === $row['price'] && '' === $row['sale_price'], 'Variante antigua con «price» se lee como precio regular.' );

$rejected = array(
	'Precio regular invalido'   => array( 'regular_price' => '-1' ),
	'Precio de oferta invalido' => array( 'regular_price' => '10', 'sale_price' => 'x' ),
	'necesita precio regular'   => array( 'sale_price' => '10' ),
	'La oferta supera'          => array( 'regular_price' => '10', 'sale_price' => '11' ),
);
foreach ( $rejected as $message => $variant ) {
	$errors = array();
	$row    = bsc_product_edit_sanitize_variant_row_values( $variant, 'A', $errors );
	$c( null === $row && 1 === count( $errors ) && false !== strpos( $errors[0], $message ), 'Variante rechazada: ' . $message . '.' );
}
foreach ( array( array( null, true ), array( '', true ), array( true, true ), array( 'ON', true ), array( 'enabled', true ), array( false, false ), array( '0', false ), array( 'no', false ) ) as $case ) {
	$errors = array();
	$row    = bsc_product_edit_sanitize_variant_row_values( array( 'price' => '1', 'enabled' => $case[0] ), 'A', $errors );
	$c( $case[1] === $row['enabled'], 'Estado de variante ' . var_export( $case[0], true ) . ' se conserva.' );
}
$silent = null;
$c( null === bsc_product_edit_sanitize_variant_row_values( array( 'regular_price' => '-1' ), 'A', $silent ) && null === $silent, 'Sin colector de errores solo rechaza.' );

// ---------------------------------------------------------------------------
// VEN-12. Repositorio y lote ficticios en una carpeta temporal.
// ---------------------------------------------------------------------------
define( 'BSC_PRECHECK_LIBRARY', true );
$tool = $root . '/tools/bsc-deploy-precheck.php';
require $tool;

// Dentro de la propia copia y en una ruta que Git ignora: funciona con open_basedir limitado al proyecto.
$tmp       = str_replace( '\\', '/', $root ) . '/output/playwright/lote-16-' . bin2hex( random_bytes( 6 ) );
$repo      = $tmp . '/repo';
$private   = $tmp . '/lote';
$candidate = str_repeat( 'a', 40 );
$previous  = str_repeat( 'b', 40 );
$today     = '2027-01-01';
// La carpeta se retira también si la prueba se interrumpe.
register_shutdown_function(
	static function () use ( $tmp ): void {
		if ( ! is_dir( $tmp ) ) {
			return;
		}
		$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $tmp, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $items as $item ) {
			$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}
		unset( $items );
		rmdir( $tmp );
	}
);
foreach ( array( $repo . '/.git', $repo . '/inc', $private ) as $directory ) {
	if ( ! mkdir( $directory, 0700, true ) ) {
		echo 'BLOQUEADO: no se pudo crear la carpeta de prueba.' . PHP_EOL;
		exit( 1 );
	}
}
file_put_contents( $repo . '/.git/HEAD', $candidate . "\n" );
file_put_contents( $repo . '/inc/demo.php', "<?php\n// demo\n" );
file_put_contents( $private . '/ensayo.txt', 'Reversion ensayada del candidato ' . $candidate );

$manifest = array(
	'lot'           => 'lote-ficticio',
	'candidate_sha' => $candidate,
	'previous_sha'  => $previous,
	'files'         => array(
		array(
			'path' => 'inc/demo.php',
			'blob' => sha1( "blob 14\0<?php\n// demo\n" ),
		),
		array(
			'path' => 'inc/retirado.php',
			'blob' => null,
		),
	),
	'backups'       => array(
		'files'    => array( 'reference' => 'copia-ficticia-archivos', 'verified_on' => '2026-12-31' ),
		'database' => array( 'reference' => 'copia-ficticia-base', 'verified_on' => '2026-12-31' ),
	),
	'code_rollback' => array(
		'sha'          => $previous,
		'method'       => 'Revertir el PR',
		'rehearsed_on' => '2026-12-31',
		'evidence'     => 'ensayo.txt',
	),
	'data_changes'  => array(
		array(
			'id'                  => 'dato-ficticio',
			'change'              => 'Cambiar una opción',
			'current_value_saved' => 'registro privado 1',
			'rollback'            => 'Restaurar el valor',
		),
	),
);

$failed = static function ( array $lot, ?string $published = null ) use ( $repo, $private, $previous, $today ): array {
	$results = bsc_precheck_run( $lot, $repo, $private, $published ?? $previous, $today );
	return array_values( array_unique( array_column( array_filter( $results, static fn( $r ) => ! $r['ok'] ), 'check' ) ) );
};

$c( array() === $failed( $manifest ), 'Lote completo sin fallos.' );
$c( array( 'published' ) === $failed( $manifest, str_repeat( 'c', 40 ) ), 'Bloquea si producción sirve otro SHA.' );

file_put_contents( $repo . '/.git/HEAD', str_repeat( 'c', 40 ) . "\n" );
$c( array( 'head' ) === $failed( $manifest ), 'Bloquea un candidato con HEAD distinto.' );
file_put_contents( $repo . '/.git/HEAD', $candidate . "\n" );
$c( array() === $failed( $manifest ), 'Reintento correcto tras recuperar el HEAD.' );

file_put_contents( $repo . '/inc/demo.php', "<?php\n// otro\n" );
$c( array( 'files' ) === $failed( $manifest ), 'Bloquea contenido distinto aunque HEAD coincida.' );
file_put_contents( $repo . '/inc/demo.php', "<?php\n// demo\n" );
file_put_contents( $repo . '/inc/retirado.php', 'x' );
$c( array( 'files' ) === $failed( $manifest ), 'Bloquea si un archivo retirado sigue presente.' );
unlink( $repo . '/inc/retirado.php' );

$mutate = static function ( callable $edit ) use ( $manifest ): array {
	$edit( $manifest );
	return $manifest;
};
$broken = array(
	'Sin reversión de código'        => array( 'rollback', static function ( &$m ) { unset( $m['code_rollback'] ); } ),
	'Reversión hacia otro SHA'       => array( 'rollback', static function ( &$m ) { $m['code_rollback']['sha'] = str_repeat( 'c', 40 ); } ),
	'Ensayo sin evidencia'           => array( 'rollback', static function ( &$m ) { $m['code_rollback']['evidence'] = 'no-existe.txt'; } ),
	'Ensayo con fecha futura'        => array( 'rollback', static function ( &$m ) { $m['code_rollback']['rehearsed_on'] = '2027-01-02'; } ),
	'Dato sin reversión'             => array( 'data', static function ( &$m ) { $m['data_changes'][0]['rollback'] = ''; } ),
	'Dato sin valor guardado'        => array( 'data', static function ( &$m ) { $m['data_changes'][0]['current_value_saved'] = 'PENDIENTE'; } ),
	'Cambios de datos sin declarar'  => array( 'data', static function ( &$m ) { unset( $m['data_changes'] ); } ),
	'Sin copia de base'              => array( 'backups', static function ( &$m ) { unset( $m['backups']['database'] ); } ),
	'Ruta fuera del candidato'       => array( 'files', static function ( &$m ) { $m['files'][0]['path'] = '../lote/ensayo.txt'; } ),
	'Ruta de metadatos de Git'       => array( 'files', static function ( &$m ) { $m['files'][0]['path'] = '.git/HEAD'; } ),
	'Lote sin archivos'              => array( 'files', static function ( &$m ) { $m['files'] = array(); } ),
);
foreach ( $broken as $label => $case ) {
	$c( array( $case[0] ) === $failed( $mutate( $case[1] ) ), $label . ' bloquea en «' . $case[0] . '».' );
}
$c( array() === $failed( $mutate( static function ( &$m ) { $m['data_changes'] = array(); } ) ), 'Un lote solo de código declara la lista vacía.' );

file_put_contents( $private . '/ensayo.txt', 'Reversion ensayada del candidato ' . str_repeat( 'c', 40 ) );
$c( array( 'rollback' ) === $failed( $manifest ), 'Un ensayo de otro candidato no sirve.' );
file_put_contents( $private . '/ensayo.txt', 'Reversion ensayada del candidato ' . $candidate );

// La plantilla publicada en DEPLOYMENT.md es la que copia quien publica.
$found    = preg_match( '/^### Plantilla del lote\R+```json\R(.*?)\R```/ms', (string) file_get_contents( $root . '/DEPLOYMENT.md' ), $block );
$template = $found ? json_decode( $block[1], true ) : null;
$c( is_array( $template ), 'DEPLOYMENT.md contiene la plantilla como JSON válido.' );
$template = is_array( $template ) ? $template : array();
$blocked  = $failed( $template );
$c( in_array( 'data', $blocked, true ) && in_array( 'rollback', $blocked, true ), 'La plantilla sin completar bloquea.' );

// Al completar solo lo pendiente, los cambios de datos y sus reversiones escritas se aceptan.
$filled = array_merge( $manifest, array( 'data_changes' => $template['data_changes'] ?? array() ) );
foreach ( $filled['data_changes'] as &$change ) {
	$change['current_value_saved'] = 'registro privado';
}
unset( $change );
$c( 6 === count( $filled['data_changes'] ) && array() === $failed( $filled ), 'La plantilla completada supera la prevalidación.' );

// HEAD simbólico, referencias empaquetadas y worktree.
file_put_contents( $repo . '/.git/HEAD', "ref: refs/heads/demo\n" );
$c( '' === bsc_precheck_read_head( $repo ), 'Una referencia inexistente no se adivina.' );
file_put_contents( $repo . '/.git/packed-refs', $candidate . " refs/heads/demo\n" );
$c( bsc_precheck_read_head( $repo ) === $candidate, 'Lee referencias empaquetadas.' );
mkdir( $repo . '/.git/refs/heads', 0700, true );
file_put_contents( $repo . '/.git/refs/heads/demo', $previous . "\n" );
$c( bsc_precheck_read_head( $repo ) === $previous, 'La referencia suelta prevalece.' );
mkdir( $tmp . '/tree', 0700 );
mkdir( $repo . '/.git/worktrees/tree', 0700, true );
file_put_contents( $tmp . '/tree/.git', 'gitdir: ' . $repo . "/.git/worktrees/tree\n" );
file_put_contents( $repo . '/.git/worktrees/tree/HEAD', "ref: refs/heads/demo\n" );
file_put_contents( $repo . '/.git/worktrees/tree/commondir', "../..\n" );
$c( bsc_precheck_read_head( $tmp . '/tree' ) === $previous, 'Resuelve un worktree.' );
file_put_contents( $repo . '/.git/HEAD', $candidate . "\n" );

// Línea de comandos: códigos de salida y ausencia de escrituras.
$cli = static function ( array $arguments ) use ( $tool ): int {
	$process = proc_open( array_merge( array( PHP_BINARY, $tool ), $arguments ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
	stream_get_contents( $pipes[1] );
	stream_get_contents( $pipes[2] );
	return proc_close( $process );
};
$snapshot = static function () use ( $tmp ): array {
	clearstatcache();
	$state = array();
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $tmp, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST ) as $item ) {
		$state[ $item->getPathname() ] = $item->isDir() ? 'dir' : $item->getMTime() . ':' . sha1_file( $item->getPathname() );
	}
	ksort( $state );
	return $state;
};

// La CLI usa la fecha real: las fechas ficticias se fijan en el pasado.
$past                                  = $manifest;
$past['backups']['files']['verified_on']    = '2026-01-02';
$past['backups']['database']['verified_on'] = '2026-01-02';
$past['code_rollback']['rehearsed_on']      = '2026-01-02';
file_put_contents( $private . '/lote.json', json_encode( $past ) );
$args   = array( '--repo=' . $repo, '--manifest=' . $private . '/lote.json', '--published=' . $previous );
$before = $snapshot();
$c( 0 === $cli( $args ), 'CLI: lote correcto sale con 0.' );
$c( 1 === $cli( array( $args[0], $args[1], '--published=' . $candidate ) ), 'CLI: SHA distinto sale con 1.' );
$c( 2 === $cli( array( $args[0], $args[1] ) ), 'CLI: falta un argumento y sale con 2.' );
foreach ( array( 'http://127.0.0.1:9/lote.json', 'data:text/plain,{}', '//servidor/recurso/lote.json' ) as $remote ) {
	$c( 2 === $cli( array( $args[0], '--manifest=' . $remote, $args[2] ) ), 'CLI: rechaza sin abrir ' . $remote );
}
$c( $snapshot() === $before, 'La prevalidación no crea, borra ni modifica archivos.' );

$forbidden = array();
foreach ( token_get_all( (string) file_get_contents( $tool ) ) as $token ) {
	if ( is_array( $token ) && T_STRING === $token[0] && preg_match( '/^(exec|shell_exec|system|passthru|proc_open|popen|fsockopen|pfsockopen|stream_socket_client|curl_\w+|fopen|file_put_contents|unlink|mkdir|rmdir|rename|copy|touch|chmod)$/i', $token[1] ) ) {
		$forbidden[] = $token[1];
	}
}
$c( array() === $forbidden, 'Sin llamadas a procesos, red ni escritura: ' . implode( ', ', $forbidden ) );

echo PHP_EOL . $ok . ' correctas, ' . $bad . ' fallidas.' . PHP_EOL;
exit( $bad ? 1 : 0 );
