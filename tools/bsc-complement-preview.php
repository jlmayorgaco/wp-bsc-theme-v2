<?php
/** Private, read-only WP-CLI entry point for reviewed product-complement previews.
 *
 * Run with: Get-Content -Raw rules.json | wp --path=<site-root> eval-file tools/bsc-complement-preview.php
 * The input is a closed JSON schema on stdin; no files, products, coupons or cart lines are written.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

if ( ! function_exists( 'bsc_normalize_complement_preview_input' ) || ! function_exists( 'bsc_build_complement_preview' ) ) {
	WP_CLI::error( 'preview_helpers_unavailable' );
}

$raw = stream_get_contents( STDIN, 65537 );
if ( ! is_string( $raw ) || '' === trim( $raw ) || strlen( $raw ) > 65536 ) {
	WP_CLI::error( 'preview_input_empty_or_too_large' );
}
$input = json_decode( $raw, true, 32 );
if ( ! is_array( $input ) || JSON_ERROR_NONE !== json_last_error() ) {
	WP_CLI::error( 'preview_input_invalid_json' );
}

try {
	$request = bsc_normalize_complement_preview_input( $input );
} catch ( InvalidArgumentException $exception ) {
	WP_CLI::error( 'preview_input_rejected: ' . $exception->getMessage() );
}

foreach ( $request['source_ids'] as $source_id ) {
	$source = wc_get_product( $source_id );
	$public = $source instanceof WC_Product && function_exists( 'bsc_product_is_publicly_listable' )
		? bsc_product_is_publicly_listable( $source )
		: $source instanceof WC_Product && 'publish' === $source->get_status();
	if ( ! ( $source instanceof WC_Product ) || ! $public || ! $source->is_purchasable() || ! $source->is_in_stock() ) {
		WP_CLI::error( 'preview_source_unavailable' );
	}
	if ( function_exists( 'bsc_get_product_variant_matrix' ) && bsc_get_product_variant_matrix( $source_id, true ) && ( ! function_exists( 'bsc_product_has_public_variant_options' ) || ! bsc_product_has_public_variant_options( $source_id ) ) ) {
		WP_CLI::error( 'preview_source_has_no_available_bsc_variant' );
	}
}

$complements = bsc_build_complement_preview( $request['source_ids'], $request['rules'], $request['existing_ids'], $request['limit'] );
$combos      = bsc_build_combo_preview( $request['combos'], $request['existing_ids'], min( 10, $request['limit'] ) );
WP_CLI::line( wp_json_encode( array( 'complements' => $complements, 'combos' => $combos ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) );
