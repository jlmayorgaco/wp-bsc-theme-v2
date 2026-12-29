<?php
/** Anonymous operational counts for the four cart endpoints. */
defined( 'ABSPATH' ) || exit;

function bsc_cart_rate_actions(): array {
	return array(
		'cart_add'        => 'Agregar a la bolsa',
		'cart_quantity'   => 'Cambiar cantidad',
		'cart_remove'     => 'Eliminar',
		'cart_quantities' => 'Consultar la bolsa',
	);
}

/**
 * At most 24 small non-autoloaded counters per site day, never grouped by IP,
 * account ID, session, product or order. Use one atomic increment so simultaneous
 * requests do not overwrite one another. These keys are read directly below.
 */
function bsc_cart_rate_record( string $scope, string $outcome, string $actor ): void {
	global $wpdb;
	if ( ! isset( bsc_cart_rate_actions()[ $scope ] )
		|| ! in_array( $outcome, array( 'passed', 'limited', 'busy' ), true )
		|| ! in_array( $actor, array( 'guest', 'account' ), true ) ) {
		return;
	}

	$key = 'bsc_cart_rate_' . wp_date( 'Ymd' ) . '_' . $scope . '_' . $actor . '_' . $outcome;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query(
		$wpdb->prepare(
			"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'no')
			ON DUPLICATE KEY UPDATE option_value = CAST(option_value AS UNSIGNED) + 1",
			$key
		)
	);
}
add_action( 'bsc_cart_rate_decision', 'bsc_cart_rate_record', 10, 3 );

/** A rolling seven calendar days, using the same timezone as the day key. */
function bsc_cart_rate_prune(): void {
	global $wpdb;
	$cutoff = current_datetime()->modify( '-6 days' )->format( 'Ymd' );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
	$names = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name < %s LIMIT 200",
			$wpdb->esc_like( 'bsc_cart_rate_' ) . '%',
			'bsc_cart_rate_' . $cutoff
		)
	);
	foreach ( $names as $name ) {
		if ( preg_match( '/^bsc_cart_rate_\d{8}_cart_(?:add|remove|quantity|quantities)_(?:guest|account)_(?:passed|limited|busy)$/D', $name ) ) {
			delete_option( $name );
		}
	}
}
add_action( 'wp_scheduled_delete', 'bsc_cart_rate_prune' );

/** The current partial day, plus the previous complete calendar day when present. */
function bsc_cart_rate_report(): array {
	global $wpdb;
	$now  = current_datetime();
	$rows = array();
	foreach ( array( $now, $now->modify( '-1 day' ) ) as $date ) {
		$prefix = 'bsc_cart_rate_' . $date->format( 'Ymd' ) . '_';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$records = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( $prefix ) . '%'
			),
			OBJECT_K
		);
		foreach ( bsc_cart_rate_actions() as $scope => $label ) {
			foreach ( array( 'guest' => 'Invitados', 'account' => 'Con cuenta' ) as $actor => $group ) {
				$base    = $prefix . $scope . '_' . $actor . '_';
				$passed  = (int) ( $records[ $base . 'passed' ]->option_value ?? 0 );
				$limited = (int) ( $records[ $base . 'limited' ]->option_value ?? 0 );
				$busy    = (int) ( $records[ $base . 'busy' ]->option_value ?? 0 );
				$total   = $passed + $limited + $busy;
				if ( $total > 0 ) {
					$rows[] = array(
						'date'    => $date->format( 'd/m/Y' ),
						'action'  => $label,
						'group'   => $group,
						'total'   => $total,
						'limited' => $limited,
						'busy'    => $busy,
						'percent' => 100 * $limited / $total,
					);
				}
			}
		}
	}

	return $rows;
}
