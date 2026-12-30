<?php
/** Goal settings and reconciled CSV. Administrators with finance access only. */
defined( 'ABSPATH' ) || exit;

/** Summary from the latest snapshot, or a reason why details and projections are blocked. */
function bsc_business_goal_state( array $report ): array {
	if ( ! bsc_business_can_manage_finance() ) {
		return array( 'blocked' => 'permission' );
	}
	bsc_business_load();
	$f = bsc_business_finance( $report );
	$config = BSC_Business_Goal::config( get_option( BSC_Business_Goal::OPTION, array() ) );
	$today = current_datetime()->setTime( 0, 0 );
	$period = BSC_Business_Goal::period( $today, $config['kind'] );
	if ( ! $f ) {
		return array( 'blocked' => 'cutoff', 'config' => $config, 'period' => $period );
	}
	// Details need a cutoff of yesterday, the current ledger revision and the same timezone.
	$complete = ( $report['current']['to'] ?? '' ) === $today->modify( '-1 day' )->format( 'Y-m-d' )
		&& ( $report['timezone'] ?? '' ) === wp_timezone_string() && ( $f['revision'] ?? null ) === BSC_Business_Ledger::revision();
	if ( ! $complete ) {
		return array( 'blocked' => 'cutoff', 'config' => $config, 'period' => $period );
	}
	$summary = BSC_Business_Goal::summarize( $f['orders'], $period, $config['amount'], true );
	return array( 'blocked' => null, 'config' => $config, 'summary' => $summary, 'cutoff' => $report['current']['to'] );
}

function bsc_business_goal_save(): void {
	if ( ! bsc_business_can_manage_finance() ) {
		wp_die( 'Sin acceso a la meta.', '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'bsc_business_goal' );
	bsc_business_load();
	$args = array( 'page' => 'bsc-reports', 'tab' => 'negocio', 'goal' => 'saved' );
	$config = BSC_Business_Goal::sanitize(
		sanitize_key( wp_unslash( $_POST['kind'] ?? '' ) ),
		sanitize_text_field( wp_unslash( $_POST['amount'] ?? '' ) )
	);
	if ( ! $config ) {
		$args['goal'] = 'invalid';
	} else {
		update_option( BSC_Business_Goal::OPTION, $config, false );
		$owners = array();
		foreach ( array_keys( BSC_Business_Goal::ACTIONS ) as $key ) {
			$owners[ $key ] = sanitize_text_field( wp_unslash( $_POST['owners'][ $key ] ?? '' ) );
		}
		update_option( BSC_Business_Goal::OWNERS, BSC_Business_Goal::owners( $owners ), false );
	}
	wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) . '#bsc-goal' );
	exit;
}
add_action( 'admin_post_bsc_business_goal_save', 'bsc_business_goal_save' );

function bsc_business_goal_download(): void {
	if ( ! bsc_business_can_manage_finance() ) {
		wp_die( 'Sin acceso a la meta.', '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'bsc_business_goal_csv' );
	$state = bsc_business_goal_state( get_option( BSC_BUSINESS_CACHE, array() ) );
	if ( $state['blocked'] ) {
		wp_die( 'El corte está incompleto. Actualiza el informe antes de exportar.', '', array( 'response' => 409 ) );
	}
	nocache_headers();
	header( 'X-Content-Type-Options: nosniff' );
	header( 'Content-Type: text/csv; charset=UTF-8' );
	header( 'Content-Disposition: attachment; filename="bsc-meta-' . sanitize_file_name( $state['cutoff'] ) . '.csv"' );
	$out = fopen( 'php://output', 'w' );
	fwrite( $out, "\xEF\xBB\xBF" );
	foreach ( BSC_Business_Goal::csv( $state['summary'] ) as $row ) {
		fputcsv( $out, bsc_csv_safe_row( $row ), ';', '"', '' );
	}
	fclose( $out );
	exit;
}
add_action( 'admin_post_bsc_business_goal_csv', 'bsc_business_goal_download' );
