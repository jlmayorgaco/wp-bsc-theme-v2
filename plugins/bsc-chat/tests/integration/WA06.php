<?php
/** La opción de factura y la reutilización de entrega requieren decisiones separadas. */
declare(strict_types=1);

use BSC\Chat\Application\Sales\WhatsAppCheckout as Checkout;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Domain\Sales\CartLine;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;

if ( 'cli' !== PHP_SAPI || defined( 'ABSPATH' ) ) {
	exit( 1 );
}
spl_autoload_register( static function ( string $name ): void {
	if ( str_starts_with( $name, 'BSC\\Chat\\' ) ) {
		require_once __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $name, 9 ) ) . '.php';
	}
} );
function verify_checkout( bool $ok, string $reason ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $reason );
	}
}
$thread = new Conversation( 'thread', 'identity', 1 );
$item = new ProductOffer( 18, null, null, 'bodega', true, new Money( 3900000, 'COP' ), 'Protector', 'https://example.org/a' );
$cart = new Cart( 'cart', 'thread', 1, array( new CartLine( $item, 1 ) ) );
$saved = array( 'name' => 'Laura Demo', 'city' => 'Bogotá', 'address' => 'Calle 10 # 20-30' );
$cases = array(
	[ true, array( 'sí', 'sí' ), 'review' ],
	[ true, array( 'sí', 'factura a mi nombre' ), 'review' ],
	[ true, array( 'sí', 'acepto consumidor final', "Laura Demo\nBogotá\nCalle 10 # 20-30\ndemo@example.org", 'confirmo el pedido' ), 'order' ],
	[ false, array( 'sí', 'sí' ), 'saved' ],
	[ false, array( 'sí', 'otra dirección' ), 'name' ],
	[ false, array( 'sí', 'usar guardada', 'confirmo el pedido' ), 'order' ],
	[ false, array( 'sí', 'usar guardada', 'cambiar dirección', 'Carrera 1 # 5-20', 'confirmo el pedido' ), 'order' ],
);
foreach ( $cases as [ $guest, $texts, $expect ] ) {
	$rows = array();
	$out = array( 'event' => Checkout::start( $thread, $cart, 100, 'buyer', $guest ), 'text' => Checkout::START );
	$orders = 0;
	foreach ( $texts as $idx => $text ) {
		verify_checkout( isset( $out['event'] ) && ! preg_match( '/Laura|Carrera|Calle|Bogotá|example/', $out['event'] ), 'estado privado o paso perdido' );
		if ( 1 === $idx ) {
			verify_checkout( $out['text'] === ( $guest ? Checkout::CONSUMER : Checkout::SAVED ), 'pregunta por modalidad' );
		}
		$rows[] = new Message( count( $rows ) + 1, 'system', 'event', $out['event'], Delivery::Internal );
		$rows[] = new Message( count( $rows ) + 1, 'bot', 'text', $out['text'], Delivery::Delivered );
		$rows[] = new Message( count( $rows ) + 1, 'customer', 'text', $text, Delivery::Received );
		$out = Checkout::advance( $thread, $cart, $rows, 110, 'buyer', $guest,
			static fn( array $fields ): array => array( 'digest' => hash( 'sha256', serialize( $fields ) ), 'text' => 'Total 39.000' ),
			static function ( array $fields ) use ( &$orders, $texts, $guest, $saved ): int {
				verify_checkout( $guest === ! empty( $fields['consumer'] ) && $guest === isset( $fields['email'] ), 'factura' );
				$address = in_array( 'cambiar dirección', $texts, true ) ? 'Carrera 1 # 5-20' : $saved['address'];
				verify_checkout( $address === $fields['address'] && 'Laura Demo' === $fields['name'], 'entrega' );
				return ++$orders;
			}, $saved );
	}
	verify_checkout( isset( $out[ $expect ] ) || ( isset( $out['event'] ) && str_contains( $out['event'], '"step":"' . $expect . '"' ) ), 'respuesta esperada ' . $expect );
	verify_checkout( $orders === ( 'order' === $expect ? 1 : 0 ), 'cantidad de pedidos' );
}
echo "WA06 OK\n";
