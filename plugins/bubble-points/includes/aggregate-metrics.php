<?php
/**
 * RET-04: cifras agregadas de Bubble Points. Solo lectura, sin nombres, correos ni IDs de cliente.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'bsc_bp_summarize_ledger' ) ) {
	/**
	 * Resume filas `{user_id, reason, points, entries}` (una por cliente y motivo) del periodo.
	 * Con menos clientes que `$min_cohort` no publica cifras, para no señalar a una persona.
	 *
	 * @return array<string,int|float|bool|null>
	 */
	function bsc_bp_summarize_ledger( array $rows, int $min_cohort = 5 ): array {
		$sums      = array( 'order_complete' => 0, 'order_refund' => 0, 'order_reconcile' => 0, 'redeem' => 0 );
		$other     = 0;
		$customers = array();
		$redeemers = array();
		$redeems   = 0;
		foreach ( $rows as $row ) {
			$user   = (int) ( $row->user_id ?? 0 );
			$reason = (string) ( $row->reason ?? '' );
			$points = (int) ( $row->points ?? 0 );
			$customers[ $user ] = true;
			if ( isset( $sums[ $reason ] ) ) {
				$sums[ $reason ] += $points;
			} else {
				$other += $points;
			}
			if ( 'redeem' === $reason ) {
				$redeemers[ $user ] = true;
				$redeems           += (int) ( $row->entries ?? 0 );
			}
		}
		$publish = count( $customers ) >= max( 1, $min_cohort );
		$issued  = $sums['order_complete'];
		// Devoluciones y anulaciones llegan como movimientos negativos.
		$reversed = -( $sums['order_refund'] + $sums['order_reconcile'] );
		$redeemed = -$sums['redeem'];
		$net      = $issued - $reversed;
		$figures  = array(
			'customers'       => count( $customers ),
			'issued'          => $issued,
			'reversed'        => $reversed,
			'redeemed'        => $redeemed,
			'other'           => $other,
			'redemptions'     => $redeems,
			'redeemers'       => count( $redeemers ),
			'redemption_rate' => $net > 0 ? round( 100 * $redeemed / $net, 1 ) : null,
		);
		if ( ! $publish ) {
			$figures = array_fill_keys( array_keys( $figures ), null );
		} elseif ( count( $redeemers ) < max( 1, $min_cohort ) ) {
			$figures['redeemed'] = $figures['redemptions'] = $figures['redeemers'] = $figures['redemption_rate'] = null;
		}
		return array( 'published' => $publish ) + $figures;
	}
}

if ( ! function_exists( 'bsc_bp_aggregate_metrics' ) ) {
	/** Periodo `Y-m-d` a `Y-m-d`, ambos incluidos, en la hora local con que se escribió el libro. */
	function bsc_bp_aggregate_metrics( string $from, string $to, int $min_cohort = 5 ): array {
		global $wpdb;
		$table = bsc_bp_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- Internal table; dates are prepared.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT user_id, reason, SUM(delta) AS points, COUNT(*) AS entries FROM {$table} WHERE created_at >= %s AND created_at <= %s GROUP BY user_id, reason", $from . ' 00:00:00', $to . ' 23:59:59' ) );
		return bsc_bp_summarize_ledger( (array) $rows, $min_cohort );
	}
}

if ( ! function_exists( 'bsc_bp_render_aggregate_metrics' ) ) {
	function bsc_bp_render_aggregate_metrics(): void {
		$to      = current_time( 'Y-m-d' );
		$from    = gmdate( 'Y-m-d', strtotime( $to . ' -89 days' ) );
		$metrics = bsc_bp_aggregate_metrics( $from, $to );
		echo '<h3>Últimos 90 días, sin datos de clientes</h3>';
		if ( ! $metrics['published'] ) {
			echo '<p>Todavía no hay suficientes clientes con movimientos para publicar cifras.</p>';
			return;
		}
		$labels = array(
			'customers'       => 'Clientes con movimientos',
			'issued'          => 'Puntos abonados por compras',
			'reversed'        => 'Puntos retirados por devoluciones o anulaciones',
			'redeemed'        => 'Puntos canjeados',
			'redemptions'     => 'Canjes',
			'redeemers'       => 'Clientes que canjearon',
			'redemption_rate' => 'Canje sobre puntos netos (%)',
			'other'           => 'Otros ajustes',
		);
		echo '<table class="widefat striped"><tbody>';
		foreach ( $labels as $key => $label ) {
			printf( '<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html( $label ), esc_html( null === $metrics[ $key ] ? 'Sin cifra (muestra pequeña o sin base)' : (string) $metrics[ $key ] ) );
		}
		echo '</tbody></table>';
	}
}
