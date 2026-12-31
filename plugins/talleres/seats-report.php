<?php
/**
 * CAP-04: seats, entry revenue, cost and contribution per workshop date.
 *
 * Read-only aggregates from the booking table, the source of truth for seats.
 * A booking's amount holds only its workshop lines (after refunds), so the rest
 * of a mixed basket never counts as workshop revenue. The goods of those orders
 * are shown apart, once per order, even when one order books several dates.
 * Costs are what the team types in the workshop editor; while they are empty the
 * contribution is not shown instead of looking like pure profit.
 */
defined( 'ABSPATH' ) || exit;

/** Kit cost per seat and fixed cost per date, in COP. Zero means not registered. */
function bsc_workshops_costs( int $id ): array {
	$data = $id > 0 ? get_post_meta( $id, '_bsc_workshop_costs', true ) : null;
	$data = is_array( $data ) ? $data : array();
	return array(
		'kit_cost'   => max( 0, (int) ( $data['kit_cost'] ?? 0 ) ),
		'fixed_cost' => max( 0, (int) ( $data['fixed_cost'] ?? 0 ) ),
	);
}

/**
 * Pure calculation. No database access.
 *
 * @param array $settings Workshop settings (price, slots).
 * @param array $costs    { kit_cost, fixed_cost }.
 * @param array $bookings list of { slot_key, order_id, seats, amount, status, hold_until }.
 * @param array $goods    order_id => net amount of non-workshop lines in that order.
 * @return array{dates:array,totals:array}
 */
function bsc_workshops_seats_report_compute( array $settings, array $costs, array $bookings, array $goods, int $now ): array {
	$kit   = max( 0, (int) ( $costs['kit_cost'] ?? 0 ) );
	$fixed = max( 0, (int) ( $costs['fixed_cost'] ?? 0 ) );
	$price = max( 0, (int) ( $settings['price'] ?? 0 ) );
	$known = $kit > 0 || $fixed > 0;
	$dates = array();
	foreach ( (array) ( $settings['slots'] ?? array() ) as $key => $slot ) {
		$dates[ (string) $key ] = array(
			'label' => (string) ( $slot['label'] ?? '' ), 'start' => (int) ( $slot['start'] ?? 0 ), 'capacity' => (int) ( $slot['capacity'] ?? 0 ),
			'sold' => 0, 'held' => 0, 'free' => 0, 'revenue' => 0, 'orders' => array(), 'mixed' => 0,
		);
	}
	foreach ( $bookings as $row ) {
		$row = (array) $row;
		$key = (string) $row['slot_key'];
		if ( '' === $key ) {
			continue; // Waiting list rows hold no seat.
		}
		$dates[ $key ] ??= array( 'label' => '(horario eliminado)', 'start' => 0, 'capacity' => 0, 'sold' => 0, 'held' => 0, 'free' => 0, 'revenue' => 0, 'orders' => array(), 'mixed' => 0 );
		$seats = (int) $row['seats'];
		if ( 'confirmed' === $row['status'] ) {
			$dates[ $key ]['sold']    += $seats;
			$dates[ $key ]['revenue'] += (int) $row['amount'];
			if ( (int) $row['order_id'] > 0 ) {
				$dates[ $key ]['orders'][ (int) $row['order_id'] ] = true;
			}
		} elseif ( 'pending' === $row['status'] && ( ! (int) $row['hold_until'] || (int) $row['hold_until'] > $now ) ) {
			$dates[ $key ]['held'] += $seats;
		}
	}
	$totals = array( 'capacity' => 0, 'sold' => 0, 'held' => 0, 'free' => 0, 'revenue' => 0, 'cost' => 0, 'contribution' => $known ? 0 : null, 'orders' => 0, 'goods' => 0, 'mixed_orders' => 0 );
	$orders = array();
	foreach ( $dates as $key => $date ) {
		$date['free']         = max( 0, $date['capacity'] - $date['sold'] - $date['held'] );
		$date['cost']         = $known ? $kit * $date['sold'] + $fixed : null;
		$date['contribution'] = $known ? $date['revenue'] - $date['cost'] : null;
		$date['breakeven']    = $known && $price > $kit ? (int) ceil( $fixed / ( $price - $kit ) ) : null;
		foreach ( array_keys( $date['orders'] ) as $order_id ) {
			$date['mixed'] += ! empty( $goods[ $order_id ] ) ? 1 : 0;
			$orders[ $order_id ] = true;
		}
		$date['orders'] = count( $date['orders'] );
		foreach ( array( 'capacity', 'sold', 'held', 'free', 'revenue' ) as $field ) {
			$totals[ $field ] += $date[ $field ];
		}
		if ( $known ) {
			$totals['cost']         += $date['cost'];
			$totals['contribution'] += $date['contribution'];
		}
		$dates[ $key ] = $date;
	}
	if ( ! $known ) {
		$totals['cost'] = null;
	}
	// One order, one basket: goods are summed once here and never per date.
	foreach ( array_keys( $orders ) as $order_id ) {
		$amount = max( 0, (int) ( $goods[ $order_id ] ?? 0 ) );
		$totals['goods']        += $amount;
		$totals['mixed_orders'] += $amount > 0 ? 1 : 0;
	}
	$totals['orders'] = count( $orders );
	uasort( $dates, static fn( $a, $b ) => array( $a['start'] ?: PHP_INT_MAX, $a['label'] ) <=> array( $b['start'] ?: PHP_INT_MAX, $b['label'] ) );
	return array( 'dates' => $dates, 'totals' => $totals, 'costs_known' => $known, 'kit_cost' => $kit, 'fixed_cost' => $fixed, 'price' => $price );
}

