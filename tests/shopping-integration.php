<?php
/** Disposable local fixture. Never request a remote image, payment or Google endpoint. */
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
function shopping_check( $ok, $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	echo "PASS $label\n";
}

$fixture = new WC_Product_Simple();
$sold_out = new WC_Product_Simple();
$variable = new WC_Product_Variable();
$variants = array();
$image = 0;
try {
	$fixture->set_name( 'QA catálogo con opciones' );
	$fixture->set_regular_price( '75000' );
	$fixture->set_status( 'publish' );
	$fixture->set_stock_status( 'instock' );
	$fixture->set_short_description( 'Presentación de prueba para comparar precios.' );
	$id = $fixture->save();
	$image = wp_insert_attachment( array( 'post_title' => 'QA', 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ), false, $id );
	add_filter( 'image_downsize', static function ( $value, $attachment ) use ( $image ) {
		return $image === $attachment ? array( 'https://example.invalid/item.png', 1200, 1200, true ) : $value;
	}, 10, 2 );
	$fixture->set_image_id( $image );
	$small = bsc_product_variant_matrix_key( 'Rosa', '10 ml' );
	$large = bsc_product_variant_matrix_key( 'Rosa', '30 ml' );
	$rows = array(
		array( 'size_name' => '10 ml', 'color_name' => 'Rosa', 'regular_price' => '80000', 'sale_price' => '59000', 'stock_bodega' => 2 ),
		array( 'size_name' => '30 ml', 'color_name' => 'Rosa', 'regular_price' => '99000', 'stock_tienda' => 1 ),
		array( 'size_name' => '50 ml', 'color_name' => 'Rosa', 'regular_price' => '7000' ),
		array( 'size_name' => '90 ml', 'color_name' => 'Rosa', 'regular_price' => '9000', 'stock_bodega' => 1, 'enabled' => false ),
	);
	$fixture->update_meta_data( '_bsc_variant_matrix', $rows );
	$fixture->update_meta_data( '_bsc_gtin', '5012345678900' );
	$fixture->update_meta_data( '_bsc_shopping_codes', array( $small => array( 'gtin' => '4006381333931', 'mpn' => 'DEMO10' ) ) );
	$fixture->save();
	$choices = bsc_shopping_choices( $fixture );
	shopping_check( array( $small, $large ) === array_keys( $choices ), 'Only enabled and available combinations' );
	$report = iterator_to_array( bsc_shopping_report_rows( $fixture ), false );
	shopping_check( array( 'supplied', 'pending' ) === array_column( $report, 'status' ) && array_values( array_column( $choices, 'url' ) ) === array_column( $report, 'url' ), 'Private review shows both code states and links' );
	wp_set_current_user( 0 );
	ob_start();
	bsc_shopping_report();
	shopping_check( '' === ob_get_clean(), 'Shopping report restricted to shop managers' );
	$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
	wp_set_current_user( (int) $admins[0] );
	$_GET['bsc_q'] = (string) $id;
	ob_start();
	bsc_shopping_report();
	$html = ob_get_clean();
	shopping_check( str_contains( $html, 'DEMO10' ) && str_contains( $html, 'Revisar envase' ) && str_contains( $html, 'Editar producto' ), 'Management preview with editable product and pending option' );
	wp_set_current_user( 0 );
	$schema = bsc_shopping_schema( $fixture, bsc_seo_get_product_schema( $fixture ) );
	shopping_check( 'ProductGroup' === $schema['@type'] && 2 === count( $schema['hasVariant'] ) && array( 'https://schema.org/size' ) === $schema['variesBy'], 'Grouped offers vary by size' );
	shopping_check( ! isset( $schema['gtin'] ) && '4006381333931' === $schema['hasVariant'][0]['gtin'] && ! isset( $schema['hasVariant'][1]['gtin'] ), 'No parent or sibling code leakage' );
	foreach ( $schema["hasVariant"] as $v ) {
		$o = $v["offers"];
		shopping_check( "OfferShippingDetails" === $o["shippingDetails"]["@type"] && "CO" === $o["shippingDetails"]["shippingDestination"]["addressCountry"] && "COP" === $o["shippingDetails"]["shippingRate"]["currency"] && ( $o["shippingDetails"]["shippingRate"]["value"] ?? $o["shippingDetails"]["shippingRate"]["maxValue"] ) === ( (float) $o["price"] >= 300000 ? 0 : bsc_get_san_andres_shipping_price() ), "Each variant offer carries shippingDetails priced for that variant" );
		shopping_check( 1 === $o["shippingDetails"]["deliveryTime"]["transitTime"]["minValue"] && 8 === $o["shippingDetails"]["deliveryTime"]["transitTime"]["maxValue"] && "DAY" === $o["shippingDetails"]["deliveryTime"]["handlingTime"]["unitCode"], "Variant delivery time in days" );
		shopping_check( "MerchantReturnPolicy" === $o["hasMerchantReturnPolicy"]["@type"] && 5 === $o["hasMerchantReturnPolicy"]["merchantReturnDays"] && "https://schema.org/MerchantReturnFiniteReturnWindow" === $o["hasMerchantReturnPolicy"]["returnPolicyCategory"] && "https://schema.org/ReturnShippingFees" === $o["hasMerchantReturnPolicy"]["returnFees"], "Variant offer carries the published return policy" );
	}
	ob_start();
	$written = bsc_merchant_center_write_item( $fixture );
	$fragment = ob_get_clean();
	$xml = simplexml_load_string( '<rss xmlns:g="http://base.google.com/ns/1.0">' . $fragment . '</rss>' );
	shopping_check( $written && 2 === count( $xml->item ), 'Valid XML with one listing per buyable option' );
	$index = 0;
	foreach ( $xml->item as $item ) {
		$g = $item->children( 'http://base.google.com/ns/1.0' );
		$child = $schema['hasVariant'][ $index++ ];
		parse_str( wp_parse_url( (string) $g->link, PHP_URL_QUERY ), $_GET );
		$choice = bsc_shopping_selected( $fixture );
		shopping_check( $choice && $choice['id'] === (string) $g->id && $choice['url'] === $child['offers']['url'] && $schema['productGroupID'] === (string) $g->item_group_id, 'Same option on landing page, in XML and schema' );
		shopping_check( $choice['size'] === (string) $g->size && 'Rosa' === (string) $g->color, 'Color and size exported' );
		shopping_check( (float) $child['offers']['price'] === $choice['price'] && $choice['price'] === (float) (string) ( $g->sale_price ?? $g->price ), 'Effective price matches' );
		if ( $small === $choice['key'] ) {
			shopping_check( '80000.00 COP' === (string) $g->price && '59000.00 COP' === (string) $g->sale_price && 'DEMO10' === (string) $g->mpn, 'Sale and manufacturer data' );
		} else {
			shopping_check( ! isset( $g->identifier_exists ) && ! isset( $g->gtin ) && ! isset( $g->sale_price ), 'Unknown codes stay pending without a false sale' );
		}
	}
	$_GET['bsc_option'] = $large;
	$GLOBALS['wp_query'] = new WP_Query( array( 'post_type' => 'product', 'p' => $id ) );
	$GLOBALS['wp_query']->the_post();
	ob_start();
	bsc_ga4_output_page_events();
	$event = json_decode( strip_tags( ob_get_clean() ), true );
	shopping_check( 'view_item' === ( $event['event'] ?? '' ) && $large === $event['ecommerce']['items'][0]['item_variant'] && 99000 === $event['ecommerce']['value'], 'GA4 uses the selected variant and not the cheapest price' );
	ob_start();
	( static function () {
		require dirname( __DIR__ ) . '/woocommerce/single-product.php';
	} )();
	$rendered = ob_get_clean();
	shopping_check( str_contains( $rendered, 'data-bsc-selected-variant-key value="' . $large . '"' ) && str_contains( $rendered, 'data-bsc-selected-size-name value="30 ml"' ), 'Rendered product selects the advertised size and key' );
	shopping_check( preg_match( '/data-bsc-size-option\s+data-name="30 ml"[^>]+aria-pressed="true"/', $rendered ), 'Advertised button selected before JavaScript runs' );
	$sold_out->set_name( 'QA sin inventario' );
	$sold_out->set_status( 'publish' );
	$sold_out->set_regular_price( '75000' );
	$sold_out->set_image_id( $image );
	$sold_out->set_short_description( 'Producto de prueba sin variantes.' );
	$sold_out->set_stock_status( 'outofstock' );
	$sold_out->save();
	shopping_check( ! bsc_product_alternatives( $sold_out ), 'No recommendations invented without review' );
	$sold_out->update_meta_data( '_bsc_alternatives', array( $id, $id, $sold_out->get_id() ) );
	$sold_out->save();
	$related = bsc_product_alternatives( $sold_out );
	shopping_check( 1 === count( $related ) && $related[0]->get_id() === $id, 'Only a reviewed, distinct product is recommended' );
	ob_start();
	get_template_part( 'components/products/sold-out-help', null, array( 'product' => $sold_out ) );
	$help = ob_get_clean();
	shopping_check( str_contains( $help, 'data-bsc-alternative=' ) && str_contains( $help, 'sold_out_alternatives' ) && ! str_contains( $help, 'add-to-cart=' ), 'Alternatives link to a product page without changing the cart' );
	require_once dirname( __DIR__ ) . '/components/products/card.php';
	$card = new BSC_Products_Card();
	$card->setProduct( $sold_out );
	ob_start();
	$card->render_button();
	$card_html = ob_get_clean();
	shopping_check( str_contains( $card_html, 'bsc__card-alternatives' ) && str_contains( $card_html, '#bsc-sold-out-title' ) && str_contains( $card_html, 'disabled' ) && ! str_contains( $card_html, 'data-product_id' ), 'Sold-out card links to alternatives without add-to-cart' );
	$_GET['bsc_option'] = array( $small );
	shopping_check( null === bsc_shopping_selected( $fixture ), 'Malformed links ignored' );
	// Keep the same link through a price change, then withdraw only the sold-out option.
	$_GET['bsc_option'] = $large;
	$key = bsc_merchant_center_feed_cache_key();
	$rows[1]['regular_price'] = '104900';
	update_post_meta( $id, '_bsc_variant_matrix', $rows );
	$updated = bsc_shopping_selected( $fixture );
	$changed = bsc_shopping_schema( $fixture, bsc_seo_get_product_schema( $fixture ) );
	ob_start();
	bsc_merchant_center_write_item( $fixture );
	$repriced = simplexml_load_string( '<rss xmlns:g="http://base.google.com/ns/1.0">' . ob_get_clean() . '</rss>' );
	$offer = $repriced->item[1]->children( 'http://base.google.com/ns/1.0' );
	shopping_check( $key !== bsc_merchant_center_feed_cache_key() && $choices[ $large ]['url'] === $updated['url'] && 104900.0 === $updated['price'], 'A new price invalidates the feed without breaking the advertised option link' );
	shopping_check( $updated['url'] === (string) $offer->link && 104900.0 === (float) (string) $offer->price && 104900 === (int) $changed['hasVariant'][1]['offers']['price'], 'Updated landing, feed and structured data agree on the same presentation' );
	$key = bsc_merchant_center_feed_cache_key();
	$rows[1]['stock_tienda'] = 0;
	update_post_meta( $id, '_bsc_variant_matrix', $rows );
	shopping_check( $key !== bsc_merchant_center_feed_cache_key() && null === bsc_shopping_selected( $fixture ), 'Stock correction invalidates the feed and old links' );
	ob_start();
	bsc_merchant_center_write_item( $fixture );
	$remaining = simplexml_load_string( '<rss xmlns:g="http://base.google.com/ns/1.0">' . ob_get_clean() . '</rss>' );
	shopping_check( 1 === count( $remaining->item ) && $choices[ $small ]['url'] === (string) $remaining->item[0]->link, 'Only the other stocked presentation remains in the regenerated XML' );
	$single = bsc_shopping_schema( $fixture, bsc_seo_get_product_schema( $fixture ) );
	shopping_check( 'Product' === $single['@type'] && 59000 === (int) $single['offers']['price'], 'A single choice gets a single offer' );
	$rows[0]['stock_bodega'] = 0;
	update_post_meta( $id, '_bsc_variant_matrix', $rows );
	shopping_check( 'no_selectable_option' === bsc_merchant_center_exclusion_reason( $fixture ), 'No selectable stock is reported and excluded' );
	$empty = bsc_shopping_schema( $fixture, bsc_seo_get_product_schema( $fixture ) );
	shopping_check( 'https://schema.org/OutOfStock' === $empty['offers']['availability'], 'Parent stock cannot mask unavailable presentations' );
	shopping_check( ! bsc_product_alternatives( $sold_out ), 'Reviewed recommendation disappears when its last option sells out' );
	$card = new BSC_Products_Card();
	$card->setProduct( $sold_out );
	ob_start();
	$card->render_button();
	shopping_check( ! str_contains( ob_get_clean(), 'bsc__card-alternatives' ), 'Sold-out card without available substitute shows no link' );
	// VEN-02: use only this disposable product. Exercise the same queries before and after restocking.
	$args = array( 'post_type' => 'product', 'post_status' => 'publish', 'post__in' => array( $id ), 'fields' => 'ids' );
	$catalog = apply_filters( 'woocommerce_shortcode_products_query', $args, array(), 'products' );
	$sitemap = apply_filters( 'wp_sitemaps_posts_query_args', $args, 'product' );
	require_once dirname( __DIR__ ) . '/components/products/slider.php';
	$slider = new BSC_Products_Sliders();
	$slider->setSlug( 'ultimos_lanzamientos' );
	$slider->setMax( 1 );
	$slider->setSkus( array( (string) $id ) );
	foreach ( array( false, true ) as $available ) {
		$rows[1]['stock_tienda'] = (int) $available;
		update_post_meta( $id, '_bsc_variant_matrix', $rows );
		$fixture->set_stock_status( $available ? 'instock' : 'outofstock' );
		$fixture->save();
		$expected = $available ? array( $id ) : array();
		$state    = $available ? 'restocked' : 'sold out';
		shopping_check( $expected === get_posts( $catalog ), "Shortcode catalog when $state" );
		shopping_check( array( $id ) === get_posts( $sitemap ), "Public product stays in sitemap when $state" );
		shopping_check( $expected === bsc_search_filter_eligible_product_ids( array( $id ) ), "Search suggestions when $state" );
		shopping_check( $expected === bsc_catalog_filter_sellable_ids( array( $id ) ), "Related products when $state" );
		shopping_check( $available === (bool) bsc_product_alternatives( $sold_out ), "Reviewed alternative when $state" );
		$context = BSC_Catalog_Request_Context::from_request( array() );
		$filtered = ( new BSC_Catalog_Product_Query() )->get_query( $context, array( 'fields' => 'ids', 'posts_per_page' => -1 ) );
		shopping_check( $available === in_array( $id, $filtered->posts, true ), "Filtered catalog when $state" );
		ob_start();
		$slider->render();
		$cards = ob_get_clean();
		shopping_check( $available === str_contains( $cards, 'href="' . esc_url( get_permalink( $id ) ) . '"' ), "Home slider when $state" );
	}
	ob_start();
	bsc_merchant_center_write_item( $fixture );
	$restored = simplexml_load_string( '<rss xmlns:g="http://base.google.com/ns/1.0">' . ob_get_clean() . '</rss>' );
	shopping_check( 1 === count( $restored->item ) && $choices[ $large ]['url'] === (string) $restored->item[0]->link, 'Only restocked size returns with its original link' );
	// VEN-02: remove a sold-out SKU and restore the same identifier on replenishment.
	$plain_id = $sold_out->get_id();
	$plain_key = bsc_merchant_center_get_item_id( $sold_out );
	foreach ( array( false, true ) as $available ) {
		if ( $available ) {
			// BSC dual inventory can write the status directly, without a product save.
			$cache_key = bsc_merchant_center_feed_cache_key();
			update_post_meta( $plain_id, '_stock_status', 'instock' );
			shopping_check( $cache_key !== bsc_merchant_center_feed_cache_key(), 'Direct stock update invalidates the feed' );
			$sold_out = wc_get_product( $plain_id );
		}
		$expected = $available ? array( $plain_id ) : array();
		$state    = $available ? 'restocked' : 'sold out';
		$catalog['post__in'] = array( $plain_id );
		$sitemap['post__in'] = array( $plain_id );
		shopping_check( $expected === get_posts( $catalog ) && array( $plain_id ) === get_posts( $sitemap ), "Simple SKU in lists and sitemap when $state" );
		shopping_check( $expected === bsc_search_filter_eligible_product_ids( array( $plain_id ) ), "Simple SKU search when $state" );
		ob_start();
		$included = bsc_merchant_center_write_item( $sold_out );
		$xml = simplexml_load_string( '<rss xmlns:g="http://base.google.com/ns/1.0">' . ob_get_clean() . '</rss>' );
		$preview = iterator_to_array( bsc_shopping_report_rows( $sold_out ) );
		shopping_check( $included === $available && count( $xml->item ) === (int) $available, "Simple SKU inclusion when $state" );
		if ( ! $available ) {
			shopping_check( 'out_of_stock' === $preview[0]['reason'], 'Shopping explains why the item was excluded' );
			continue;
		}
		$item = $xml->item[0]->children( 'http://base.google.com/ns/1.0' );
		shopping_check( 'in_stock' === (string) $item->availability && (string) $item->id === $plain_key
			&& $preview[0]['id'] === $plain_key, 'Restocked SKU retains the identifier in the feed and preview' );
	}
	$sold_out->set_stock_status( 'onbackorder' );
	shopping_check( '' === bsc_merchant_center_exclusion_reason( $sold_out )
		&& 'backorder' === bsc_merchant_center_get_availability( $sold_out ), 'Backorders are distinct from unavailable items' );
	// Native WooCommerce variations are exported separately from the BSC option matrix.
	$variable->set_name( 'QA opciones WooCommerce' );
	$variable->set_status( 'publish' );
	$variable->set_image_id( $image );
	$variable->set_short_description( 'Producto de prueba con dos tamaños.' );
	$variable->save();
	foreach ( array( '50ml' => 'instock', '75ml' => 'outofstock' ) as $size => $status ) {
		$variant = new WC_Product_Variation();
		$variants[] = $variant;
		$variant->set_parent_id( $variable->get_id() );
		$variant->set_attributes( array( 'size' => $size ) );
		$variant->set_regular_price( '80000' );
		$variant->set_stock_status( $status );
		$variant->set_status( 'publish' );
		$variant->save();
	}
	$ids = array_map( 'bsc_merchant_center_get_item_id', $variants );
	foreach ( array( false, true ) as $restocked ) {
		if ( $restocked ) {
			$variants[1]->set_stock_status( 'instock' );
			$variants[1]->save();
		}
		// Reload like the feed builder. A newly saved empty parent starts out of stock.
		WC_Product_Variable::sync( $variable->get_id() );
		$variable = wc_get_product( $variable->get_id() );
		ob_start();
		foreach ( $variants as $variant ) {
			bsc_merchant_center_write_item( $variant, $variable );
		}
		$xml = simplexml_load_string( '<rss xmlns:g="http://base.google.com/ns/1.0">' . ob_get_clean() . '</rss>' );
		$seen = array();
		foreach ( $xml->item as $entry ) {
			$seen[] = (string) $entry->children( 'http://base.google.com/ns/1.0' )->id;
		}
		shopping_check( $seen === ( $restocked ? $ids : array( $ids[0] ) ), $restocked ? 'Both variations after restocking' : 'Only the stocked native variation' );
	}
	// Repeat two public discrepancies with synthetic stock. No customer or production records.
	foreach ( array(
		array( 119900, array( '110ml' => 129900 ) ),
		array( 139900, array( '55 ml' => 89900, '100 ml' => 139900 ) ),
	) as list( $parent_price, $sizes ) ) {
		$fixture->set_regular_price( (string) $parent_price );
		$fixture->set_price( (string) $parent_price );
		$fixture->save();
		$matrix = array();
		foreach ( $sizes as $label => $amount ) {
			$matrix[] = array( 'size_name' => $label, 'regular_price' => (string) $amount, 'stock_bodega' => 1 );
		}
		update_post_meta( $id, '_bsc_variant_matrix', $matrix );
		$fixture = wc_get_product( $id );
		$schema = bsc_shopping_schema( $fixture, bsc_seo_get_product_schema( $fixture ) );
		$offers = $schema['hasVariant'] ?? array( $schema );
		ob_start();
		bsc_merchant_center_write_item( $fixture );
		$xml = simplexml_load_string( '<rss xmlns:g="http://base.google.com/ns/1.0">' . ob_get_clean() . '</rss>' );
		shopping_check( count( $sizes ) === count( $xml->item ) && min( $sizes ) === (int) bsc_storefront_price_amount( $fixture ), 'Available offer determines initial price for parent ' . $parent_price );
		$seen = array();
		foreach ( $xml->item as $idx => $entry ) {
			$g = $entry->children( 'http://base.google.com/ns/1.0' );
			parse_str( wp_parse_url( (string) $g->link, PHP_URL_QUERY ), $_GET );
			$selection = bsc_shopping_selected( $fixture );
			$offer = $offers[ count( $seen ) ]['offers'];
			$seen[ (string) $g->size ] = (int) (string) $g->price;
			shopping_check( $selection && (int) $selection['price'] === (int) $offer['price'] && $offer['url'] === (string) $g->link && (int) $selection['price'] === $sizes[ $selection['size'] ], 'Schema and landing agree for ' . (string) $g->size );
		}
		shopping_check( $sizes === $seen, 'All expected sizes and only actual prices in the feed' );
	}
} finally {
	unset( $_GET['bsc_option'] );
	foreach ( $variants as $variant ) {
		if ( $variant->get_id() ) {
			$variant->delete( true );
		}
	}
	if ( $variable->get_id() ) {
		$variable->delete( true );
	}
	if ( $image ) {
		wp_delete_attachment( $image, true );
	}
	if ( $fixture->get_id() ) {
		$fixture->delete( true );
	}
	if ( $sold_out->get_id() ) {
		$sold_out->delete( true );
	}
}
