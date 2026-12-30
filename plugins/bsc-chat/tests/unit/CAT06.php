<?php
/**
 * Pruebas de recomendaciones y combos.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Actions\BuildBundle;
use BSC\Chat\Application\Actions\RecommendProducts;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Infrastructure\Store\GrowthBundles;
use BSC\Chat\Ports\Catalog;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$root = dirname( __DIR__, 2 );
foreach ( array(
	'/src/Domain/Sales/Money.php',
	'/src/Domain/Sales/ProductOffer.php',
	'/src/Domain/Sales/CartLine.php',
	'/src/Domain/Sales/Cart.php',
	'/src/Ports/Catalog.php',
	'/src/Infrastructure/Store/GrowthBundles.php',
	'/src/Application/Actions/RecommendProducts.php',
	'/src/Application/Actions/BuildBundle.php',
) as $file ) {
	require_once $root . $file;
}

/**
 * Catálogo sintético mutable para simular cambios de oferta.
 */
final class Cat06Catalog implements Catalog {
	/**
	 * @param array<int,ProductOffer> $offers Ofertas sintéticas.
	 */
	public function __construct( public array $offers ) {}

	/** {@inheritDoc} */
	public function find( int $product_id, ?int $variation_id = null, ?string $variant_key = null ): ?ProductOffer {
		return $this->offers[ $product_id ] ?? null;
	}
}

/**
 * Verifica una condición.
 *
 * @param bool $condition Resultado esperado.
 * @throws RuntimeException Si falla la condición.
 */
function check_cat06( bool $condition ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'CAT06: resultado incorrecto' );
	}
}

$offers = array();
foreach ( array( 1 => 5000000, 2 => 6000000, 3 => 4000000, 4 => 2000000, 5 => 1000000 ) as $id => $price ) {
	$offers[ $id ] = new ProductOffer( $id, null, null, 'bodega', 5 !== $id, new Money( $price, 'COP' ), 'Producto ' . $id, 'https://example.invalid/' . $id );
}
$catalog = new Cat06Catalog( $offers );
$growth  = new GrowthBundles( $catalog, static fn( string $need ): array => array( 1, 2, 3, 4, 5 ) );
$source  = $growth->offers( ... );
$recommend = new RecommendProducts( $source );
$bundle    = new BuildBundle(
	$source,
	static fn ( ProductOffer $offer, int $quantity ): bool => $quantity <= ( 3 === $offer->product_id ? 2 : 5 ),
	static fn (): string => '3ab1acda-cd70-4792-865d-a128ce5d9866'
);
$need      = 'Rutina con dos cremas y protector ya comprado';
$result    = $recommend->handle( $need, 15000000, array( 1, 2 ), array( 3, 4 ) );
check_cat06( 2 === count( $result ) && 3 === $result[0]->product_id );
$proposal = $bundle->handle( $need, array( 3 => 1, 4 => 1 ), array( 1, 2 ), 15000000, 'thread-1', null );
check_cat06( null !== $proposal && 6000000 === $proposal['subtotal'] && null === $proposal['cart'] );
$accepted = $bundle->handle( $need, array( 3 => 1, 4 => 1 ), array( 1, 2 ), 15000000, 'thread-1', $proposal['key'] ?? '' );
check_cat06( null !== $accepted && null !== $accepted['cart'] && 'thread-1' === $accepted['cart']->thread_id );
check_cat06( array() === $recommend->handle( $need, 15000000, array(), array( 99, 5 ) ) );
check_cat06( array() === $recommend->handle( 'Diagnóstico de dermatitis', 15000000, array(), array( 3 ) ) );
check_cat06( null === $bundle->handle( 'Promesa garantizada de cura', array( 3 => 1 ), array(), 15000000, 'thread-1', null ) );
check_cat06( null === $bundle->handle( $need, array( 99 => 1 ), array(), 15000000, 'thread-1', null ) );
check_cat06( null === $bundle->handle( $need, array( 5 => 1 ), array(), 15000000, 'thread-1', null ) );
check_cat06( null === $bundle->handle( $need, array( 3 => 3, 4 => 2 ), array(), 15000000, 'thread-1', null ) );
check_cat06( null === $bundle->handle( $need, array( 3 => 1 ), array( 3 ), 15000000, 'thread-1', null ) );
check_cat06( null === $bundle->handle( $need, array( 3 => 3 ), array(), 15000000, 'thread-1', null ) );
check_cat06( null === $bundle->handle( $need, array( 3 => 2, 4 => 4 ), array(), 15000000, 'thread-1', null ) );
check_cat06( '3ab1acda-cd70-4792-865d-a128ce5d9866' === $accepted['cart']->id );
$catalog->offers[3] = new ProductOffer( 3, null, null, 'bodega', true, new Money( 5000000, 'COP' ), 'Producto 3', 'https://example.invalid/3' );
$changed = $bundle->handle( $need, array( 3 => 1, 4 => 1 ), array(), 15000000, 'thread-1', $proposal['key'] ?? '' );
check_cat06( null !== $changed && null === $changed['cart'] && 7000000 === $changed['subtotal'] );
echo "CAT06 OK\n";
