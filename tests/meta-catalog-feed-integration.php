<?php
/**
 * Disposable local fixture. Never contacts Meta or any remote endpoint.
 * Optional: BSC_WT_RUN (runner script) and BSC_WT_NAME (theme dir) enable the HTTP-level 404/200 checks in a child process.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'local' !== wp_get_environment_type() || 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST )
	|| ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) {
	exit( 2 );
}
add_filter( 'pre_wp_mail', '__return_true' );
add_filter( 'pre_http_request', static fn() => new WP_Error( 'disabled' ), PHP_INT_MAX );

// Child mode: emulate the public request and report the status the endpoint chose.
if ( in_array( '--endpoint', $GLOBALS['argv'], true ) ) {
	register_shutdown_function( static function (): void {
		echo "\nSTATUS:" . http_response_code() . "\n";
	} );
	bsc_meta_catalog_output_feed();
	exit;
}

function meta_check( $ok, $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	echo "PASS $label\n";
}

/** @return array<string, array<string,string>> items keyed by g:id (+ index to survive duplicates). */
function meta_parse_feed( string $xml ): array {
	$doc = simplexml_load_string( $xml );
	if ( false === $doc ) {
		throw new RuntimeException( 'Feed is not well-formed XML' );
	}
	$items = array();
	foreach ( $doc->channel->item as $item ) {
		$g   = $item->children( 'http://base.google.com/ns/1.0' );
		$row = array();
		foreach ( $g as $name => $value ) {
			$row[ $name ][] = (string) $value;
		}
		$items[] = $row;
	}
	return $items;
}

function meta_run_endpoint(): ?string {
	$runner = getenv( 'BSC_WT_RUN' );
	$theme  = getenv( 'BSC_WT_NAME' );
	if ( ! $runner || ! $theme ) {
		return null;
	}
	$cmd = escapeshellarg( PHP_BINARY ) . ( php_ini_loaded_file() ? ' -c ' . escapeshellarg( php_ini_loaded_file() ) : '' )
		. ' ' . escapeshellarg( $runner ) . ' ' . escapeshellarg( $theme ) . ' ' . escapeshellarg( __FILE__ ) . ' --endpoint 2>&1';
	return (string) shell_exec( $cmd );
}

