<?php
/** #351. Only the disposable checkout fixture. Never publish a page. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( ! defined( 'BSC_CHECKOUT_CI' ) || ! BSC_CHECKOUT_CI || 'bsc_checkout_ci' !== DB_NAME
	|| 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(localhost|127\.0\.0\.1)(:\d+)?$/D', DB_HOST ) ) {
	exit( 2 );
}
$check = static function ( $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'FAIL ' . $label );
	}
	echo "PASS $label\n";
};
$install = static function ( string $mode ): void {
	$args = array( $mode, 'demanda' );
	require dirname( __DIR__ ) . '/tools/seo/install-guides.php';
};
$drafts = require dirname( __DIR__ ) . '/tools/seo/guide-drafts.php';
$check( 12 === count( $drafts ) && 12 === count( array_unique( array_column( $drafts, 0 ) ) )
	&& 12 === count( array_unique( array_column( $drafts, 1 ) ) ), 'doce títulos y descripciones diferentes' );
$first = array_key_first( $drafts );
$choices = bsc_guide_selections();
$sku = $choices[ $first ][0];
$check( ! get_page_by_path( 'blog' ) && ! get_page_by_path( $sku, OBJECT, 'product' ), 'rutas libres en la tienda desechable' );
$created = array();
$capture = static function ( $id, $post, $update ) use ( &$created ) {
	if ( ! $update && 'page' === $post->post_type ) {
		$created[] = $id;
	}
};
add_action( 'wp_insert_post', $capture, 10, 3 );
$product = new WC_Product_Simple();
try {
	$blocked = false;
	try {
		$install( 'publish' );
	} catch ( RuntimeException $error ) {
		$blocked = str_contains( $error->getMessage(), 'draft demanda' );
	}
	$check( $blocked && ! $created, 'no existe publicación masiva del lote' );
	$install( 'draft' );
	$parent = get_page_by_path( 'blog' );
	$check( 13 === count( $created ) && 'draft' === $parent->post_status && ! bsc_guide_siblings( $parent->ID ), 'índice y páginas sin exposición pública' );
	foreach ( $drafts as $slug => list( $title, $description, $content ) ) {
		$page = get_page_by_path( 'blog/' . $slug );
		$check( $page && 'draft' === $page->post_status && $parent->ID === $page->post_parent && ! bsc_guide_url( 'blog/' . $slug )
			&& $title === $page->post_title && $description === get_post_meta( $page->ID, '_bsc_seo_description', true )
			&& mb_strlen( $description ) <= 160 && 2 === substr_count( $page->post_content, '<h2>' )
			&& ! str_contains( $page->post_content, 'href=' ) && ! empty( $choices[ $slug ] ), "borrador y selección dinámica de $slug" );
		$url = home_url( "/blog/$slug/" );
		$data = array( '@context' => 'https://schema.org', 'url' => $url, 'name' => $page->post_title, 'description' => $description );
		$schema = bsc_guide_article_schema( $page, $data, bsc_seo_get_organization_schema() );
		$json = json_decode( wp_json_encode( $schema ), true, 512, JSON_THROW_ON_ERROR );
		$check( 'BlogPosting' === $json['@type'] && $title === $json['headline'] && $url === $json['mainEntityOfPage']
			&& $json['author']['@id'] === $json['publisher']['@id'] && ! empty( $json['publisher']['@id'] )
			&& filter_var( $json['image'], FILTER_VALIDATE_URL ) && strtotime( $json['datePublished'] ) && strtotime( $json['dateModified'] ), "JSON-LD de $slug" );
	}
	$id = get_page_by_path( 'blog/' . $first )->ID;
	wp_update_post( array( 'ID' => $id, 'post_title' => 'Edición manual' ) );
	$install( 'draft' );
	$check( 13 === count( $created ) && 'Edición manual' === get_post( $id )->post_title && 'draft' === get_post_status( $id ), 'repetir conserva la edición y el estado' );

	$product->set_name( 'Referencia de ensayo' );
	$product->set_description( 'Descripción de ensayo' );
	$product->set_slug( $sku );
	$product->set_regular_price( '32000' );
	$product->set_manage_stock( true );
	$product->set_stock_quantity( 1 );
	$product->set_status( 'publish' );
	$product->save();
	add_filter( 'woocommerce_product_get_image_id', static fn() => 999999, 10, 0 );
	add_filter( 'image_downsize', static fn() => array( home_url( '/fixture.png' ), 512, 512, false ), 10, 0 );
	$check( $product->get_id() === ( bsc_guide_products( $first )[0]['product'] ?? null )?->get_id(), 'aparece el producto disponible' );
	wc_update_product_stock( $product, 0, 'set' );
	$check( ! bsc_guide_products( $first ), 'al agotarse desaparece el enlace' );
} finally {
	remove_action( 'wp_insert_post', $capture, 10 );
	if ( $product->get_id() ) {
		$product->delete( true );
	}
	foreach ( array_reverse( $created ) as $id ) {
		wp_delete_post( $id, true );
	}
}
