<?php
/**
 * Pruebas locales del límite REST de Meta.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Http\WebhookController;
use BSC\Chat\Infrastructure\Meta\Instagram;
use BSC\Chat\Infrastructure\Meta\Transport;
use BSC\Chat\Infrastructure\Meta\WhatsApp;
use BSC\Chat\Tests\Fakes\FixedClock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$root = dirname( __DIR__, 2 );
require_once $root . '/tests/bootstrap.php';
spl_autoload_register(
	static function ( string $class ) use ( $root ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) ) {
			$file = $root . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

final class Meta01Request {
	/** @param array<string,mixed> $query Parámetros de consulta. */
	public function __construct( private string $method, private string $route, private array $query = array(), private string $body = '', private string $signature = '' ) {}
	public function get_method(): string { return $this->method; }
	public function get_route(): string { return $this->route; }
	/** @return array<string,mixed> */
	public function get_query_params(): array { return $this->query; }
	public function get_body(): string { return $this->body; }
	public function get_header( string $name ): string { return 'X-Hub-Signature-256' === $name ? $this->signature : ''; }
}

final class Meta01Response {
	/** @param array<string,string> $headers Cabeceras. */
	public function __construct( private mixed $data, private int $status, private array $headers = array() ) {}
	public function get_data(): mixed { return $this->data; }
	public function get_status(): int { return $this->status; }
	/** @return array<string,string> */
	public function get_headers(): array { return $this->headers; }
}

class_alias( Meta01Request::class, 'WP_REST_Request' );
class_alias( Meta01Response::class, 'WP_REST_Response' );

/** @param array<array-key,mixed> $args Rutas registradas. */
function register_rest_route( string $namespace, string $route, array $args ): void {
	$GLOBALS['meta01_routes'][ '/' . $namespace . $route ] = $args;
}

function esc_html( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
}

function add_filter( string $name, callable $callback, int $priority = 10, int $args = 1 ): bool {
	$GLOBALS['meta01_filter'] = $callback;
	return true;
}

function meta01_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

$clock = new FixedClock( new DateTimeImmutable( '2026-01-01T00:00:00Z' ) );
$transport = static function ( string $url, string $token, array $payload ): array {
	throw new RuntimeException( 'No network in webhook tests.' );
};
$accounts = array( 'phone-test' => array( 'destination' => '12345', 'token' => 'out-test' ) );
$wa = new WhatsApp( new Transport( 'whatsapp', 'v22.0', $accounts, $clock, $transport ) );
$ig = new Instagram( new Transport( 'instagram', 'v22.0', array( 'ig-test' => array( 'destination' => '54321', 'token' => 'out-ig' ) ), $clock, $transport ) );
$received = array();
$state = (object) array( 'fail' => false );
$controller = new WebhookController(
	array(
		'whatsapp' => array(
			'adapter' => $wa,
			'accounts' => array( 'phone-test' => array( 'verify_token' => 'verify-wa', 'app_secret' => 'secret-wa', 'waba_id' => 'waba-test' ) ),
		),
		'instagram' => array(
			'adapter' => $ig,
			'accounts' => array( 'ig-test' => array( 'verify_token' => 'verify-ig', 'app_secret' => 'secret-ig', 'waba_id' => null ) ),
		),
	),
	static function ( array $events ) use ( &$received, $state ): void {
		if ( $state->fail ) {
			throw new RuntimeException( 'storage_failure' );
		}
		$received[] = $events;
	}
);
$controller->register();
$wa_route = '/bsc-chat/v1/webhooks/whatsapp';
$ig_route = '/bsc-chat/v1/webhooks/instagram';
$get = $GLOBALS['meta01_routes'][ $wa_route ][0]['callback'];
$filter = $GLOBALS['meta01_filter'];
$query = array( 'hub_mode' => 'subscribe', 'hub_verify_token' => 'verify-wa', 'hub_challenge' => '001234' );
$request = new Meta01Request( 'GET', $wa_route, $query );
$response = $get( $request );
meta01_check( 200 === $response->get_status(), 'Reto válido.' );
ob_start();
$served = $filter( false, $response, $request, null );
$output = ob_get_clean();
meta01_check( $served && '001234' === $output, 'Reto literal.' );
meta01_check( ! $filter( false, $response, new Meta01Request( 'GET', '/other' ), null ), 'Ruta ajena.' );
$query['hub_verify_token'] = 'verify-ig';
meta01_check( 403 === $get( new Meta01Request( 'GET', $wa_route, $query ) )->get_status(), 'Token de otro canal.' );
$query['hub_verify_token'] = 'verify-wa';
$query['hub_challenge'] = str_repeat( 'x', 513 );
meta01_check( 403 === $get( new Meta01Request( 'GET', $wa_route, $query ) )->get_status(), 'Reto grande.' );

