<?php
/** Ejecuta los contratos con dobles sin arrancar WordPress ni heredar credenciales de los proveedores. */
declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) || $argc > 2 || ( 2 === $argc && '--json' !== $argv[1] ) ) {
	exit( 1 );
}

$groups = array(
	'conectores'          => array( 'integration/CONNECT01' ),
	'whatsapp_instagram'  => array( 'integration/MetaSandbox', 'integration/ChannelEvidence', 'integration/channel-outbound-local' ),
	'chat_web'            => array( 'unit/IA94' ),
	'deepseek'            => array( 'unit/IA04' ),
	'fotos_voz_y_limites' => array( 'unit/IA90', 'unit/IA91', 'unit/IA92', 'unit/IA93' ),
	'contacto_plantillas' => array( 'unit/OUT97', 'unit/OUT98', 'unit/OUT99' ),
	'venta_y_posventa'    => array( 'integration/Practice', 'integration/PracticeAdvice', 'integration/venta-local', 'integration/WA01' ),
	'compra_whatsapp'     => array( 'integration/WA02', 'integration/WA03', 'integration/WA04', 'integration/WA05', 'integration/WA06', 'integration/WA07', 'integration/WA10', 'integration/WA11', 'integration/WA14' ),
	'atribucion'          => array( 'integration/BI09' ),
	'concurrencia'        => array( 'performance/concurrency-memory' ),
);

// La lista cerrada impide que un ensayo herede claves BSC_CHAT_*, una base real o un destino de pruebas externo.
$env = array_intersect_key( getenv(), array_flip( array( 'PATH', 'Path', 'SystemRoot', 'WINDIR', 'TEMP', 'TMP', 'TMPDIR', 'PHPRC', 'LANG' ) ) );
$env['BSC_LOCAL_INTEGRATION'] = '0';
$env['BSC_MVP_LIVE'] = '0';
$results = array();
$errors = 0;
foreach ( $groups as $group => $tests ) {
	foreach ( $tests as $test ) {
		$file = __DIR__ . '/' . $test . '.php';
		$log = tmpfile();
		if ( false === $log || ! is_file( $file ) || is_link( $file ) ) {
			throw new RuntimeException( 'Missing fixture or temporary storage' );
		}
		$cmd = array( PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'auto_append_file=', '-d', 'allow_url_fopen=0',
			'-d', 'disable_functions=curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,socket_connect', $file );
		$proc = proc_open( $cmd, array( 0 => STDIN, 1 => $log, 2 => $log ), $pipes, __DIR__, $env );
		$ok = is_resource( $proc ) && 0 === proc_close( $proc );
		rewind( $log );
		$output = stream_get_contents( $log );
		fclose( $log );
		$ok = $ok && is_string( $output ) && '' !== trim( $output )
			&& ! preg_match( '/(?:^|\n)(?:PHP )?(?:Warning:|Fatal error:|Parse error:|Notice:|SKIP\b)/i', $output );
		$results[ $group ][ $test ] = $ok;
		$errors += $ok ? 0 : 1;
		if ( 1 === $argc ) {
			printf( "%-6s %s\n", $ok ? 'OK' : 'FAIL', $test );
		}
	}
}
$count = array_sum( array_map( 'count', $results ) );
if ( 2 === $argc ) {
	echo json_encode( array( 'mode' => 'mock', 'total' => $count, 'failed' => $errors, 'checks' => $results ), JSON_THROW_ON_ERROR ) . PHP_EOL;
} else {
	printf( "%d/%d ensayos locales correctos. Sin verificación de cuentas externas.\n", $count - $errors, $count );
}
exit( 0 === $errors ? 0 : 1 );
