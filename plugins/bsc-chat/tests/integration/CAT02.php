<?php
/**
 * Exercise the catalog with isolated WooCommerce and BSC doubles.
 *
 * @package BSC\Chat
 */
declare(strict_types=1);

use BSC\Chat\Infrastructure\Store\BscCatalog;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

require_once __DIR__ . '/../../src/Domain/Sales/Money.php';
require_once __DIR__ . '/../../src/Domain/Sales/ProductOffer.php';
require_once __DIR__ . '/../../src/Ports/Catalog.php';
require_once __DIR__ . '/../../src/Infrastructure/Store/BscCatalog.php';

/** Check a test condition. */
function cat02_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

/** Minimal product double. */
class WC_Product {
	public function __construct( private int $id, private string $name, private string $price, private string $status = 'publish', private string $type = 'simple', private int $parent = 0 ) {}
	public function get_id(): int { return $this->id; }
	public function get_catalog_visibility(): string { return 'visible'; }
	public function get_type(): string { return $this->type; }
	public function is_on_backorder( int $quantity ): bool { return ! empty( $GLOBALS['cat02_backorder'][ $this->id ] ); }
	public function get_stock_status(): string { return 'instock'; }
	public function variation_is_visible(): bool { return true; }
	public function get_name(): string { return $this->name; }
	public function get_status(): string { return $this->status; }
	public function is_visible(): bool { return true; }
	public function is_purchasable(): bool { return true; }
	public function is_in_stock(): bool { return true; }
	public function get_price(): string { return $this->price; }
	public function get_permalink(): string { return 'https://example.test/producto/' . $this->id; }
	public function get_sku(): string { return 'SKU-' . $this->id; }
	public function is_type( string $type ): bool { return $this->type === $type; }
	public function get_parent_id(): int { return $this->parent; }
	public function get_children(): array { return array( 6 ); }
}

class WC_Product_Variation extends WC_Product {}

/** Return a fixture product. */
function wc_get_product( int $id ): WC_Product|false { return $GLOBALS['cat02_products'][ $id ] ?? false; }
/** Return fixture search results. */
function get_posts( array $args ): array { return array_keys( $GLOBALS['cat02_products'] ); }
function wp_get_post_parent_id( int $id ): int { return $GLOBALS['cat02_products'][ $id ]->get_parent_id(); }
function remove_accents( string $text ): string { return strtr( $text, array( 'é' => 'e' ) ); }
/** Resolve an exact fixture SKU. */
function wc_get_product_id_by_sku( string $sku ): int {
	foreach ( $GLOBALS['cat02_products'] as $product ) {
		if ( $product->get_sku() === $sku ) {
			return $product->get_id();
		}
	}
	return 0;
}
/** Read fixture metadata. */
function get_post_meta( int $id, string $key, bool $single ): mixed { return ''; }
/** Return the fixture currency. */
function get_woocommerce_currency(): string { return 'COP'; }
/** Read fixture matrix. */
function bsc_get_product_variant_matrix( int $id, bool $include_disabled = false ): array { return $GLOBALS['cat02_matrix'][ $id ] ?? array(); }
/** Return cart variant price. */
function bsc_product_variant_effective_price( array $row ): string { return '' !== ( $row['sale_price'] ?? '' ) ? $row['sale_price'] : $row['regular_price']; }

/** Stock double exposing only read methods. */
class BSC_Stock {
	public static function has_dual_stock( int $id ): bool { return true; }
	public static function get_stock( int $id ): array { return $GLOBALS['cat02_stock'][ $id ]; }
}

$GLOBALS['cat02_products'] = array(
	1 => new WC_Product( 1, 'Crema', '69900' ),
	2 => new WC_Product( 2, 'Privado', '1', 'private' ),
	3 => new WC_Product( 3, 'Matriz', '100' ),
	4 => new WC_Product( 4, 'Showroom', '200' ),
	5 => new WC_Product( 5, 'Variable', '100', 'publish', 'variable' ),
	6 => new WC_Product_Variation( 6, 'Variable grande', '99.50', 'publish', 'variation', 5 ),
);
$GLOBALS['cat02_stock'] = array(
	1 => array( 'bodega' => 2, 'tienda' => 5, 'envio_tipo' => 'ambos' ),
	4 => array( 'bodega' => 0, 'tienda' => 5, 'envio_tipo' => 'tienda' ),
	6 => array( 'bodega' => 1, 'tienda' => 0, 'envio_tipo' => 'bodega' ),
);
$GLOBALS['cat02_matrix'] = array( 3 => array(
	array( 'key' => 'rojo-s', 'color_name' => 'Rojo', 'size_name' => 'S', 'regular_price' => '100', 'sale_price' => '80', 'stock_bodega' => 2, 'stock_tienda' => 1, 'enabled' => true ),
	array( 'key' => 'azul-m', 'color_name' => 'Azul', 'size_name' => 'M', 'regular_price' => '120', 'sale_price' => '', 'stock_bodega' => 0, 'stock_tienda' => 1, 'enabled' => true ),
	array( 'key' => 'oculto', 'regular_price' => '1', 'sale_price' => '', 'stock_bodega' => 5, 'stock_tienda' => 0, 'enabled' => false ),
) );

$catalog = new BscCatalog();
$offer = $catalog->find( 1 );
cat02_check( null !== $offer && $offer->price->cents === 6990000 && 'bodega' === $offer->stock_source, 'simple dual stock' );
cat02_check( null === $catalog->find( 2 ), 'private product' );
cat02_check( null === $catalog->find( 4 ), 'showroom cannot ship' );
cat02_check( null === $catalog->find( 3 ), 'matrix needs selection' );
$variant = $catalog->find( 3, null, 'rojo-s' );
cat02_check( null !== $variant && 8000 === $variant->price->cents && 'rojo-s' === $variant->variant_key, 'matrix sale price' );
cat02_check( null === $catalog->find( 3, null, 'oculto' ) && null === $catalog->find( 3, null, 'azul-m' ), 'disabled and showroom variants' );
cat02_check( null === $catalog->find( 5 ) && null === $catalog->find( 5, 1 ), 'variation ownership' );
$variation = $catalog->find( 5, 6 );
cat02_check( null !== $variation && 9950 === $variation->price->cents && $variation->requires_variation, 'Woo variation' );
cat02_check( count( $catalog->search( 'SKU-1' ) ) === 1, 'SKU search' );
cat02_check( count( $catalog->search( 'Crema' ) ) === 1 && 0 === count( $catalog->search( 'Privado' ) ), 'public name search' );
cat02_check( 1 === count( $catalog->search( 'CréMa' ) ), 'accents' );
cat02_check( count( $catalog->search( 'Rojo' ) ) === 1, 'variant search' );
cat02_check( count( $catalog->search( 'SKU-6' ) ) === 1, 'variation SKU search' );
cat02_check( $GLOBALS['cat02_stock'][1]['bodega'] === 2 && $GLOBALS['cat02_matrix'][3][0]['stock_bodega'] === 2, 'read only' );
$GLOBALS['cat02_backorder'][1] = true;
cat02_check( null === $catalog->find( 1 ), 'backorder cannot ship' );
unset( $GLOBALS['cat02_backorder'][1] );
$GLOBALS['cat02_stock'][1]['envio_tipo'] = 'encargo';
cat02_check( null === $catalog->find( 1 ), 'encargo cannot ship' );
echo "CAT02 OK\n";