/** Report for one workshop from the booking table and its paid orders. */
function bsc_workshops_seats_report( int $id, ?int $now = null ): array {
	global $wpdb;
	$now   = $now ?? time();
	$table = bsc_workshops_table();
	$rows  = $wpdb->get_results( $wpdb->prepare(
		"SELECT slot_key, order_id, seats, amount, status, hold_until FROM {$table} WHERE workshop_id = %d AND status IN ('confirmed','pending')",
		$id
	), ARRAY_A );
	$goods = array();
	foreach ( (array) $rows as $row ) {
		$order_id = (int) $row['order_id'];
		if ( 'confirmed' !== $row['status'] || ! $order_id || isset( $goods[ $order_id ] ) ) {
			continue;
		}
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
		$goods[ $order_id ] = $order instanceof WC_Order ? bsc_workshops_continuity_goods( $order )['amount'] : 0;
	}
	return bsc_workshops_seats_report_compute( bsc_workshops_settings( $id ), bsc_workshops_costs( $id ), (array) $rows, $goods, $now );
}

function bsc_reports_tab_plazas_talleres(): void {
	if ( ! function_exists( 'bsc_business_can_view' ) || ! bsc_business_can_view() ) {
		wp_die( 'Sin acceso al informe.', '', array( 'response' => 403 ) );
	}
	$money = static fn( ?int $v ): string => null === $v ? '—' : esc_html( bsc_workshops_continuity_money( $v ) );
	echo '<h2>Plazas y contribución por fecha</h2>';
	echo '<p>Plazas vendidas (reservas confirmadas y pagadas), apartadas (pedido pendiente que aún no caduca) y libres por fecha. El ingreso cuenta solo las entradas, después de devoluciones. Los productos que venían en el mismo pedido se muestran aparte y una sola vez por pedido. Costo = costo del kit × plazas vendidas + costo fijo de la fecha; contribución = ingreso de entradas − costo. Sin costos registrados no se muestra contribución.</p>';
	$posts = bsc_workshops_posts( array( 'publish', 'draft', 'private' ) );
	if ( ! $posts ) {
		echo '<p>Aún no hay talleres.</p>';
		return;
	}
	foreach ( $posts as $post ) {
		$r = bsc_workshops_seats_report( (int) $post->ID );
		if ( ! $r['dates'] ) {
			continue;
		}
		echo '<h3>' . esc_html( $post->post_title ) . '</h3>';
		echo '<p>' . ( $r['costs_known']
			? esc_html( sprintf( 'Precio de lista %s · kit %s por plaza · costo fijo %s por fecha.', bsc_workshops_continuity_money( $r['price'] ), bsc_workshops_continuity_money( $r['kit_cost'] ), bsc_workshops_continuity_money( $r['fixed_cost'] ) ) )
			: '<em>Costos sin registrar: complétalos en el editor del taller.</em>' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th>Fecha</th><th>Cupo</th><th>Vendidas</th><th>Apartadas</th><th>Libres</th><th>Mínimo de equilibrio</th><th>Ingreso entradas</th><th>Costo</th><th>Contribución</th><th>Pedidos (con productos)</th></tr></thead><tbody>';
		foreach ( $r['dates'] as $d ) {
			printf( '<tr><td>%s</td><td>%d</td><td>%d</td><td>%d</td><td>%d</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%d (%d)</td></tr>',
				esc_html( $d['label'] . ( $d['start'] ? ' · ' . wp_date( 'd/m/Y H:i', $d['start'] ) : '' ) ), $d['capacity'], $d['sold'], $d['held'], $d['free'],
				null === $d['breakeven'] ? '—' : esc_html( $d['breakeven'] . ' plazas' ), $money( $d['revenue'] ), $money( $d['cost'] ), $money( $d['contribution'] ), $d['orders'], $d['mixed'] );
		}
		$t = $r['totals'];
		printf( '<tr><th>Total</th><th>%d</th><th>%d</th><th>%d</th><th>%d</th><th></th><th>%s</th><th>%s</th><th>%s</th><th>%d (%d)</th></tr></tbody></table>',
			$t['capacity'], $t['sold'], $t['held'], $t['free'], $money( $t['revenue'] ), $money( $t['cost'] ), $money( $t['contribution'] ), $t['orders'], $t['mixed_orders'] );
		echo '<p>Productos en los mismos pedidos (fuera del ingreso del taller, una vez por pedido): <strong>' . $money( $t['goods'] ) . '</strong>.</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped by $money.
	}
}