$orig_meta   = get_option( 'bsc_meta_catalog_enabled', null );
$orig_google = get_option( 'bsc_merchant_feed_enabled', null );
$in_stock    = new WC_Product_Simple();
$sold_out    = new WC_Product_Simple();
$image       = 0;
try {
	// Fixtures: one purchasable item, one sold-out item (both with image and description).
	$in_stock->set_name( 'QA Meta disponible' );
	$in_stock->set_regular_price( '45000' );
	$in_stock->set_status( 'publish' );
	$in_stock->set_stock_status( 'instock' );
	$in_stock->set_short_description( 'Producto de prueba para el catálogo de Meta.' );
	$a = $in_stock->save();
	$image = wp_insert_attachment( array( 'post_title' => 'QA', 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ), false, $a );
	add_filter( 'image_downsize', static function ( $value, $attachment ) use ( $image ) {
		return $image === $attachment ? array( 'https://example.invalid/item.png', 1200, 1200, true ) : $value;
	}, 10, 2 );
	$in_stock->set_image_id( $image );
	$in_stock->set_sale_price( '39000' );
	$in_stock->save();

	$sold_out->set_name( 'QA Meta agotado' );
	$sold_out->set_regular_price( '30000' );
	$sold_out->set_status( 'publish' );
	$sold_out->set_stock_status( 'outofstock' );
	$sold_out->set_short_description( 'Producto agotado de prueba.' );
	$sold_out->set_image_id( $image );
	$b = $sold_out->save();
	bsc_merchant_center_flush_feed_cache();

	// Switch off: no catalog.
	update_option( 'bsc_meta_catalog_enabled', 0 );
	meta_check( false === bsc_meta_catalog_is_enabled(), 'Catalog is off when the option is 0' );
	delete_option( 'bsc_meta_catalog_enabled' );
	meta_check( false === bsc_meta_catalog_is_enabled(), 'Catalog is off by default' );
	$out = meta_run_endpoint();
	if ( null !== $out ) {
		meta_check( str_contains( $out, 'STATUS:404' ) && ! str_contains( $out, '<rss' ), 'Endpoint answers 404 and no XML while off' );
	} else {
		echo "SKIP endpoint 404 check (BSC_WT_RUN/BSC_WT_NAME not set)\n";
	}

	// Switch on.
	update_option( 'bsc_meta_catalog_enabled', 1 );
	update_option( 'bsc_merchant_feed_enabled', 1 );
	meta_check( str_ends_with( bsc_meta_catalog_feed_url(), 'feed=bsc-meta-catalog' ), 'Feed URL uses the bsc-meta-catalog feed' );
	$out = meta_run_endpoint();
	if ( null !== $out ) {
		meta_check( str_contains( $out, 'STATUS:200' ) && str_contains( $out, '<rss' ), 'Endpoint answers 200 with XML once enabled' );
	}

	$google_xml = bsc_merchant_center_build_feed_xml();
	$meta_xml   = bsc_meta_catalog_build_feed_xml();
	$google     = meta_parse_feed( $google_xml );
	$meta       = meta_parse_feed( $meta_xml );
	meta_check( count( $meta ) > 0, 'Meta feed has items (' . count( $meta ) . ')' );
	meta_check( count( $google ) === count( $meta ), 'Same item count as the Google feed' );

	$required = array( 'id', 'title', 'description', 'availability', 'condition', 'price', 'link', 'image_link' );
	$allowed  = array( 'in stock', 'out of stock', 'available for order' );
	$ids      = array();
	foreach ( $meta as $i => $row ) {
		foreach ( $required as $field ) {
			if ( empty( $row[ $field ][0] ) ) {
				throw new RuntimeException( "Item $i lacks $field" );
			}
		}
		if ( ! preg_match( '/^\d+(?:\.\d{1,2})? [A-Z]{3}$/', $row['price'][0] ) || ! str_ends_with( $row['price'][0], ' COP' ) ) {
			throw new RuntimeException( 'Bad price format: ' . $row['price'][0] );
		}
		if ( isset( $row['sale_price'][0] ) && ! preg_match( '/^\d+(?:\.\d{1,2})? COP$/', $row['sale_price'][0] ) ) {
			throw new RuntimeException( 'Bad sale price format' );
		}
		if ( 'new' !== $row['condition'][0] || ! in_array( $row['availability'][0], $allowed, true ) ) {
			throw new RuntimeException( "Item $i has bad condition/availability" );
		}
		if ( ! preg_match( '~^https?://~', $row['link'][0] ) || ! preg_match( '~^https?://~', $row['image_link'][0] ) ) {
			throw new RuntimeException( "Item $i has a non-absolute URL" );
		}
		$ids[] = $row['id'][0];
	}
	meta_check( true, 'Every item has id, title, description, availability, condition, price (<number> COP), link and image_link' );
	meta_check( count( $ids ) === count( array_unique( $ids ) ), 'Item ids are unique' );

	$summary = static function ( array $items ): array {
		$map = array();
		foreach ( $items as $row ) {
			$map[ $row['id'][0] ] = array( $row['item_group_id'][0] ?? '', $row['price'][0], $row['sale_price'][0] ?? '', $row['link'][0], $row['brand'][0] ?? '', $row['gtin'][0] ?? '', $row['mpn'][0] ?? '' );
		}
		ksort( $map );
		return $map;
	};
	meta_check( $summary( $google ) === $summary( $meta ), 'Ids, item_group_id, prices, links, brand and gtin/mpn match the Google feed' );

	$key = bsc_merchant_center_get_item_id( wc_get_product( $a ) );
	$row = null;
	foreach ( $meta as $candidate ) {
		if ( $candidate['id'][0] === $key ) {
			$row = $candidate;
		}
	}
	meta_check( $row && 'in stock' === $row['availability'][0] && '45000.00 COP' === $row['price'][0] && '39000.00 COP' === ( $row['sale_price'][0] ?? '' ), 'In-stock fixture appears with price and sale price' );
	$sold_key = bsc_merchant_center_get_item_id( wc_get_product( $b ) );
	meta_check( ! in_array( $sold_key, $ids, true ) && ! str_contains( $google_xml, '<g:id>' . $sold_key . '<' ), 'Sold-out fixture is excluded from both feeds' );

	// Restock recovers the same id in both feeds.
	$restock = wc_get_product( $b );
	$restock->set_stock_status( 'instock' );
	$restock->save();
	bsc_merchant_center_flush_feed_cache();
	$meta_ids   = array_column( array_column( meta_parse_feed( bsc_meta_catalog_build_feed_xml() ), 'id' ), 0 );
	$google_ids = array_column( array_column( meta_parse_feed( bsc_merchant_center_build_feed_xml() ), 'id' ), 0 );
	meta_check( in_array( $sold_key, $meta_ids, true ) && in_array( $sold_key, $google_ids, true ), 'Restocked item returns with the same id in both feeds' );
	sort( $meta_ids );
	sort( $google_ids );
	meta_check( $meta_ids === $google_ids, 'Id sets stay identical after restock' );
} finally {
	foreach ( array( $in_stock, $sold_out ) as $product ) {
		if ( $product->get_id() ) {
			$product->delete( true );
		}
	}
	if ( $image ) {
		wp_delete_attachment( $image, true );
	}
	null === $orig_meta ? delete_option( 'bsc_meta_catalog_enabled' ) : update_option( 'bsc_meta_catalog_enabled', $orig_meta );
	null === $orig_google ? delete_option( 'bsc_merchant_feed_enabled' ) : update_option( 'bsc_merchant_feed_enabled', $orig_google );
	bsc_merchant_center_flush_feed_cache();
}
echo "ALL PASS\n";
