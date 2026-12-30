<?php
/**
 * Verify commercial values without store services.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Domain\Sales\CartLine;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	http_response_code( 403 );
	exit( 1 );
}

foreach ( array( 'Money', 'ProductOffer', 'CartLine', 'Cart' ) as $class ) {
	require_once __DIR__ . '/../../src/Domain/Sales/' . $class . '.php';
}

function bsc_cat01_check( bool $condition, string $label ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $label );
	}
}

function bsc_cat01_reject( callable $operation ): void {
	try {
		$operation();
	} catch ( InvalidArgumentException | OverflowException $error ) {
		return;
	}
	throw new RuntimeException( 'Expected rejection' );
}

$price = new Money( 6990000, 'COP' );
$small = new ProductOffer( 10, 11, '125 ml', 'warehouse', true, $price, 'Espuma 125 ml', 'https://example.test/espuma' );
$large = new ProductOffer( 10, 12, '250 ml', 'warehouse', true, $price, 'Espuma 250 ml', 'https://example.test/espuma' );
$matrix_a = new ProductOffer( 10, null, 'rosado-s', 'bodega', true, $price, 'Rosado S', 'https://example.test/rosado' );
$matrix_b = new ProductOffer( 10, null, 'rosado-m', 'bodega', true, $price, 'Rosado M', 'https://example.test/rosado' );
$matrix_cart = new Cart( 'matrix', 'thread', 1, array( new CartLine( $matrix_a, 1 ), new CartLine( $matrix_b, 1 ) ) );
bsc_cat01_check( 2 === count( $matrix_cart->lines ), 'distinct matrix options' );
bsc_cat01_reject( static fn() => new Cart( 'matrix', 'thread', 1, array( new CartLine( $matrix_a, 20 ), new CartLine( $matrix_a, 1 ) ) ) );
$alias = new ProductOffer( 10, 11, 'different label', 'warehouse', true, $price, 'Espuma 125 ml', 'https://example.test/espuma' );
bsc_cat01_reject( static fn() => new Cart( 'cart', 'thread', 1, array( new CartLine( $small, 20 ), new CartLine( $alias, 1 ) ) ) );
$cart = new Cart( 'cart', 'thread', 1, array( new CartLine( $small, 2 ), new CartLine( $large, 1 ) ) );
bsc_cat01_check( 20970000 === $cart->subtotal()->cents, 'subtotal' );
bsc_cat01_check( 2 === count( $cart->lines ) && 'checkout' === $cart->delivery_cost, 'variants and shipping' );
bsc_cat01_reject( static fn() => $price->plus( new Money( 1, 'USD' ) ) );
bsc_cat01_reject( static fn() => ( new Money( PHP_INT_MAX, 'COP' ) )->times( 2 ) );
bsc_cat01_reject( static fn() => new CartLine( $small, -1 ) );
bsc_cat01_reject( static fn() => new CartLine( $small, 21 ) );
bsc_cat01_reject( static fn() => new Cart( 'cart', 'thread', 1, array( new CartLine( $small, 20 ), new CartLine( $small, 1 ) ) ) );
bsc_cat01_reject( static fn() => new Cart( 'cart', 'thread', 0, array( new CartLine( $small, 1 ) ) ) );
bsc_cat01_reject( static fn() => $price->plus( new Money( PHP_INT_MAX, 'COP' ) ) );
bsc_cat01_reject( static fn() => new CartLine( new ProductOffer( 10, 11, '125 ml', 'warehouse', false, $price, 'Espuma', 'https://example.test/espuma' ), 1 ) );
bsc_cat01_reject( static fn() => new ProductOffer( 10, null, null, 'warehouse', true, $price, 'Espuma', 'https://example.test/espuma', true ) );
bsc_cat01_reject( static fn() => new Money( 0, 'COP' ) );
bsc_cat01_check( 0 === ( new Money( 0, 'COP', true ) )->cents, 'authorized zero' );
$lines = array();
foreach ( range( 1, 21 ) as $id ) {
	$offer = new ProductOffer( $id, null, null, 'store', true, $price, 'Prueba', 'https://example.test/producto' );
	$lines[] = new CartLine( $offer, 1 );
}
bsc_cat01_reject( static fn() => new Cart( 'c', 't', 1, $lines ) );
array_pop( $lines );
bsc_cat01_check( 20 === count( ( new Cart( 'c', 't', 1, $lines ) )->lines ), '20 lines' );
foreach ( array( 'http://example.test', 'https://user@example.test', 'javascript:alert(1)', 'https://bad url' ) as $url ) {
	bsc_cat01_reject( static fn() => new ProductOffer( 10, null, null, 'store', true, $price, 'Prueba', $url ) );
}
echo "CAT01 OK\n";