$batch = array(
	'object' => 'whatsapp_business_account',
	'entry' => array(
		array(
			'id' => 'waba-test',
			'changes' => array(
				array(
					'field' => 'messages',
					'value' => array(
						'metadata' => array( 'phone_number_id' => 'phone-test' ),
						'messages' => array( array( 'id' => 'msg-test', 'from' => 'sender-test', 'timestamp' => '1767225500', 'type' => 'text', 'text' => array( 'body' => 'hola' ) ) ),
					),
				),
			),
		),
	),
);
$post = $GLOBALS['meta01_routes'][ $wa_route ][1]['callback'];
$send = static function ( string $body, string $secret ) use ( $post, $wa_route ): Meta01Response {
	return $post( new Meta01Request( 'POST', $wa_route, array(), $body, 'sha256=' . hash_hmac( 'sha256', $body, $secret ) ) );
};
$body = json_encode( $batch, JSON_THROW_ON_ERROR );
meta01_check( 200 === $send( $body, 'secret-wa' )->get_status() && 1 === count( $received ) && 1 === count( $received[0] ), 'Lote válido.' );
$bad = $post( new Meta01Request( 'POST', $wa_route, array(), $body . ' ', 'sha256=' . hash_hmac( 'sha256', $body, 'secret-wa' ) ) );
meta01_check( 403 === $bad->get_status() && 1 === count( $received ), 'Bytes alterados.' );
meta01_check( 403 === $send( $body, 'secret-ig' )->get_status(), 'Secreto ajeno.' );
meta01_check( 413 === $send( str_repeat( 'x', 1048577 ), 'secret-wa' )->get_status(), 'Tamaño.' );
meta01_check( 400 === $send( '{', 'secret-wa' )->get_status(), 'JSON inválido.' );
$batch['entry'][0]['changes'][0]['value']['metadata']['phone_number_id'] = 'other';
meta01_check( 403 === $send( json_encode( $batch, JSON_THROW_ON_ERROR ), 'secret-wa' )->get_status() && 1 === count( $received ), 'Cuenta ajena.' );
$state->fail = true;
meta01_check( 503 === $send( $body, 'secret-wa' )->get_status(), 'Fallo de almacenamiento.' );
$state->fail = false;
meta01_check( 200 === $send( $body, 'secret-wa' )->get_status() && 2 === count( $received ), 'Reintento.' );
$ig_body = json_encode(
	array( 'object' => 'instagram', 'entry' => array( array( 'id' => 'ig-test', 'time' => 1767225500, 'messaging' => array( array( 'sender' => array( 'id' => 'sender-test' ), 'recipient' => array( 'id' => 'ig-test' ), 'timestamp' => 1767225500000, 'message' => array( 'mid' => 'ig-msg', 'text' => 'hola' ) ) ) ) ) ),
	JSON_THROW_ON_ERROR
);
$ig_post = $GLOBALS['meta01_routes'][ $ig_route ][1]['callback'];
$ig_response = $ig_post( new Meta01Request( 'POST', $ig_route, array(), $ig_body, 'sha256=' . hash_hmac( 'sha256', $ig_body, 'secret-ig' ) ) );
meta01_check( 200 === $ig_response->get_status() && 3 === count( $received ) && 1 === count( $received[2] ), 'Instagram válido.' );
echo "META01 OK\n";
