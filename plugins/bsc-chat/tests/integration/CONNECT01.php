<?php
/** Composición real de Module en proceso aislado, con HTTP y opciones de WordPress en memoria. */
declare(strict_types=1);

use BSC\Chat\Application\Workshops\SeatTemplate;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Infrastructure\AI\GeminiMediaAnalyzer;
use BSC\Chat\Module;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) || defined( 'ABSPATH' ) ) {
	exit( 1 );
}
define( 'WP_CLI', true );
spl_autoload_register( static function ( string $name ): void {
	$prefix = 'BSC\\Chat\\';
	if ( str_starts_with( $name, $prefix ) ) {
		require_once dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
	}
} );

function verify_connector( bool $ok, string $case ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $case );
	}
}

class WooCommerce {}
class wpdb {
	public function prepare( string $query, ...$args ): string { return $query; }
	public function get_var( string $query ): int { return 1; }
}
$wpdb = new wpdb();
$memory = array();
$calls = array();
function home_url( string $path ): string { return 'https://chat.example.invalid' . $path; }
function wp_cache_delete( ...$args ): void {}
function get_option( $key, $default = null ) { return $GLOBALS['memory'][ $key ] ?? $default; }
function update_option( $key, $value, $autoload ): bool { $GLOBALS['memory'][ $key ] = $value; return true; }
function get_transient( $key ) { return get_option( $key ); }
function set_transient( $key, $value, $ttl ): bool { return update_option( $key, $value, false ); }
function delete_transient( $key ): void { unset( $GLOBALS['memory'][ $key ] ); }
function wp_remote_get( string $url, array $args ): array {
	$GLOBALS['calls'][] = 'templates';
	verify_connector( str_starts_with( $url, 'https://graph.facebook.com/v22.0/333/message_templates?' ), 'WABA' );
	verify_connector( 'Bearer ' . str_repeat( 'w', 40 ) === $args['headers']['Authorization'], 'token inventario' );
	$row = array(
		'id' => '555', 'name' => SeatTemplate::NAME, 'category' => 'UTILITY', 'status' => 'APPROVED',
		'language' => 'es_CO', 'parameter_format' => 'POSITIONAL',
		'components' => array( array( 'type' => 'BODY', 'text' => SeatTemplate::BODY ) ),
	);
	return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( array( 'data' => array( $row ) ) ) );
}
function wp_remote_post( string $url, array $args ): array {
	$channel = match ( $url ) {
		'https://graph.facebook.com/v22.0/111/messages' => 'whatsapp',
		'https://graph.instagram.com/v22.0/222/messages' => 'instagram',
		default => throw new RuntimeException( 'Destino no permitido' ),
	};
	$GLOBALS['calls'][] = $channel;
	$wa = 'whatsapp' === $channel;
	$body = json_decode( $args['body'], true, 16, JSON_THROW_ON_ERROR );
	verify_connector( 'Bearer ' . str_repeat( $wa ? 'w' : 'i', 40 ) === $args['headers']['Authorization'], 'token por canal' );
	verify_connector( '444' === ( $wa ? $body['to'] : $body['recipient']['id'] ), 'destino' );
	$reply = $wa
		? array( 'messaging_product' => 'whatsapp', 'contacts' => array( array( 'input' => '444' ) ), 'messages' => array( array( 'id' => 'wamid.stub' ) ) )
		: array( 'recipient_id' => '444', 'message_id' => 'mid.stub' );
	return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $reply ) );
}

foreach ( array(
	'ENABLED' => '1', 'SUPERVISE' => '1', 'SIMULATE' => '0', 'WEB_ENABLED' => '0', 'META_ENABLED' => '1',
	'WHATSAPP_ACCOUNT' => '111', 'INSTAGRAM_ACCOUNT' => '222', 'WHATSAPP_WABA' => '333', 'SEAT_TEMPLATE_ID' => '555',
	'META_TOKEN' => str_repeat( 'w', 40 ), 'META_APP_SECRET' => str_repeat( 'a', 32 ), 'META_VERIFY_TOKEN' => 'verify-test-wa',
	'META_IG_TOKEN' => str_repeat( 'i', 40 ), 'META_IG_APP_SECRET' => str_repeat( 'b', 32 ), 'META_IG_VERIFY_TOKEN' => 'verify-test-ig',
	'ENCRYPTION_KEY' => base64_encode( str_repeat( 'k', 32 ) ), 'META_GRAPH_VERSION' => 'v22.0',
	'VISION_ENABLED' => '1', 'GEMINI_KEY' => 'test-key', 'GEMINI_MODEL' => GeminiMediaAnalyzer::MODEL,
	'VOICE_ENABLED' => '0', 'DEEPSEEK_ENABLED' => '0', 'AI_DAILY_CAP_MICRO' => '500000', 'AI_MONTHLY_CAP_MICRO' => '2000000',
) as $name => $value ) {
	putenv( 'BSC_CHAT_' . $name . '=' . $value );
}
$module = new ReflectionClass( Module::class );
$call = static fn( string $method, ...$args ) => $module->getMethod( $method )->invoke( null, ...$args );
$module->setStaticPropertyValue( 'mode', 'simulation' );
verify_connector( null === $call( 'media_image_parts' ) && null === $call( 'meta_transport' ) && null === $call( 'instagram_adapter' ), 'simulación aislada' );
try {
	Module::sync_templates();
	throw new RuntimeException( 'sincronización indebida' );
} catch ( RuntimeException $error ) {
	verify_connector( 'sync_not_available' === $error->getMessage(), 'sin sincronizar en demo' );
}
$module->setStaticPropertyValue( 'mode', 'supervised' );
verify_connector( $call( 'media_image_parts' )['analyzer'] instanceof GeminiMediaAnalyzer, 'visión con dos topes' );
putenv( 'BSC_CHAT_AI_MONTHLY_CAP_MICRO=0' );
verify_connector( null === $call( 'media_image_parts' ), 'sin gasto si falta un tope' );
verify_connector( array() === $call( 'meta_config' )['templates'] && ! $calls, 'sin petición implícita' );
verify_connector( Module::sync_templates(), 'lectura explícita' );
verify_connector( array( SeatTemplate::NAME => 'es_CO' ) === $call( 'meta_config' )['templates'], 'aprobación vinculada' );
foreach ( array( 'whatsapp' => '111', 'instagram' => '222' ) as $channel => $account ) {
	$adapter = $call( 'whatsapp' === $channel ? 'meta_transport' : 'instagram_adapter' );
	verify_connector( Delivery::Sent === $adapter->send( $account, '444', 'Prueba' )->delivery, $channel . ' transporte' );
	$probe = $call( 'probe', $channel );
	verify_connector( null !== $probe['outbound_at'] && ! $probe['inbound'] && ! $probe['connected'], $channel . ' solo salida' );
}
verify_connector( array( 'templates', 'whatsapp', 'instagram' ) === $calls, 'peticiones exactas' );
putenv( 'BSC_CHAT_META_TOKEN=' . str_repeat( 'x', 40 ) );
verify_connector( null === $call( 'probe', 'whatsapp' )['outbound_at'] && array() === $call( 'meta_config' )['templates'], 'invalidación por rotación' );
verify_connector( null !== $call( 'probe', 'instagram' )['outbound_at'], 'cuentas independientes' );
verify_connector( ! str_contains( json_encode( $memory ), 'mid.stub' ) && ! str_contains( json_encode( $memory ), str_repeat( 'w', 40 ) ), 'datos mínimos' );
echo "CONNECT01 OK\n";
