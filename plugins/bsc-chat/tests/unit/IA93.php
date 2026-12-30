<?php
/** Una foto solo puede sugerir un producto real y disponible. */
declare(strict_types=1);

use BSC\Chat\Application\Assistant\MatchProductName;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}
$src = dirname( __DIR__, 2 ) . '/src';
require_once $src . '/Domain/Sales/Money.php';
require_once $src . '/Domain/Sales/ProductOffer.php';
require_once $src . '/Application/Assistant/MatchProductName.php';

$offer = static fn( int $id, string $label, bool $stock = true ): ProductOffer =>
	new ProductOffer( $id, null, null, 'wc', $stock, new Money( 10000, 'COP' ), $label, 'https://shop.example/p' );
$one   = $offer( 1, 'Crema de Té' );
$two   = $offer( 2, 'Crema de Té Verde' );
$empty = $offer( 3, 'Crema de Té', false );
$cases = array(
	array( '  CREMA DE TÉ ', array( $two, $one ), $one->label ),
	array( 'Crema', array( $two, $one ), null ),
	array( 'Verde', array( $two ), $two->label ),
	array( 'Crema de té', array( $two, $empty ), null ),
	array( 'Crema de té', array( $one, $empty ), null ),
	array( 'Té', array( $one ), null ),
	array( '', array( $one ), null ),
	array( 'Pedido pagado', array( $one ), null ),
);
foreach ( $cases as $index => [ $input, $offers, $expected ] ) {
	if ( MatchProductName::available( $input, $offers ) !== $expected ) {
		throw new RuntimeException( 'IA93 case ' . $index );
	}
}
echo "IA93 OK\n";
