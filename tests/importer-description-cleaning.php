<?php
/** Regression check for the theme's direct product seed importer. Run with php -n. */
if ( 'cli' !== PHP_SAPI ) {
	exit;
}
define( 'ABSPATH', __DIR__ );
function add_filter( ...$args ) {}
function wp_kses_post( $value ) { return $value; }
function sanitize_text_field( $value ) { return trim( strip_tags( $value ) ); }
function esc_html__( $value ) { return $value; }
function esc_html( $value ) { return $value; }
function wc_get_product_id_by_sku( $sku ) { return 'BSC:SK:fixture' === $sku ? 1 : false; }
function wc_get_product( $id ) { return $GLOBALS['bsc_test_product']; }
function get_term_by( ...$args ) { return false; }

class WC_Product_Simple {
	public string $short_description = '';
	public array $metadata = array();
	public function __construct() { $GLOBALS['bsc_test_product'] = $this; }
	public function set_name( $value ) {}
	public function set_regular_price( $value ) {}
	public function set_short_description( $value ) { $this->short_description = $value; }
	public function set_sku( $value ) {}
	public function set_category_ids( $value ) {}
	public function update_meta_data( $key, $value ) { $this->metadata[ $key ] = $value; }
	public function save() {}
}
$GLOBALS['bsc_test_product'] = new WC_Product_Simple();

require dirname( __DIR__ ) . '/inc/product/description.php';
require dirname( __DIR__ ) . '/plugins/bsc-importer/admin/seed-products.php';

$processed = bsc_theme_importer_upload_products( array(
	'sk' => array(
		array(
			'ID' => 'fixture',
			'NAME' => 'Fixture',
			'DESCRIPTION' => '<p>Fórmula.</p><p>50 ml :contentReference[oaicite:4]{index=4}</p>',
			'INGREDIENTS' => '<p>Agua :contentReference[oaicite:2]{index=2}, <b>glicerina</b>.</p>',
			'PRICE' => '10000',
		),
	),
) );
if ( 1 !== $processed ) {
	throw new RuntimeException( 'Seed importer did not process the fixture.' );
}
if ( '<p>Fórmula.</p><p>50 ml</p>' !== $GLOBALS['bsc_test_product']->short_description ) {
	throw new RuntimeException( 'Seed importer persisted editorial citation residue.' );
}
if ( '<p>Agua, <b>glicerina</b>.</p>' !== $GLOBALS['bsc_test_product']->metadata['_BSC_INGREDIENTS'] ) {
	throw new RuntimeException( 'Citation residue survived in imported ingredient metadata.' );
}
echo "PASS direct seed import removes citations in descriptions and ingredients and preserves markup\n";

// A new SKU also triggers the legacy title lookup before construction.
$wpdb = new class {
	public string $posts = 'posts';
	public function prepare( ...$args ) { return ''; }
	public function get_var( $sql ) { return null; }
};
$existing = $GLOBALS['bsc_test_product'];
$text     = '<p>50 ml · Fórmula [A] {index=2} con referencia [1].</p>';
$record   = array( 'ID' => 'new', 'NAME' => 'New', 'PRICE' => '12000', 'DESCRIPTION' => $text );
if ( 1 !== bsc_theme_importer_upload_products( array( 'sk' => array( $record ) ) )
	|| $existing === $GLOBALS['bsc_test_product']
	|| $text !== $GLOBALS['bsc_test_product']->short_description
	|| '' !== $GLOBALS['bsc_test_product']->metadata['_BSC_INGREDIENTS'] ) {
	throw new RuntimeException( 'New product copy or missing ingredients changed.' );
}
echo "PASS new products preserve unrelated references and optional ingredients\n";
