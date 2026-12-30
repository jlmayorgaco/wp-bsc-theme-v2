<?php
/** Comprobación manual y facturable para WP-CLI local. Queda fuera del ejecutor ordinario. */

use BSC\Chat\Application\Assistant\PracticeAdvice;
use BSC\Chat\Http\PracticeAdviceController;
use BSC\Chat\Http\SimulationController;
use BSC\Chat\Infrastructure\AI\DeepSeekClassifier;
use BSC\Chat\Module;

if ( 'cli' !== PHP_SAPI || ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}
if ( 'yes' !== getenv( 'BSC_CHAT_ALLOW_ONE_PAID_PRACTICE' ) || getenv( 'CI' )
	|| 'local' !== wp_get_environment_type() || 'simulation' !== Module::mode()
	|| ! Module::practice_ai_available() || ! Module::practice_ai_remaining() ) {
	WP_CLI::error( 'Se requiere autorización manual, entorno local de simulación, sesión administradora, clave y cupo.' );
}
$actor = get_current_user_id();
$text = 'busco un protector solar bonito y barato';
$sent = 0;
$usage = array();
$start = hrtime( true );
$guard = static function ( $previous, $request, $url ) use ( &$sent, $text ) {
	if ( false !== $previous || 0 !== $sent || DeepSeekClassifier::URL !== $url || 'POST' !== $request['method']
		|| true !== $request['sslverify'] || 0 !== $request['redirection'] ) {
		return new WP_Error( 'unexpected_request' );
	}
	$data = json_decode( $request['body'], true );
	if ( DeepSeekClassifier::MODEL !== ( $data['model'] ?? null ) || 96 !== ( $data['max_tokens'] ?? null )
		|| 'disabled' !== ( $data['thinking']['type'] ?? null )
		|| ( $data['messages'] ?? null ) !== array(
			array( 'role' => 'system', 'content' => PracticeAdvice::PROMPT ),
			array( 'role' => 'user', 'content' => $text ),
		) ) {
		return new WP_Error( 'unexpected_body' );
	}
	++$sent;
	return false;
};
$measure = static function ( $response, $context, $class, $args, $url ) use ( &$usage ) {
	if ( DeepSeekClassifier::URL !== $url || 'response' !== $context || is_wp_error( $response ) ) {
		return;
	}
	$json = json_decode( wp_remote_retrieve_body( $response ), true );
	$parsed = json_decode( (string) ( $json['choices'][0]['message']['content'] ?? '' ), true );
	$label = $parsed['intent'] ?? null;
	$usage = array(
		'http'   => (int) wp_remote_retrieve_response_code( $response ),
		'input'  => $json['usage']['prompt_tokens'] ?? null,
		'output' => $json['usage']['completion_tokens'] ?? null,
		'intent' => in_array( $label, array( 'lower_spend', 'explore', 'stock', 'price_concern', 'buy', 'other' ), true ) ? $label : 'invalid',
	);
};
$simulation = Module::resolve( SimulationController::class );
$practice = Module::resolve( PracticeAdviceController::class );
$params = null;
$ok = false;
add_filter( 'pre_wp_mail', '__return_false', PHP_INT_MAX );
add_filter( 'pre_http_request', $guard, PHP_INT_MAX, 3 );
add_action( 'http_api_debug', $measure, 10, 5 );
try {
	$demo = $simulation->create( $actor, array(), array( 'scenario' => 'tienda_minima', 'seed' => 655 ), array() );
	$params = array( 'run_id' => $demo['run']['run_id'] );
	$body = array(
		'event_id' => wp_generate_uuid4(), 'expected_version' => $demo['cursor'],
		'channel' => 'whatsapp', 'text' => $text, 'allow_deepseek' => true,
	);
	$result = $practice->turn( $actor, $params, $body, array() );
	$ok = 'deepseek' === $result['advice']['source'] && 1 === $sent
		&& 200 === ( $usage['http'] ?? 0 ) && is_int( $usage['input'] ) && is_int( $usage['output'] )
		&& 'lower_spend' === $usage['intent'] && str_contains( wp_json_encode( $result['result']['messages'] ), '48.000' );
} catch ( Throwable ) {
	$ok = false;
} finally {
	if ( $params ) {
		$simulation->delete( $actor, $params, array( 'confirm' => true ), array() );
	}
	remove_action( 'http_api_debug', $measure, 10 );
	remove_filter( 'pre_http_request', $guard, PHP_INT_MAX );
	remove_filter( 'pre_wp_mail', '__return_false', PHP_INT_MAX );
}
WP_CLI::log( wp_json_encode( array(
	'model' => DeepSeekClassifier::MODEL, 'expected' => 'lower_spend', 'requests' => $sent,
	'prompt_sha256' => hash( 'sha256', PracticeAdvice::PROMPT ), 'elapsed_ms' => (int) ( ( hrtime( true ) - $start ) / 1000000 ),
	'http' => $usage['http'] ?? 0, 'intent' => $usage['intent'] ?? 'unknown',
	'input' => is_int( $usage['input'] ?? null ) ? $usage['input'] : null,
	'output' => is_int( $usage['output'] ?? null ) ? $usage['output'] : null,
) ) );
if ( ! $ok ) {
	WP_CLI::error( 'Resultado incompleto. Revisa el consumo antes de autorizar otro intento.' );
}
WP_CLI::success( 'Una consulta de catálogo. Práctica eliminada.' );
