<?php
/**
 * Private, read-only WP-CLI inspection. Never creates a claim, URL or message.
 *
 * Run via `wp eval-file tools/recovery-order-check.php <order-id>` only in a
 * local/staging WordPress environment with a read-only total resolver filter.
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! function_exists( 'wp_get_environment_type' )
	|| ! in_array( wp_get_environment_type(), array( 'local', 'staging' ), true ) ) {
	fwrite( STDERR, "This inspector only runs in local or staging WP-CLI.\n" );
	exit( 2 );
}

require_once dirname( __DIR__ ) . '/inc/recovery-order-claim.php';

$order_id = isset( $args[0] ) && is_string( $args[0] ) && ctype_digit( $args[0] ) ? (int) $args[0] : 0;
if ( $order_id < 1 || ! function_exists( 'wc_get_order' ) ) {
	fwrite( STDERR, "Provide one order ID and make WooCommerce available.\n" );
	exit( 2 );
}

$order = wc_get_order( $order_id );
if ( ! $order instanceof WC_Order ) {
	echo "{\"eligible\":false,\"reason\":\"invalid_order\"}\n";
	exit( 0 );
}
$resolver = static function ( WC_Order $current, array $lines ): array {
	$default = array( 'shipping_valid' => false, 'currency' => '', 'total_minor' => -1 );
	if ( ! has_filter( 'bsc_order_recovery_readonly_totals' ) ) {
		return $default;
	}
	try {
		$result = apply_filters( 'bsc_order_recovery_readonly_totals', $default, $current, $lines );
		return is_array( $result ) ? $result : $default;
	} catch ( Throwable ) {
		return $default;
	}
};
$result = bsc_order_recovery_inspect( $order, $resolver );
echo json_encode( $result, JSON_UNESCAPED_SLASHES ) . PHP_EOL;
