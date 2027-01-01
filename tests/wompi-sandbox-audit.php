<?php
/**
 * Read-only comparison of existing local test orders with Wompi Sandbox.
 * Run with wp --skip-themes eval-file /path/to/tests/wompi-sandbox-audit.php.
 * Never create payments or use the browser redirect as payment evidence.
 */
if ( 'cli' !== PHP_SAPI || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}
if ( 'local' !== wp_get_environment_type() || 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST )
	|| ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST )
	|| ! class_exists( 'Wompi_Portal_Pagos_Main' ) || 'yes' !== Wompi_Portal_Pagos_Main::get_setting( 'testmode' )
	|| ! str_starts_with( (string) Wompi_Portal_Pagos_Main::get_setting( 'test_private_key' ), 'prv_test_' )
	|| function_exists( 'bsc_wompi_snapshot' ) ) {
	WP_CLI::error( 'Se requiere bsc.local, Sandbox y --skip-themes.' );
}
require_once dirname( __DIR__ ) . '/inc/payments/wompi-compat.php';
require_once dirname( __DIR__ ) . '/inc/payments/wompi-security.php';
require_once dirname( __DIR__ ) . '/inc/payments/wompi-checks.php';

add_filter( 'pre_http_request', static function ( $pre, $args, $url ) {
	if ( 'GET' !== $args['method'] || ! preg_match( '#^https://sandbox\.wompi\.co/v1/transactions(?:\?reference=\d+|/[a-zA-Z0-9_-]{1,200})$#D', $url ) ) {
		return new WP_Error( 'blocked' );
	}
	return $pre;
}, PHP_INT_MAX, 3 );

$orders = wc_get_orders( array(
	'type'           => 'shop_order',
	'payment_method' => 'wompi',
	'limit'          => 21,
	'meta_query'     => array(
		'relation' => 'OR',
		array( 'key' => '_bsc_local_payment_qa', 'value' => '1' ),
		array( 'key' => '_bsc_wompi_approved_environment', 'value' => 'test' ),
	),
) );
if ( ! $orders || count( $orders ) > 20 ) {
	WP_CLI::error( 'Se requieren entre 1 y 20 pedidos de ensayo.' );
}
$counts = array_fill_keys( array( 'matched_paid', 'matched_failed', 'no_match_by_reference', 'review', 'local_refunds' ), 0 );
foreach ( $orders as $order ) {
	$environment = $order->get_meta( '_bsc_wompi_approved_environment' );
	if ( 'test' !== $environment && ( '' !== $environment || '1' !== $order->get_meta( '_bsc_local_payment_qa' ) ) ) {
		WP_CLI::error( 'Pedido ajeno al ensayo.' );
	}
	$counts['local_refunds'] += count( $order->get_refunds() );
	$snapshot = bsc_wompi_snapshot( $order );
	if ( 'empty' === $snapshot['state'] ) {
		++$counts['no_match_by_reference'];
		continue;
	}
	$agrees = ! $order->get_meta( '_bsc_payment_review_required' ) && ! $order->get_refunds();
	$approved = array();
	foreach ( $snapshot['attempts'] as $attempt ) {
		$exact = bsc_get_wompi_transaction_for_return( $attempt->id );
		if ( ! bsc_wompi_transaction_matches_order( $exact, $order, false ) || ( $exact->status ?? '' ) !== $attempt->status
			|| ! in_array( $exact->status, array( 'APPROVED', 'DECLINED', 'ERROR' ), true ) ) {
			$agrees = false;
			break;
		}
		if ( 'APPROVED' === $exact->status ) {
			$approved[] = $exact->id;
		}
	}
	$allocated = $released = 0;
	foreach ( $order->get_items() as $item ) {
		if ( $item->get_meta( '_bsc_stock_allocated_at' ) ) {
			++$allocated;
			$released += (int) (bool) $item->get_meta( '_bsc_stock_released' );
		}
	}
	if ( $agrees && 'approved' === $snapshot['state'] && 'test' === $environment && $order->is_paid()
		&& $order->get_date_paid() && array( $order->get_transaction_id() ) === $approved
		&& $approved[0] === $order->get_meta( '_bsc_wompi_approved_id' ) && $allocated && ! $released ) {
		++$counts['matched_paid'];
	} elseif ( $agrees && 'failed' === $snapshot['state'] && $order->has_status( 'failed' )
		&& ! $order->get_date_paid() && ! $order->get_meta( '_bsc_wompi_approved_id' ) && $allocated && $allocated === $released ) {
		++$counts['matched_failed'];
	} else {
		++$counts['review'];
	}
}
WP_CLI::log( wp_json_encode( $counts ) );
if ( $counts['review'] || $counts['no_match_by_reference'] || ! $counts['matched_paid'] || ! $counts['matched_failed'] ) {
	WP_CLI::error( 'Matriz incompleta o discrepancias pendientes de revisión.' );
}
