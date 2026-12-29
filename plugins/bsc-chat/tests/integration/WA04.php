<?php
/** Referencias de WhatsApp con catálogo y conversación locales. */
declare(strict_types=1);

use BSC\Chat\Application\Sales\WhatsAppOptions as Options;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Domain\Sales\CartLine;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) || defined( 'ABSPATH' ) ) {
	exit( 1 );
}
spl_autoload_register( static function ( string $name ): void {
	if ( str_starts_with( $name, 'BSC\\Chat\\' ) ) {
		require_once __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $name, 9 ) ) . '.php';
	}
} );
function wa04_check( bool $ok, string $reason ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $reason );
	}
}
$thread = new Conversation( 'thread', 'identity', 1 );
$offers = array();
foreach ( array( 5000000, 3000000, 4000000 ) as $i => $price ) {
	$offers[] = new ProductOffer( 10 + $i, null, null, 'bodega', true, new Money( $price, 'COP' ), 'Producto ' . $i, 'https://example.org/p' );
}
$history = array(
	new Message( 1, 'system', 'event', Options::remember( $thread, $offers, 1000 ), Delivery::Internal ),
	new Message( 2, 'bot', 'text', 'Estas son las opciones', Delivery::Delivered ),
	new Message( 3, 'customer', 'text', 'el segundo', Delivery::Received ),
	new Message( 4, 'customer', 'text', 'y dos del primero', Delivery::Received ),
);
$choose = static function ( string $text, int $time = 1100, ?Cart $cart = null ) use ( $thread, &$history ): ?array {
	return Options::selection( $thread, $cart, $text, $time, static fn(): array => $history );
};
$lines = $choose( "el segundo\ny dos del primero" )['quote'] ?? array();
wa04_check( 11 === $lines[0]['product_id'] && 10 === $lines[1]['product_id'] && 2 === $lines[1]['quantity'], 'ráfaga y cantidades' );
wa04_check( 11 === $choose( 'el más baratico' )['quote'][0]['product_id'], 'precio coloquial' );
wa04_check( 11 === $choose( 'el segudno' )['quote'][0]['product_id'], 'ordinal con error' );
wa04_check( 5 === $choose( 'tres del segundo y dos del segundo' )['quote'][0]['quantity'], 'suma de cantidades' );
$cart = new Cart( 'cart', 'thread', 2, array( new CartLine( $offers[0], 1 ), new CartLine( $offers[1], 1 ) ) );
wa04_check( 'cart' === $choose( 'dame el segundo', 1100, $cart )['cart'], 'agregar al carrito' );
wa04_check( array( 'remove' => array( 'l2' ) ) === $choose( 'mejor quita el segundo', 1100, $cart ), 'quitar línea identificada' );
wa04_check( null === $choose( 'mejor quita ese', 1100, $cart ), 'referencia ambigua' );
foreach ( array( 'ese', 'mejor quita ese', 'el segundo pero no lo agregues', '¿el segundo?', 'el primero y no el segundo', 'el más barato y cuánto cuesta', 'el cuarto', 'el segundo y cancela todo' ) as $text ) {
	wa04_check( null === $choose( $text, 1100, $cart ), 'frase dudosa: ' . $text );
}
foreach ( array( 'quita dos del segundo', 'quita uno del primero', 'quita agrega el segundo' ) as $ambiguous ) {
	wa04_check( null === $choose( $ambiguous, 1100, $cart ), 'no eliminar la línea completa al indicar unidades' );
}
wa04_check( null === $choose( 'el segundo', 2000 ), 'opciones vencidas' );
$original = $history[0];
$history[0] = new Message( 1, 'system', 'event', Options::remember( $thread, array( $offers[1], $offers[1] ), 1000 ), Delivery::Internal );
wa04_check( null === $choose( 'el más económico' ), 'mínimo empatado' );
$history[0] = new Message( 1, 'system', 'event', Options::remember( $thread, array( $offers[1] ), 1000 ), Delivery::Internal );
wa04_check( array( 'remove' => array( 'l2' ) ) === $choose( 'quita ese', 1100, $cart ), 'referencia única' );
$history[0] = $original;
$new_generation = new Conversation( 'thread', 'identity', 1, generation: $thread->generation + 1 );
wa04_check( null === Options::selection( $new_generation, null, 'la primera', 1100, static fn() => $history ), 'otra generación' );
$history[1] = new Message( 2, 'bot', 'text', 'Opciones', Delivery::Pending );
wa04_check( null === $choose( 'el segundo' ), 'sin entrega' );
$history = array();
wa04_check( null === $choose( 'el segundo' ), 'sin contexto' );
echo "OK WA04\n";
