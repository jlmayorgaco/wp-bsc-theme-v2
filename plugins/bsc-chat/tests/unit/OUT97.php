<?php
/** Lectura de Graph con respuestas locales. */
declare(strict_types=1);
if ( PHP_SAPI !== 'cli' || isset( $_SERVER['REQUEST_METHOD'] ) ) { exit( 1 ); }
spl_autoload_register( static function ( string $class ): void {
	$prefix = 'BSC\\Chat\\';
	if ( str_starts_with( $class, $prefix ) ) {
		$file = __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) { require_once $file; }
	}
} );
use BSC\Chat\Application\Workshops\SeatTemplate;
use BSC\Chat\Infrastructure\Meta\GraphTemplateHttp;
use BSC\Chat\Infrastructure\Meta\GraphTemplateReader;
use BSC\Chat\Infrastructure\Meta\SeatApproval;
use BSC\Chat\Infrastructure\Meta\WabaTemplateGate;
function check_graph( bool $ok, string $label ): void {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
}
$row = array(
	'id' => '123', 'name' => SeatTemplate::NAME, 'language' => 'es_CO', 'category' => 'UTILITY',
	'status' => 'APPROVED', 'parameter_format' => 'POSITIONAL',
	'components' => array( array( 'type' => 'BODY', 'text' => SeatTemplate::BODY ) ),
);
$calls = array();
$fail = false;
$paged = false;
$http = new GraphTemplateHttp( static function ( string $url, array $args ) use ( &$row, &$calls, &$fail, &$paged ): array {
	$calls[] = $url;
	check_graph( 'Bearer test-token' === $args['headers']['Authorization'] && ! str_contains( $url, 'test-token' )
		&& 0 === $args['redirection'] && true === $args['sslverify'], 'credencial protegida' );
	$body = $fail ? array( 'error' => array( 'message' => 'test-token' ) ) : array( 'data' => array( $row ) );
	if ( $paged && ! str_contains( $url, 'after=' ) ) {
		$body = array( 'data' => array(), 'paging' => array( 'next' => 'https://evil.invalid/?access_token=test-token', 'cursors' => array( 'after' => 'cursor123' ) ) );
	}
	return array( 'response' => array( 'code' => $fail ? 401 : 200 ), 'body' => json_encode( $body, JSON_THROW_ON_ERROR ) );
} );
$reader = new GraphTemplateReader( $http(...) );
$allow = array( SeatTemplate::NAME => array( 'id' => '123', 'language' => 'es_CO', 'category' => 'UTILITY' ) );
$read = static fn() => $reader->read( '456', 'v27.0', 'test-token', $allow, 1000 );
$paged = true;
$snapshot = $read();
check_graph( 2 === count( $calls ) && str_starts_with( $calls[1], 'https://graph.facebook.com/v27.0/456/message_templates?' ), 'paginación segura' );
$gate = new WabaTemplateGate( static function () use ( &$snapshot ) { return $snapshot; } );
check_graph( $gate->allows( '456', SeatTemplate::NAME, 'es_CO', 'UTILITY', 1001 ), 'aprobada' );
check_graph( ! $gate->allows( '456', SeatTemplate::NAME, 'es_CO', 'UTILITY', 1300 ), 'caducada' );
check_graph( ! $gate->allows( '789', SeatTemplate::NAME, 'es_CO', 'UTILITY', 1001 ), 'otra WABA' );
$paged = false;
foreach ( array( 'status' => 'PAUSED', 'id' => '999', 'category' => 'MARKETING', 'parameter_format' => 'NAMED' ) as $field => $value ) {
	$old = $row[$field];
	$row[$field] = $value;
	$snapshot = $read();
	check_graph( ! $gate->allows( '456', SeatTemplate::NAME, 'es_CO', 'UTILITY', 1001 ), $field );
	$row[$field] = $old;
}
$cache = array();
$approval = static function ( string $fingerprint ) use ( &$cache ): SeatApproval {
	return new SeatApproval(
		'456', '123', $fingerprint,
		static function ( $key ) use ( &$cache ) { return $cache[ $key ] ?? false; },
		static function ( $key, $snapshot, $ttl ) use ( &$cache ) {
			$cache[ $key ] = $snapshot;
			return GraphTemplateReader::TTL === $ttl;
		},
		static function ( $key ) use ( &$cache ) { unset( $cache[ $key ] ); }
	);
};
$seat = $approval( 'connection-a' );
check_graph( $seat->refresh( $reader, 'v27.0', 'test-token', 1000 ), 'sincronización' );
check_graph( ! str_contains( json_encode( $cache ), 'test-token' ), 'caché sin credenciales' );
check_graph( array( SeatTemplate::NAME => 'es_CO' ) === $seat->approved( 1100 ), 'plantilla disponible' );
check_graph( array() === $approval( 'connection-b' )->approved( 1100 ), 'rotación de conexión' );
check_graph( array() === $seat->approved( 1300 ), 'vencimiento' );
$fail = true;
try {
	$seat->refresh( $reader, 'v27.0', 'test-token', 1100 );
	throw new RuntimeException( 'fallo esperado' );
} catch ( RuntimeException $error ) {
	check_graph( 'graph_template_read_failed' === $error->getMessage() && array() === $seat->approved( 1100 ), 'error invalida la aprobación' );
}
$fail = false;
$row['components'][0]['text'] .= ' Cambio';
$snapshot = $read();
check_graph( ! $gate->allows( '456', SeatTemplate::NAME, 'es_CO', 'UTILITY', 1001 ), 'texto distinto' );
$row['components'][0]['text'] = SeatTemplate::BODY;
$row['components'][] = array( 'type' => 'FOOTER', 'text' => 'Extra' );
$snapshot = $read();
check_graph( ! $gate->allows( '456', SeatTemplate::NAME, 'es_CO', 'UTILITY', 1001 ), 'componente adicional' );
$row['name'] = 'other_template';
$other = $reader->read( '456', 'v27.0', 'test-token', array( 'other_template' => array( 'id' => '123', 'language' => 'es_CO', 'category' => 'UTILITY' ) ), 1000 );
check_graph( false === $other['templates']['other_template']['send_allowed'], 'solo inventario' );
$fail = true;
try {
	$read();
	throw new RuntimeException( 'fallo esperado' );
} catch ( RuntimeException $error ) {
	check_graph( 'graph_template_read_failed' === $error->getMessage(), 'error sin credenciales' );
}
echo "OUT97 OK\n";
