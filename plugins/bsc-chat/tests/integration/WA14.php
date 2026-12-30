<?php
/** Ruta de perfil de invitada con dobles, sin red ni cuentas reales. */
declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) || defined( 'ABSPATH' ) ) {
	exit( 1 );
}
function wa14_check( bool $ok, string $message ): void {
	if ( ! $ok ) { throw new RuntimeException( 'WA14: ' . $message ); }
}
if ( '--child' !== ( $argv[1] ?? '' ) ) {
	foreach ( array( 'get', 'bad_nonce', 'no_consent', 'valid', 'replay' ) as $case ) {
		$process = proc_open( array( PHP_BINARY, __FILE__, '--child', $case ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		wa14_check( is_resource( $process ), 'subproceso' );
		fclose( $pipes[0] );
		$html = stream_get_contents( $pipes[1] );
		$state = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		wa14_check( 0 === proc_close( $process ), $case . ': ' . $state );
		$result = json_decode( $state, true, 8, JSON_THROW_ON_ERROR );
		wa14_check( ( 'valid' === $case ? 1 : 0 ) === $result['changes'], $case . ' cambios' );
		wa14_check( ( 'valid' === $case || 'replay' === $case ? 1 : 0 ) === $result['calls'], $case . ' llamadas' );
		wa14_check( ( 'valid' === $case ) === str_contains( $html, 'Tu compra quedó asociada' ), $case . ' resultado' );
		wa14_check( ! str_contains( $html, 'guest@example.org' ), 'correo privado' );
	}
	echo "WA14 OK\n";
	exit;
}
$case = $argv[2] ?? '';
$GLOBALS['wa14'] = array( 'calls' => 0, 'changes' => 0 );
register_shutdown_function( static function (): void { fwrite( STDERR, json_encode( $GLOBALS['wa14'], JSON_THROW_ON_ERROR ) ); } );
final class Wa14Profile {
	public const PATH = '/crear-perfil-compra/';
	public function confirm( string $token, bool $consent ): bool {
		++$GLOBALS['wa14']['calls'];
		if ( 'replay' === $GLOBALS['case'] || ! $consent || '1.' . str_repeat( 'a', 64 ) !== $token ) { return false; }
		++$GLOBALS['wa14']['changes'];
		return true;
	}
}
class_alias( Wa14Profile::class, 'BSC\\Chat\\Infrastructure\\Store\\WooGuestProfile' );
function wp_parse_url( string $url, int $part ): mixed { return parse_url( $url, $part ); }
function home_url( string $path ): string { return 'https://example.org' . $path; }
function nocache_headers(): void {}
function status_header( int $status ): void {}
function wp_unslash( string $value ): string { return $value; }
function esc_attr( string $value ): string { return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ); }
function esc_url( string $value ): string { return esc_attr( $value ); }
function wp_create_nonce( string $action ): string { return hash( 'sha256', $action ); }
function wp_verify_nonce( string $nonce, string $action ): bool { return hash_equals( wp_create_nonce( $action ), $nonce ); }
spl_autoload_register( static function ( string $name ): void {
	if ( str_starts_with( $name, 'BSC\\Chat\\' ) ) {
		require_once __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $name, 9 ) ) . '.php';
	}
} );
$GLOBALS['case'] = $case;
$_SERVER['REQUEST_URI'] = '/crear-perfil-compra/';
$_SERVER['REQUEST_METHOD'] = 'get' === $case ? 'GET' : 'POST';
$_POST = array(
	'token'   => '1.' . str_repeat( 'a', 64 ),
	'nonce'   => 'bad_nonce' === $case ? 'incorrecto' : wp_create_nonce( 'bsc_chat_guest_profile' ),
	'consent' => 'no_consent' === $case ? '' : 'yes',
);
( new BSC\Chat\Http\GuestProfileRoute( new Wa14Profile() ) )->serve();
throw new RuntimeException( 'La ruta no respondió.' );
