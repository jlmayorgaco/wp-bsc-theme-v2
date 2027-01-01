<?php
/**
 * BSC-15: línea base de fichas con visitas y pocas adiciones a la bolsa.
 *
 * La muestra por producto usa las métricas que ya se guardan. El corte por dispositivo es nuevo, está
 * apagado de fábrica (`bsc_product_device_baseline_enabled` = `no`), respeta el permiso de analítica y
 * solo guarda sumas diarias.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

function bsc_product_device_baseline_enabled(): bool {
	return 'yes' === get_option( 'bsc_product_device_baseline_enabled', 'no' )
		&& function_exists( 'bsc_metrics_record_counter' ) && bsc_metrics_activity_allowed() && ! bsc_metrics_is_probable_bot();
}

/** `mobile` incluye tabletas: es la detección de WordPress. */
function bsc_product_device(): string {
	return wp_is_mobile() ? 'mobile' : 'desktop';
}

function bsc_product_device_view(): void {
	if ( ! function_exists( 'is_product' ) || ! is_product() || ! bsc_product_device_baseline_enabled() ) {
		return;
	}
	$device = bsc_product_device();
	if ( bsc_metrics_should_record_once( 'device_view_' . get_the_ID(), 30 * MINUTE_IN_SECONDS ) ) {
		bsc_metrics_record_counter( 'product_view_' . $device );
	}
}
add_action( 'wp', 'bsc_product_device_view', 31 );

function bsc_product_device_add(): void {
	if ( bsc_product_device_baseline_enabled() ) {
		bsc_metrics_record_counter( 'product_add_' . bsc_product_device() );
	}
}
add_action( 'woocommerce_add_to_cart', 'bsc_product_device_add', 21, 0 );

/**
 * Fichas con muestra suficiente, ordenadas de menor a mayor adición por visita.
 *
 * @param array $product_days `product_days` del almacén de métricas.
 * @return array<int,array{product_id:int,views:int,add_to_cart:int,add_rate:float}>
 */
function bsc_product_page_baseline( array $product_days, string $from, string $to, int $min_views = 100, int $limit = 20 ): array {
	$totals = array();
	foreach ( $product_days as $date => $products ) {
		if ( (string) $date < $from || (string) $date > $to ) {
			continue;
		}
		foreach ( (array) $products as $id => $row ) {
			$totals[ $id ]['views']       = ( $totals[ $id ]['views'] ?? 0 ) + (int) ( $row['views'] ?? 0 );
			$totals[ $id ]['add_to_cart'] = ( $totals[ $id ]['add_to_cart'] ?? 0 ) + (int) ( $row['add_to_cart'] ?? 0 );
		}
	}
	$rows = array();
	foreach ( $totals as $id => $total ) {
		if ( $total['views'] < max( 1, $min_views ) ) {
			continue;
		}
		$rows[] = array(
			'product_id'  => (int) $id,
			'views'       => $total['views'],
			'add_to_cart' => $total['add_to_cart'],
			'add_rate'    => round( 100 * $total['add_to_cart'] / $total['views'], 1 ),
		);
	}
	usort( $rows, static fn( array $a, array $b ): int => array( $a['add_rate'], -$a['views'], $a['product_id'] ) <=> array( $b['add_rate'], -$b['views'], $b['product_id'] ) );
	return array_slice( $rows, 0, max( 1, $limit ) );
}
