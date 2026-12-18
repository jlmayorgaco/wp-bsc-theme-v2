<?php
/**
 * Pruebas de venta consultiva.
 *
 * @package BSC\Chat
 */
declare(strict_types=1);

use BSC\Chat\Application\Sales\Advise;
use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Domain\Sales\SizeOptions;
use BSC\Chat\Infrastructure\AI\MarkdownReplies;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}
$root = dirname( __DIR__, 2 );
foreach ( array( 'Domain/Sales/Money', 'Domain/Sales/ProductOffer', 'Domain/Sales/SizeOptions', 'Domain/Inbox/ConversationState', 'Domain/Inbox/Conversation', 'Domain/Assistant/Intent', 'Domain/Assistant/SafeContext', 'Ports/ReplyComposer', 'Infrastructure/AI/MarkdownReplies', 'Application/Sales/Advise' ) as $file ) {
	require_once $root . '/src/' . $file . '.php';
}
/**
 * Verifica el resultado esperado.
 *
 * @param bool $condition Condición.
 * @throws RuntimeException Si falla.
 */
function check_cat05( bool $condition ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'CAT05: resultado incorrecto' );
	}
}
$catalog = array();
foreach ( array( 'price-concern', 'compare-sizes', 'lower-spend', 'pause', 'decline-offer', 'explore', 'buy', 'handoff' ) as $key ) {
	$path = 'messages/es_CO/' . $key . '.md';
	$catalog[ $path ] = array( 'text' => is_file( $root . '/' . $path ) ? file_get_contents( $root . '/' . $path ) : '' );
}
$advise = new Advise( new MarkdownReplies( $catalog ) );
$thread = new Conversation( 't', 'i', 1 );
$context = new SafeContext( 'Quiero comparar' );
$a = new ProductOffer( 1, 2, '50 ml', 'stock', true, new Money( 4200000, 'COP' ), 'Espuma 50 ml', 'https://example.invalid/1' );
$b = new ProductOffer( 1, 3, '125 ml', 'stock', true, new Money( 6990000, 'COP' ), 'Espuma 125 ml', 'https://example.invalid/2' );
$sizes = new SizeOptions( 't', 1, $a, 50, 'formula', $b, 125, 'formula' );
check_cat05( str_contains( $advise->handle( Intent::CompareSizes, $thread, $sizes, $context ), '$559,20' ) );
check_cat05( str_contains( $advise->handle( Intent::LowerSpend, $thread, $sizes, $context ), 'Espuma 50 ml' ) );
check_cat05( str_contains( $advise->handle( Intent::CompareSizes, $thread, new SizeOptions( 'other', 1, $a, 50, 'formula', $b, 125, 'formula' ), $context ), 'equipo de BSC' ) );
$handoff = 'Voy a pedirle al equipo de BSC';
$unavailable = new ProductOffer( 1, 3, '125 ml', 'stock', false, new Money( 6990000, 'COP' ), 'Espuma 125 ml', 'https://example.invalid/2' );
foreach ( array(
	new SizeOptions( 't', 2, $a, 50, 'formula', $b, 125, 'formula' ),
	new SizeOptions( 't', 1, $a, 50, 'formula', $b, 125, 'otra' ),
	new SizeOptions( 't', 1, $a, null, 'formula', $b, 125, 'formula' ),
	new SizeOptions( 't', 1, $a, 50, 'formula', $unavailable, 125, 'formula' ),
	new SizeOptions( 't', 1, $a, 50, 'formula', $b, 50, 'formula' ),
) as $invalid ) {
	check_cat05( str_starts_with( $advise->handle( Intent::CompareSizes, $thread, $invalid, $context ), $handoff ) );
}
check_cat05( str_starts_with( $advise->handle( Intent::LowerSpend, $thread, $sizes, $context, new Money( 3000000, 'COP' ) ), $handoff ) );
check_cat05( str_starts_with( $advise->handle( Intent::CompareSizes, $thread, $sizes, new SafeContext( 'Mi presupuesto es 30000' ) ), $handoff ) );
check_cat05( str_contains( $advise->handle( Intent::CompareSizes, $thread, $sizes, $context ), '$840,00' ) );
check_cat05( str_contains( $advise->handle( Intent::Buy, $thread, null, $context ), 'asesora' ) );
check_cat05( ! str_contains( $advise->handle( Intent::Decline, $thread, null, $context ), '?' ) );
check_cat05( ! str_contains( $advise->handle( Intent::Pause, $thread, null, $context ), '?' ) );
check_cat05( 1 === substr_count( $advise->handle( Intent::PriceConcern, $thread, null, $context ), '?' ) );
check_cat05( 1 === substr_count( $advise->handle( Intent::Explore, $thread, null, $context ), '?' ) );
echo "CAT05 OK\n";
