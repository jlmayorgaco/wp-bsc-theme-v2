<?php
/** Ruta de verificación real con WordPress y desafío simulados, sin red. */
declare(strict_types=1);

use BSC\Chat\Application\Sales\VerifyCustomer;
use BSC\Chat\Http\WhatsAppVerificationRoute;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) || defined( 'ABSPATH' ) ) {
	exit( 1 );
}

function wa10_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'WA10: ' . $message );
	}
}

if ( '--child' !== ( $argv[1] ?? '' ) ) {
	foreach ( array( 'get', 'preview', 'no_consent', 'bad_nonce', 'privileged', 'valid', 'replay' ) as $case ) {
		$process = proc_open(
			array( PHP_BINARY, __FILE__, '--child', $case ),
			array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ),
			$pipes
		);
		wa10_check( is_resource( $process ), 'subproceso' );
		fclose( $pipes[0] );
		$html = stream_get_contents( $pipes[1] );
		$state = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$exit = proc_close( $process );
		wa10_check( 0 === $exit, $case . ': ' . $state );
		$result = json_decode( $state, true, 8, JSON_THROW_ON_ERROR );
		wa10_check( ( 'valid' === $case ? 1 : 0 ) === $result['consumed'], $case . ' canje' );
		wa10_check( ( 'valid' === $case ) === str_contains( $html, 'Tu cuenta quedó vinculada' ), $case . ' resultado' );
		if ( 'get' === $case ) {
			wa10_check( str_contains( $html, 'location.hash' ) && 0 === $result['previews'], 'GET no canjea ni previsualiza' );
		} elseif ( 'preview' === $case ) {
			wa10_check( str_contains( $html, 'terminado en 1234' ) && str_contains( $html, 'name="consent"' ) && str_contains( $html, 'name="nonce"' ), 'formulario de consentimiento' );
		} elseif ( 'replay' === $case ) {
			wa10_check( str_contains( $html, 'No pudimos verificar' ), 'repetición rechazada' );
		}
		wa10_check( ! str_contains( $html, 'cliente@example.org' ), $case . ' correo expuesto' );
	}
	echo "OK WA10\n";
	exit;
}

$case = $argv[2] ?? '';
$token = str_repeat( 'a', 64 );
$key = str_repeat( 'k', 32 );
$GLOBALS['wa10'] = array( 'previews' => 0, 'consumed' => 0 );
register_shutdown_function( static function (): void {
	fwrite( STDERR, json_encode( $GLOBALS['wa10'], JSON_THROW_ON_ERROR ) );
} );

// El almacén real exige MySQL. Este doble simula únicamente preview y uso único.
final class Wa10Store {
	public function __construct( private bool $used ) {}
	public function preview( string $token ): ?array {
		++$GLOBALS['wa10']['previews'];
		return ! $this->used && str_repeat( 'a', 64 ) === $token
			? array( 'email' => 'cliente@example.org', 'last' => '1234' ) : null;
	}
	public function consume( string $digest, string $fp, int $id, int $now ): bool {
		if ( $this->used || hash( 'sha256', str_repeat( 'a', 64 ) ) !== $digest ||
			hash_hmac( 'sha256', 'cliente@example.org', str_repeat( 'k', 32 ) ) !== $fp || 12 !== $id || 1000 !== $now ) {
			return false;
		}
		$this->used = true;
		++$GLOBALS['wa10']['consumed'];
		return true;
	}
}
class_alias( Wa10Store::class, 'BSC\\Chat\\Infrastructure\\Db\\WhatsAppIdentityStore' );

function wp_parse_url( string $url, int $part ): mixed { return parse_url( $url, $part ); }
function home_url( string $path ): string { return 'https://example.org' . $path; }
function nocache_headers(): void {}
function status_header( int $status ): void {}
function wp_unslash( string $value ): string { return $value; }
function esc_attr( string $value ): string { return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ); }
function esc_html( string $value ): string { return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ); }
function esc_url( string $value ): string { return esc_attr( $value ); }
function wp_create_nonce( string $action ): string { return hash( 'sha256', $action ); }
function wp_verify_nonce( string $nonce, string $action ): bool { return hash_equals( wp_create_nonce( $action ), $nonce ); }
function get_user_by( string $field, string $email ): ?object {
	return 'email' === $field && 'cliente@example.org' === $email
		? (object) array( 'ID' => 12, 'user_email' => $email, 'roles' => array( 'privileged' === $GLOBALS['case'] ? 'administrator' : 'customer' ) ) : null;
}
function user_can( object $user, string $cap ): bool { return 'administrator' === $user->roles[0]; }

spl_autoload_register( static function ( string $name ): void {
	if ( str_starts_with( $name, 'BSC\\Chat\\' ) ) {
		require_once __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $name, 9 ) ) . '.php';
	}
} );
$GLOBALS['case'] = $case;
$store = new Wa10Store( 'replay' === $case );
$verify = new VerifyCustomer(
	$key, static fn(): int => 1000, static fn(): never => throw new LogicException( 'issue' ),
	static fn( string $digest, string $fp, int $id, int $now ): bool => $store->consume( $digest, $fp, $id, $now )
);
$_SERVER['REQUEST_URI'] = '/verificar-whatsapp/';
$_SERVER['REQUEST_METHOD'] = 'get' === $case ? 'GET' : 'POST';
$_POST = array(
	'token' => $token,
	'nonce' => 'preview' === $case ? '' : ( 'bad_nonce' === $case ? 'incorrecto' : wp_create_nonce( 'bsc_chat_wa_verify_' . hash( 'sha256', $token ) ) ),
);
if ( ! in_array( $case, array( 'preview', 'no_consent' ), true ) ) {
	$_POST['consent'] = 'yes';
}
( new WhatsAppVerificationRoute( $verify, $store ) )->serve();
throw new RuntimeException( 'La ruta no respondió.' );
