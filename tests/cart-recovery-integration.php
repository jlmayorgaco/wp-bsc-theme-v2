<?php
/** WooCommerce Local, synthetic rows in memory. No mail, account, order or persisted cart. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
define( 'DISABLE_WP_CRON', true );
$GLOBALS['wp_filter']['pre_wp_mail'][PHP_INT_MAX][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = array( 'function' => static fn() => new WP_Error( 'blocked' ), 'accepted_args' => 0 );
$GLOBALS['wp_filter']['action_scheduler_allow_async_request_runner'][PHP_INT_MAX][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) || wp_using_ext_object_cache() ) {
	exit( 2 );
}
function check_recovery_local( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	echo "PASS $label\n";
}

wp_set_current_user( 0 );
$contacts = 0;
add_filter( 'pre_wp_mail', static function () use ( &$contacts ) {
	++$contacts;
	return false;
}, PHP_INT_MAX );

$recent = array(
	'cart_hash'  => 'local-test',
	'email'      => 'do-not-send@example.invalid',
	'updated_at' => current_datetime()->modify( '-8 hours' )->format( 'Y-m-d H:i:s' ),
);
$rows = array( $recent, array_merge( $recent, array( 'updated_at' => '2000-01-01 00:00:00' ) ) );
add_filter( 'pre_option_bsc_abandoned_carts', static function () use ( &$rows ) { return $rows; } );
add_filter( 'pre_update_option_bsc_abandoned_carts', static function ( $new, $old ) use ( &$rows ) {
	$rows = $new;
	return $old;
}, 10, 2 );
add_filter( 'pre_option_bsc_abandoned_cart_enabled', '__return_true' );
check_recovery_local( '' === bsc_abandoned_cart_authorized_email( 0 ), 'No guest permission from billing data' );
check_recovery_local( false === apply_filters( 'bsc_abandoned_cart_contact_eligible', true, $recent ), 'WordPress rejects historic records without permission' );
check_recovery_local( ! bsc_abandoned_cart_has_provider(), 'Local has no connected reminder provider' );
// The Local safety plugin disables scheduled sends. Exercise only the retention helper.
bsc_abandoned_cart_update_rows( 'bsc_abandoned_cart_prune_rows' );
check_recovery_local( array( $recent ) === $rows && 0 === $contacts, 'WordPress cleanup keeps recent rows without trying delivery' );
check_recovery_local( false === bsc_abandoned_cart_restore( str_repeat( 'x', 32 ) ), 'A guest cannot open a private recovery' );

$checked = 0;
foreach ( array( 67954, 67955, 12668 ) as $id ) {
	$options = bsc_get_product_variant_matrix_public_data( $id );
	foreach ( $options as $option ) {
		if ( $option['stock_total'] < 1 || ! is_numeric( $option['price'] ) ) {
			continue;
		}
		$line = array(
			'product_id'              => $id,
			'quantity'                => 1,
			'bsc_product_variant_key' => $option['key'],
			'unit_price'              => (float) $option['price'],
		);
		$built = bsc_abandoned_cart_available_items( array( 'items' => array( $line ) ) );
		check_recovery_local( count( $built ) === 1 && $built[0]['options']['bsc_product_variant_key'] === $option['key'], "Live selection rebuilt on local product $id" );
		foreach ( array( 'quantity' => $option['stock_total'] + 1, 'unit_price' => $option['price'] + 1000, 'bsc_product_variant_key' => 'no-such-option' ) as $field => $value ) {
			$changed = array_merge( $line, array( $field => $value ) );
			check_recovery_local( ! bsc_abandoned_cart_available_items( array( 'items' => array( $changed ) ) ), "Product $id rejects invalid $field" );
		}
		++$checked;
		break;
	}
}
check_recovery_local( $checked >= 2 && 0 === $contacts, 'Multiple products validated without contact' );

// Nueva cotización con el catálogo real: una opción válida se rehace al precio de hoy y un producto inexistente se descarta.
foreach ( array( 67954, 67955, 12668 ) as $id ) {
	foreach ( bsc_get_product_variant_matrix_public_data( $id ) as $option ) {
		if ( $option['stock_total'] < 1 || ! is_numeric( $option['price'] ) ) {
			continue;
		}
		$stale = array(
			'product_id'              => $id,
			'quantity'                => 1,
			'bsc_product_variant_key' => $option['key'],
			'unit_price'              => (float) $option['price'] + 5000,
			'name'                    => 'Producto de prueba',
		);
		$gone  = array( 'product_id' => 999999999, 'quantity' => 1, 'bsc_product_variant_key' => '', 'unit_price' => 1000.0, 'name' => 'Producto retirado' );
		$over  = array_merge( $stale, array( 'quantity' => $option['stock_total'] + 5, 'unit_price' => (float) $option['price'] ) );
		$mixed = bsc_abandoned_cart_requote_items( array( 'items' => array( $stale, $gone ) ) );
		check_recovery_local( 1 === count( $mixed['lines'] ) && array( 'Producto retirado' ) === $mixed['dropped'] && array( 'Producto de prueba' ) === $mixed['repriced'], "Product $id: item missing is dropped, stale price is re-quoted" );
		$trim = bsc_abandoned_cart_requote_items( array( 'items' => array( $over ) ) );
		check_recovery_local( 1 === count( $trim['lines'] ) && $trim['lines'][0]['quantity'] <= $option['stock_total'] + 0 && 1 === count( $trim['reduced'] ), "Product $id: excess quantity is trimmed to available stock" );
		$text = implode( ' ', bsc_abandoned_cart_restore_messages( $mixed, array( 'message' => 'Te faltan $ 100 para el envío gratis.' ) ) );
		check_recovery_local( str_contains( $text, 'Producto retirado' ) && str_contains( $text, 'envío gratis' ), 'Spanish notices built' );
		break 2;
	}
}
check_recovery_local( ! bsc_abandoned_cart_channel_consent( 0, 'email' ) && ! bsc_abandoned_cart_channel_consent( 1, 'whatsapp' ) && 0 === $contacts, 'No channel consent without a provider, and nothing contacted' );
