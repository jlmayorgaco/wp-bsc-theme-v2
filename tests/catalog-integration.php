<?php
/** Read-only local comparison of the WooCommerce Store API, PDP, stock, Merchant feed and option rules. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
define( 'DISABLE_WP_CRON', true );
$GLOBALS['wp_filter']['pre_wp_mail'][PHP_INT_MAX][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = array( 'function' => static fn() => new WP_Error( 'blocked', 'Local test only' ), 'accepted_args' => 0 );
$GLOBALS['wp_filter']['action_scheduler_allow_async_request_runner'][PHP_INT_MAX][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) {
	exit( 2 );
}
function bsc_check_catalog( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	echo 'PASS ' . $message . PHP_EOL;
}
function bsc_catalog_api( string $path, array $params = array() ): array {
	$request = new WP_REST_Request( 'GET', '/wc/store/v1/products' . $path );
	foreach ( $params as $param => $value ) {
		$request->set_param( $param, $value );
	}
	$response = rest_do_request( $request );
	if ( 200 !== $response->get_status() ) {
		throw new RuntimeException( 'Local product API unavailable' );
	}
	return $response->get_data();
}

$copy = '<p>Fórmula &amp; textura.</p><p>50 ml :contentReference[oaicite:1]{index=1}</p>';
$test_product = new WC_Product_Simple();
$test_product->set_short_description( $copy );
$test_product->set_description( $copy );
apply_filters( 'woocommerce_product_import_pre_insert_product_object', $test_product, array( 'short_description' => $copy ) );
bsc_check_catalog( '<p>Fórmula &amp; textura.</p><p>50 ml</p>' === $test_product->get_short_description( 'edit' ), 'Import cleans the specified source while keeping HTML' );
bsc_check_catalog( $copy === $test_product->get_description( 'edit' ), 'An omitted import field is untouched' );
bsc_check_catalog( 'Fórmula & textura. 50 ml' === bsc_merchant_center_get_description( $test_product ), 'Feed text keeps paragraph boundaries' );
bsc_check_catalog( 'MARY&amp;MAY' === bsc_merchant_center_xml( 'MARY&amp;MAY' ) && 'ROM&amp;ND' === bsc_merchant_center_xml( 'ROM&ND' ), 'An ampersand is encoded exactly once' );
bsc_check_catalog( 'A &lt; B' === bsc_merchant_center_xml( 'A &lt; B' ), 'Encoded less-than text stays XML safe' );
bsc_check_catalog( '' === bsc_merchant_center_get_brand( $test_product ), 'Store name never replaces an unknown brand' );
$test_product->update_meta_data( '_bsc_mpn', 'KEEP-ME' );
$original_post = $_POST;
$_POST = array( '_bsc_seo_description' => 'Piel suave. :contentReference[oaicite:0]{index=0}' );
bsc_seo_save_product_fields( $test_product );
$_POST = $original_post;
bsc_check_catalog( 'KEEP-ME' === $test_product->get_meta( '_bsc_mpn' ) && 'Piel suave.' === $test_product->get_meta( '_bsc_seo_description' ), 'Partial SEO edits preserve unrelated identifiers and clean copy' );
$variation = new WC_Product_Variation();
$variation->set_id( 999999991 );
$variation->set_parent_data( array( 'sku' => 'PARENT' ) );
$variation->set_description( $copy );
bsc_check_catalog( 'BSC-999999991' === bsc_merchant_center_get_item_id( $variation ) && 'PARENT' === $variation->get_sku(), 'An inherited SKU does not collapse multiple variations into a single ID' );
bsc_check_catalog( ! str_contains( $variation->get_description(), 'oaicite' ), 'Variation output is cleaned' );
$variation->set_id( 0 );
$variation->set_sku( 'SKU 02' );
bsc_check_catalog( 'SKU-02' === bsc_merchant_center_get_item_id( $variation ), 'An explicit variation SKU is preserved' );

$xml = bsc_merchant_center_build_feed_xml();
$doc = simplexml_load_string( $xml, 'SimpleXMLElement', LIBXML_NONET );
bsc_check_catalog( $doc instanceof SimpleXMLElement && str_starts_with( $xml, '<?xml' ), 'Strict Merchant XML without leading output' );
bsc_check_catalog( ! preg_match( '/oaicite|contentReference|&amp;amp;/i', $xml ), 'No leaked citations or double-encoded ampersands in the XML' );
$feed = array();
$groups = array();
foreach ( $doc->channel->item as $entry ) {
	$g = $entry->children( 'http://base.google.com/ns/1.0' );
	$id = (string) $g->id;
	if ( ! in_array( (string) $g->availability, array( 'in_stock', 'backorder' ), true ) ) {
		throw new RuntimeException( 'Only available or orderable products belong in Shopping' );
	}
	if ( '' === $id || isset( $feed[ $id ] ) || ! trim( (string) $g->description ) || ! trim( (string) $g->image_link ) ) {
		throw new RuntimeException( 'Missing or duplicated required Merchant attributes' );
	}
	$feed[ $id ] = array(
		'price' => (float) (string) ( isset( $g->sale_price ) ? $g->sale_price : $g->price ),
		'stock' => (string) $g->availability,
		'brand' => (string) $g->brand,
		'link'  => (string) $g->link,
	);
	if ( '' !== (string) $g->item_group_id ) {
		$groups[ (string) $g->item_group_id ][] = $id;
	}
}
bsc_check_catalog( count( $feed ) > 0, count( $feed ) . ' unique items with descriptions and images' );
$ids = wc_get_products( array( 'limit' => -1, 'return' => 'ids', 'status' => 'publish', 'type' => 'simple' ) );
$options = array();
$different = $checked = $presentations = 0;
$excluded = array();
foreach ( array_chunk( $ids, 50 ) as $batch ) {
	_prime_post_caches( $batch );
	foreach ( $batch as $id ) {
		$product = wc_get_product( $id );
		$reason = bsc_merchant_center_exclusion_reason( $product );
		$key = bsc_merchant_center_get_item_id( $product );
		if ( $reason ) {
			$excluded[ $reason ] = ( $excluded[ $reason ] ?? 0 ) + 1;
			if ( isset( $feed[ $key ] ) || isset( $groups[ $key ] ) ) {
				throw new RuntimeException( 'Excluded product found in the feed' );
			}
			continue;
		}
		$expected = (float) bsc_storefront_price_amount( $product );
		$choices  = bsc_shopping_choices( $product );
		if ( $choices ) {
			// A configurable product has one public offer per choice, never a bare parent.
			$members = $groups[ $key ] ?? array();
			if ( isset( $feed[ $key ] ) || count( $members ) !== count( $choices )
				|| abs( min( array_column( $choices, 'price' ) ) - $expected ) > 0.005 ) {
				throw new RuntimeException( 'Unexpected presentation group for ' . $id );
			}
			foreach ( $choices as $choice ) {
				$offer = $feed[ $choice['id'] ] ?? null;
				if ( ! $offer || ! in_array( $choice['id'], $members, true )
					|| abs( $offer['price'] - $choice['price'] ) > 0.005 || $offer['link'] !== $choice['url']
					|| bsc_merchant_center_get_availability( $product ) !== $offer['stock'] || $offer['brand'] !== bsc_seo_get_product_brand( $product ) ) {
					throw new RuntimeException( 'Presentation mismatch for ' . $id );
				}
				++$presentations;
			}
		} elseif ( ! isset( $feed[ $key ] ) || isset( $groups[ $key ] ) || abs( $feed[ $key ]['price'] - $expected ) > 0.005
			|| ( 'out_of_stock' !== $feed[ $key ]['stock'] ) !== $product->is_in_stock()
			|| $feed[ $key ]['brand'] !== bsc_seo_get_product_brand( $product ) ) {
			throw new RuntimeException( 'Public offer mismatch for ' . $id );
		}
		++$checked;
		if ( bsc_product_has_public_variant_options( $id ) ) {
			$options[ $id ] = $expected;
			$different += (int) ( abs( $expected - (float) wc_get_price_to_display( $product ) ) > 0.005 );
		}
	}
}
bsc_check_catalog( $checked > 0, $checked . ' simple products match the feed on price, availability and brand' );
bsc_check_catalog( $presentations > 0, $presentations . ' presentation links and prices match their groups' );
bsc_check_catalog( $checked + array_sum( $excluded ) === count( $ids ), 'Exclusions by reason ' . wp_json_encode( $excluded ) );
bsc_check_catalog( ! empty( $options ), 'Local fixtures include products with tone or size choices' );
$count = 0;
foreach ( array_chunk( array_keys( $options ), 50 ) as $batch ) {
	$rows = bsc_catalog_api( '', array( 'include' => $batch, 'per_page' => 50 ) );
	foreach ( $rows as $item ) {
		$id = (int) $item['id'];
		$amount = (float) $item['prices']->price / 10 ** $item['prices']->currency_minor_unit;
		if ( ! isset( $options[ $id ] ) || abs( $amount - $options[ $id ] ) > 0.005 || ! $item['has_options']
			|| $item['add_to_cart']->url !== $item['permalink'] || empty( $item['images'][0]->alt ) ) {
			throw new RuntimeException( 'Store API choice mismatch for ' . $id );
		}
		++$count;
	}
}
bsc_check_catalog( $count === count( $options ), "$count configurable Store API offers match the PDP, including $different different parent prices" );
$id = array_key_first( $options );
$detail = bsc_catalog_api( '/' . $id );
bsc_check_catalog( $detail['has_options'] && $detail['add_to_cart']->url === get_permalink( $id ), 'A single product links to the choice instead of adding a bare parent' );
$by_slug = bsc_catalog_api( '/' . wc_get_product( $id )->get_slug() );
bsc_check_catalog( $by_slug['has_options'] && $by_slug['prices']->price === $detail['prices']->price, 'The public slug and product ID resolve to the same option price' );
$choice = bsc_get_product_variant_matrix_public_data( $id )[0];
$line = array( 'bsc_product_variant_key' => $choice['key'], 'bsc_product_variant_price' => $choice['price'] );
bsc_check_catalog( '' === bsc_cart_option_error( $id, $line, 1 ), 'A current option is valid' );
bsc_check_catalog( '' !== bsc_cart_option_error( $id, array(), 1 ), 'The parent alone cannot bypass choice validation' );
bsc_check_catalog( '' !== bsc_cart_option_error( $id, $line, $choice['stock_total'] + 1 ), 'The whole option quantity must be available' );
$line['bsc_product_variant_price'] = (string) ( 1 + (float) $choice['price'] );
bsc_check_catalog( '' !== bsc_cart_option_error( $id, $line, 1 ), 'A stale price requires confirmation before payment' );
$line['bsc_product_variant_key'] = 'removed-choice';
$line['product_id'] = $id;
bsc_check_catalog( '' !== bsc_cart_option_error( $id, $line, 1 ) && 0 === bsc_cart_item_stock_total( $line ), 'A removed option cannot inherit its parent stock' );
$foreign = new WP_REST_Response( array( 'id' => $id, 'type' => 'simple', 'has_options' => false ) );
$request = new WP_REST_Request( 'GET', '/wc/v3/products/' . $id );
bsc_check_catalog( ! bsc_store_api_product_response( $foreign, null, $request )->get_data()['has_options'], 'The authenticated product API is untouched' );
