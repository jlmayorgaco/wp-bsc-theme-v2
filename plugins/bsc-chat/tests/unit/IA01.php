<?php
/**
 * Contrato de intención y contexto.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Domain\Assistant\Decision;
use BSC\Chat\Domain\Assistant\DecisionRoute;
use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Assistant\SafeContext;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$root = dirname( __DIR__, 2 ) . '/src';
foreach ( array( 'Intent', 'SafeContext', 'DecisionRoute', 'DecisionReason', 'Decision' ) as $file ) {
	require_once $root . '/Domain/Assistant/' . $file . '.php';
}
foreach ( array( 'IntentClassifier', 'ContextBuilder', 'ReplyComposer' ) as $file ) {
	require_once $root . '/Ports/' . $file . '.php';
}

function check_ia01( bool $condition ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'IA01: contrato incumplido' );
	}
}

function rejects_ia01( callable $operation ): void {
	try {
		$operation();
	} catch ( InvalidArgumentException | TypeError $error ) {
		return;
	}
	throw new RuntimeException( 'IA01: entrada peligrosa aceptada' );
}

$labels = array( 'greeting', 'stock', 'human', 'other', 'explore', 'price_concern', 'compare_sizes', 'lower_spend', 'pause', 'decline_offer', 'buy' );
check_ia01( $labels === array_map( static fn( Intent $intent ): string => $intent->value, Intent::cases() ) );
foreach ( $labels as $label ) {

	$intent = Intent::from( $label );
	$decision = Decision::for_intent( $intent );
	check_ia01( $decision->route instanceof DecisionRoute && '' !== $decision->reason->value );
	check_ia01( $intent === Intent::from_response( '{"intent":"' . $label . '"}' ) );
}
check_ia01( null === Intent::tryFrom( 'https://example.invalid/pay' ) );
foreach ( array( '{"intent":"buy","amount":100}', '{"intent":"buy","url":"https://example.invalid"}', '{"intent":"buy","intent":"greeting"}', '{"intent":"unknown"}', "\v" . '{"intent":"stock"}', '"buy"', '{"intent":"BSC\\\\Action"}', '{"intent":123}' ) as $invalid ) {
	check_ia01( null === Intent::from_response( $invalid ) );
}
check_ia01( DecisionRoute::Review === Decision::for_intent( null )->route );
check_ia01( DecisionRoute::Review === Decision::for_intent( Intent::Buy )->route );
check_ia01( DecisionRoute::Greeting === Decision::for_intent( Intent::Greet )->route );
check_ia01( 'decline-offer' === Decision::for_intent( Intent::Decline )->message );
$context = new SafeContext( '¿Tienen crema?' );
check_ia01( '¿Tienen crema?' === $context->text );
foreach ( array( '', '  ', "\u{200B}", "\xFF", str_repeat( 'a', 601 ), 'hola@example.com', 'https://example.com', '+57 300 123 4567' ) as $unsafe ) {
	rejects_ia01( static fn() => new SafeContext( $unsafe ) );
}
rejects_ia01( static fn() => new SafeContext( new stdClass() ) );
rejects_ia01( static fn() => Decision::for_intent( 'buy' ) );
echo "IA01 OK\n";
