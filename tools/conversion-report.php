<?php
/**
 * Informe agregado de recuperación, checkout y fichas. Solo lectura y sin datos de clientes.
 *
 * Uso: wp eval-file tools/conversion-report.php [desde] [hasta]  (fechas Y-m-d; por defecto 30 días)
 *
 * @package BSC2
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

$bsc_to      = isset( $args[1] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $args[1] ) ? $args[1] : current_time( 'Y-m-d' );
$bsc_from    = isset( $args[0] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $args[0] ) ? $args[0] : gmdate( 'Y-m-d', strtotime( $bsc_to . ' -29 days' ) );
$bsc_metrics = bsc_metrics_get_store();

WP_CLI::line(
	(string) wp_json_encode(
		array(
			'from'          => $bsc_from,
			'to'            => $bsc_to,
			'cart_control'  => bsc_abandoned_cart_experiment_report(),
			'checkout'      => bsc_checkout_measurement_report( $bsc_metrics['days'], $bsc_from, $bsc_to ),
			'product_pages' => bsc_product_page_baseline( $bsc_metrics['product_days'], $bsc_from, $bsc_to ),
			'bubble_points' => bsc_bp_aggregate_metrics( $bsc_from, $bsc_to ),
		),
		JSON_PRETTY_PRINT
	)
);
