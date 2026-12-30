<?php
/**
 * Prueba local de evidencia Meta sin WordPress.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Infrastructure\Meta\ChannelEvidence;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$root = dirname( __DIR__, 2 );
spl_autoload_register( static function ( string $class ) use ( $root ): void {
	$prefix = 'BSC\\Chat\\';
	if ( str_starts_with( $class, $prefix ) ) {
		$file = $root . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
} );

function evidence_check( bool $condition, string $label ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $label );
	}
}

$rows = array();
$now = 1800000000;
$store = new ChannelEvidence(
	static function ( string $key ) use ( &$rows ): mixed { return $rows[ $key ] ?? null; },
	static function ( string $key, array $row ) use ( &$rows ): void { $rows[ $key ] = $row; },
	static function () use ( &$now ): int { return $now; },
	60
);
$fp = ChannelEvidence::fingerprint( array( 'version' => 'v1.0', 'token' => 'synthetic' ), str_repeat( 'k', 32 ) );
$other = ChannelEvidence::fingerprint( array( 'version' => 'v1.0', 'token' => 'changed' ), str_repeat( 'k', 32 ) );
$event = static fn( string $account, int $time ): ChannelEvent => new ChannelEvent(
	new InboundEvent( 'whatsapp', $account, 'sender', 'event', 'message', new DateTimeImmutable( '@' . $time ) ),
	'message.text', 'Hola', true
);
evidence_check( ! $store->status( 'whatsapp', 'account', $fp )['connected'], 'empty' );
$store->verified( 'whatsapp', 'account', $fp );
$state = $store->status( 'whatsapp', 'account', $fp );
evidence_check( $state['connected'] && ! $state['inbound'] && $state['review'], 'challenge alone' );
$store->received( 'whatsapp', 'account', $fp, array( $event( 'other', $now ) ) );
evidence_check( ! $store->status( 'whatsapp', 'account', $fp )['inbound'], 'other account' );
$store->received( 'whatsapp', 'account', $fp, array( $event( 'account', $now - 2 ) ) );
$state = $store->status( 'whatsapp', 'account', $fp );
evidence_check( $state['connected'] && $state['inbound'] && ! $state['review'], 'valid' );
$store->received( 'whatsapp', 'account', $fp, array( $event( 'account', $now - 55 ), $event( 'account', $now - 1 ), $event( 'account', $now + 5 ) ) );
$store->received( 'whatsapp', 'account', $fp, array( $event( 'account', $now - 50 ) ) );
evidence_check( gmdate( 'Y-m-d\TH:i:s\Z', $now - 1 ) === $store->status( 'whatsapp', 'account', $fp )['inbound_at'], 'el último mensaje válido prevalece en el lote y entre entregas desordenadas' );
evidence_check( ! $store->status( 'whatsapp', 'account', $other )['inbound'], 'rotation' );
evidence_check( ! $store->status( 'instagram', 'account', $fp )['inbound'], 'other channel' );
$now += 60;
$store->received( 'whatsapp', 'account', $fp, array( $event( 'account', $now - 62 ) ) );
evidence_check( ! $store->status( 'whatsapp', 'account', $fp )['inbound'], 'expired replay' );
$store->received( 'whatsapp', 'account', $fp, array( $event( 'account', $now - 1 ) ) );
$state = $store->status( 'whatsapp', 'account', $fp );
evidence_check( $state['connected'] && $state['inbound'], 'challenge retained for unchanged configuration' );
foreach ( $rows as $key => $row ) {
	evidence_check( ! str_contains( $key, 'account' ) && array( 'at' ) === array_keys( $row ), 'opaque storage' );
	$rows[ $key ] = array( 'at' => $now + 1 );
}
evidence_check( $store->status( 'whatsapp', 'account', $fp )['review'], 'future evidence' );

// El controlador solo observa retos válidos y lotes autenticados ya ingeridos.
final class EvidenceRequest {
	public function __construct( private string $method, private array $query = array(), private string $body = '', private string $sig = '' ) {}
	public function get_method(): string { return $this->method; }
	public function get_query_params(): array { return $this->query; }
	public function get_body(): string { return $this->body; }
	public function get_header( string $name ): string { return $this->sig; }
}
final class EvidenceResponse {
	public function __construct( private mixed $data, private int $status, private array $headers = array() ) {}
	public function get_status(): int { return $this->status; }
}
class_alias( EvidenceRequest::class, 'WP_REST_Request' );
class_alias( EvidenceResponse::class, 'WP_REST_Response' );
$adapter = new class implements \BSC\Chat\Ports\BatchAdapter {
	public function parse( array $batch ): array { return array(); }
	public function send( string $account, string $sender, string $body ): \BSC\Chat\Application\Data\DeliveryResult {
		throw new RuntimeException( 'unexpected send' );
	}
};
$observed = array();
$ingested = false;
$fail = false;
$controller = new \BSC\Chat\Http\WebhookController(
	array( 'instagram' => array( 'adapter' => $adapter, 'accounts' => array(
		'123' => array( 'verify_token' => 'verify-test', 'app_secret' => 'secret-test', 'waba_id' => null ),
	) ) ),
	static function ( array $events ) use ( &$ingested, &$fail ): void {
		if ( $fail ) { throw new RuntimeException( 'ingest failed' ); }
		$ingested = true;
	},
	static function ( string $stage, string $channel, string $account, array $events ) use ( &$observed, &$ingested ): void {
		$observed[] = array( $stage, $channel, $account, $ingested );
	}
);
$verify = new ReflectionMethod( $controller, 'verify' );
$ingest = new ReflectionMethod( $controller, 'ingest' );
$query = array( 'hub_mode' => 'subscribe', 'hub_verify_token' => 'verify-test', 'hub_challenge' => '12345' );
evidence_check( 200 === $verify->invoke( $controller, 'instagram', new EvidenceRequest( 'GET', $query ) )->get_status(), 'challenge' );
evidence_check( array( 'challenge', 'instagram', '123', false ) === $observed[0], 'challenge observed' );
$body = '{"object":"instagram","entry":[{"id":"123"}]}';
$sig = 'sha256=' . hash_hmac( 'sha256', $body, 'secret-test' );
evidence_check( 403 === $ingest->invoke( $controller, 'instagram', new EvidenceRequest( 'POST', array(), $body, 'bad' ) )->get_status() && 1 === count( $observed ), 'bad signature' );
$fail = true;
evidence_check( 503 === $ingest->invoke( $controller, 'instagram', new EvidenceRequest( 'POST', array(), $body, $sig ) )->get_status() && 1 === count( $observed ), 'failed ingest' );
$fail = false;
evidence_check( 200 === $ingest->invoke( $controller, 'instagram', new EvidenceRequest( 'POST', array(), $body, $sig ) )->get_status(), 'signed ingest' );
evidence_check( array( 'inbound', 'instagram', '123', true ) === $observed[1], 'observed after ingest' );
echo "ChannelEvidence OK\n";
