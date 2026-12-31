<?php
/** Standalone ranking fixtures. Never write to products, inventory or the options table. */
if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ );
class WooCommerce {}
class WC_Product {
	public function __construct( private int $id ) {}
	public function get_id(): int { return $this->id; }
	public function get_status(): string { return 'publish'; }
	public function is_purchasable(): bool { return true; }
	public function get_stock_quantity(): int { return $GLOBALS['stock'][ $this->id ]; }
}
function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function get_the_terms( $id, $taxonomy ) { return $GLOBALS['labels'][ $id ] ?? false; }
function update_meta_cache( ...$args ) {}
function _prime_post_caches( ...$args ) {}
function absint( $v ) { return abs( (int) $v ); }
function sanitize_text_field( $v ) { return trim( $v ); }
function remove_accents( $v ) { return str_replace( 'ó', 'o', $v ); }
function is_wp_error( $v ) { return false; }
function wc_get_product( $id ) { return new WC_Product( $id ); }
function get_the_title( $id ) { return $GLOBALS['titles'][ $id ]; }
function get_post_meta( $id, $key, $single ) { return '_sku' === $key ? ( $GLOBALS['skus'][ $id ] ?? '' ) : ''; }
function get_terms( $args ) {
	return 'protectores solares' === ( $args['name__like'] ?? '' ) ? array( 10 ) : array();
}
class WP_Query {
	public array $posts;
	public function __construct( array $args ) {
		$this->posts = match ( true ) {
			isset( $args['tax_query'] ) => array( 1, 2, 3 ),
			isset( $args['meta_query'] ) => 'bsc-12' === $args['meta_query'][0]['value'] ? array( 7, 8 ) : ( '345' === $args['meta_query'][0]['value'] && '=' !== $args['meta_query'][0]['compare'] ? array( 5 ) : array() ),
			'piel grasa' === $args['s'] => array_values( array_intersect( array( 4, 3 ), $args['post__in'] ) ),
			'booster' === $args['s'] => array( 1, 5 ),
			'hidratante' === $args['s'] => array( 4, 5, 6 ),
			'345' === $args['s'] => array( 4, 6 ),
			'melaxin' === $args['s'] => array( 2 ),
			'crema nube' === $args['s'] => array( 9, 10 ),
			'serum' === $args['s'] && array( 'post_title' ) === $args['search_columns'] => array( 1, 3 ),
			'niacinamide' === $args['s'] && array( 'post_title' ) === $args['search_columns'] => array( 4 ),
			default => array(),
		};
	}
}
require dirname( __DIR__ ) . '/inc/ajax/search-actions.php';
$titles = array( 1 => 'SPF', 2 => 'Dr. Melaxin SPF', 3 => 'Solar mate', 4 => 'Limpiador', 5 => 'Booster', 6 => '345 Relief' );
$stock = array_fill( 1, 6, 1 );
$stock[2] = 0;
function verify_search( string $term, array $expected ): void {
	$full = bsc_search_get_product_ids( $term, 24, 1 );
	$menu = bsc_search_get_product_ids( $term, 8, 1, true );
	if ( $full['ids'] !== $expected || $full['total'] !== count( $expected ) || $menu['ids'] !== array_slice( $expected, 0, 8 ) ) {
		throw new RuntimeException( 'Unexpected search ranking for ' . $term );
	}
	echo "PASS $term\n";
}
verify_search( 'bloqueador', array( 1, 3 ) );
verify_search( 'Protector solar piel grasa', array( 3, 1 ) );
verify_search( 'bóster', array( 5, 1 ) );
verify_search( 'boster', array( 5, 1 ) );
verify_search( '345', array( 6, 4 ) );
verify_search( 'Dr. Melaxin', array() );
$stock[2] = 1;
verify_search( 'Dr Melaxin', array( 2 ) );
$stock[1] = 0;
verify_search( 'bloqueadores solares', array( 2, 3 ) );
verify_search( 'SPF 50+', array( 2, 3 ) );
verify_search( 'sunscreens', array( 2, 3 ) );
verify_search( 'suero', array( 3 ) );
verify_search( 'serun', array( 3 ) );
verify_search( 'niacimida', array( 4 ) );
verify_search( 'niacinamida', array( 4 ) );
$titles[4] = 'Hidratante fragrance-free';
$titles[5] = 'Hair Perfume Serum';
$labels[6] = array( (object) array( 'name' => 'Sin alcohol' ) );
verify_search( 'hidratante sin perfume', array( 4 ) );
verify_search( 'hidratante libre de fragancia', array( 4 ) );
verify_search( 'hidratante sin alcohol', array( 6 ) );
verify_search( 'hidratante sin siliconas', array() );
verify_search( 'sin perfume', array() );
$titles[2] = 'Non-tinted Sunscreen';
$titles[3] = 'Tinted Sunscreen';
verify_search( 'protector solar con color', array( 3 ) );
verify_search( 'protector solar sin color', array( 2 ) );
$stock[4] = 0;
verify_search( 'hidratante sin fragancia', array() );
// #367: a whole SKU or name wins over codes and names that only contain it.
$titles += array( 7 => 'Tónico BSC-120', 8 => 'Tónico', 9 => 'Crema Nube Intensa', 10 => 'Crema Nube' );
$skus  = array( 7 => 'BSC-120', 8 => 'bsc-12' );
$stock += array( 7 => 1, 8 => 1, 9 => 1, 10 => 1 );
verify_search( 'BSC-12', array( 8, 7 ) );
verify_search( 'Crema  Nube', array( 10, 9 ) );
$stock[10] = 0;
verify_search( 'crema nube', array( 9 ) );
