<?php
/**
 * RET-02: continuity after a paid workshop.
 *
 * Read-only aggregates. Nothing here contacts attendees or shows who they are.
 * People are linked only through the billing email (hashed in memory) or the
 * customer account of a paid order. Bookings that cannot be linked are counted
 * apart and never guessed.
 */
defined( 'ABSPATH' ) || exit;

const BSC_WORKSHOPS_CONTINUITY_WINDOWS = array( 30, 60, 90 );

function bsc_workshops_continuity_min_sample(): int {
	return max( 1, (int) apply_filters( 'bsc_workshops_continuity_min_sample', 10 ) );
}

/** Identity of the buyer of a paid order, or '' when there is no usable link. */
function bsc_workshops_continuity_identity( WC_Order $order ): string {
	$email = strtolower( trim( (string) $order->get_billing_email() ) );
	if ( '' !== $email && is_email( $email ) ) {
		return 'e' . hash( 'sha256', $email );
	}
	return $order->get_customer_id() > 0 ? 'u' . $order->get_customer_id() : '';
}

/** Paid by WooCommerce status; Wompi also needs its approved transaction to match. */
function bsc_workshops_continuity_order_paid( WC_Order $order ): bool {
	if ( ! $order->get_date_paid() || ! $order->has_status( wc_get_is_paid_statuses() ) ) {
		return false;
	}
	if ( 'wompi' === $order->get_payment_method() ) {
		$approved = (string) $order->get_meta( '_bsc_wompi_approved_id', true );
		return '' !== $approved && $approved === $order->get_transaction_id();
	}
	return true;
}

/** Net goods (non-workshop lines) of an order, after refunds, plus units per product. */
function bsc_workshops_continuity_goods( WC_Order $order ): array {
	$amount = 0;
	$items  = array();
	foreach ( $order->get_items() as $item ) {
		if ( $item->get_meta( '_bsc_workshop_id' ) ) {
			continue;
		}
		$id  = $item->get_id();
		$qty = max( 0, $item->get_quantity() + $order->get_qty_refunded_for_item( $id ) );
		$net = (float) $order->get_line_total( $item, true, false ) - (float) $order->get_total_refunded_for_item( $id );
		foreach ( array_keys( $item->get_taxes()['total'] ?? array() ) as $rate ) {
			$net -= (float) $order->get_tax_refunded_for_item( $id, $rate );
		}
		if ( $qty > 0 ) {
			$amount += max( 0, (int) round( $net ) );
			$pid = (int) $item->get_product_id();
			$items[ $pid ] = ( $items[ $pid ] ?? 0 ) + $qty;
		}
	}
	return array( 'amount' => $amount, 'items' => $items );
}

/**
 * Pure calculation. No database access.
 *
 * @param array $cohorts   name => list of { key, anchor, order_id, entry, goods } (one per person).
 * @param array $purchases list of { key, ts, order_id, amount, items }.
 * @return array
 */
function bsc_workshops_continuity_compute( array $cohorts, array $purchases, int $now, int $min_sample ): array {
	$by_key = array();
	foreach ( $purchases as $purchase ) {
		$by_key[ $purchase['key'] ][] = $purchase;
	}
	$out = array();
	foreach ( $cohorts as $name => $people ) {
		$cohort = array( 'people' => count( $people ), 'entry' => 0, 'same_order_goods' => 0, 'windows' => array(), 'products' => array() );
		foreach ( $people as $person ) {
			$cohort['entry'] += (int) ( $person['entry'] ?? 0 );
			$cohort['same_order_goods'] += (int) ( $person['goods'] ?? 0 );
		}
		foreach ( BSC_WORKSHOPS_CONTINUITY_WINDOWS as $days ) {
			$row = array( 'days' => $days, 'eligible' => 0, 'immature' => 0, 'buyers' => 0, 'orders' => 0, 'revenue' => 0 );
			foreach ( $people as $person ) {
				$end = $person['anchor'] + $days * DAY_IN_SECONDS;
				if ( $end > $now ) {
					++$row['immature'];
					continue;
				}
				++$row['eligible'];
				$bought = false;
				$own = array_map( 'intval', $person['orders'] ?? array( $person['order_id'] ) );
				foreach ( $by_key[ $person['key'] ] ?? array() as $purchase ) {
					// No booking order of this person is ever a later sale.
					if ( in_array( (int) $purchase['order_id'], $own, true ) || $purchase['ts'] <= $person['anchor'] || $purchase['ts'] > $end ) {
						continue;
					}
					$bought = true;
					++$row['orders'];
					$row['revenue'] += (int) $purchase['amount'];
					if ( 90 === $days ) {
						foreach ( $purchase['items'] as $pid => $qty ) {
							$cohort['products'][ $pid ] = ( $cohort['products'][ $pid ] ?? 0 ) + $qty;
						}
					}
				}
				$row['buyers'] += $bought ? 1 : 0;
			}
			$row['sufficient'] = $row['eligible'] >= $min_sample;
			$row['rate']       = $row['sufficient'] ? round( 100 * $row['buyers'] / $row['eligible'], 1 ) : null;
			$row['per_person'] = $row['sufficient'] ? (int) round( $row['revenue'] / $row['eligible'] ) : null;
			$cohort['windows'][ $days ] = $row;
		}
		arsort( $cohort['products'] );
		// Product detail on a tiny cohort would point at individuals.
		$cohort['products'] = ( $cohort['windows'][90]['sufficient'] ?? false ) ? array_slice( $cohort['products'], 0, 10, true ) : array();
		$out[ $name ] = $cohort;
	}
	return $out;
}

/**
 * Pure calculation per workshop date. No database access.
 *
 * Entry revenue, products in the entry order and later sales stay in separate
 * columns. Later sales use a 90-day window that must be complete (otherwise
 * they are null, never zero) and a minimum number of linked people.
 *
 * @param array $dates     "workshop:slot" => { title, start, seats, unlinked_seats, entry, same_order_goods, cost (int|null), keys: list }.
 * @param array $purchases list of { key, ts, order_id, amount }.
 * @param array $own       key => list of booking order ids of that person.
 */
function bsc_workshops_continuity_dates( array $dates, array $purchases, array $own, int $now, int $min_sample, int $days = 90 ): array {
	$by_key = array();
	foreach ( $purchases as $purchase ) {
		$by_key[ $purchase['key'] ][] = $purchase;
	}
	$out = array();
	foreach ( $dates as $id => $date ) {
		$keys  = array_values( array_unique( $date['keys'] ?? array() ) );
		$seats = (int) ( $date['seats'] ?? 0 );
		$cost  = isset( $date['cost'] ) && null !== $date['cost'] ? max( 0, (int) $date['cost'] ) : null;
		$end   = (int) $date['start'] + $days * DAY_IN_SECONDS;
		$row   = array(
			'title' => (string) ( $date['title'] ?? '' ), 'start' => (int) $date['start'], 'seats' => $seats,
			'people' => count( $keys ), 'unlinked_seats' => (int) ( $date['unlinked_seats'] ?? 0 ),
			'entry' => (int) ( $date['entry'] ?? 0 ), 'same_order_goods' => (int) ( $date['same_order_goods'] ?? 0 ),
			'cost' => $cost, 'cost_per_attendee' => null !== $cost && $seats > 0 ? (int) round( $cost / $seats ) : null,
			'margin' => null !== $cost ? (int) ( $date['entry'] ?? 0 ) - $cost : null,
			'mature' => $end <= $now, 'sufficient' => count( $keys ) >= $min_sample,
			'later_buyers' => null, 'later_orders' => null, 'later_revenue' => null,
		);
		if ( $row['mature'] && $row['sufficient'] ) {
			$row['later_buyers'] = $row['later_orders'] = $row['later_revenue'] = 0;
			foreach ( $keys as $key ) {
				$bought = false;
				foreach ( $by_key[ $key ] ?? array() as $purchase ) {
					if ( in_array( (int) $purchase['order_id'], array_map( 'intval', $own[ $key ] ?? array() ), true ) || $purchase['ts'] <= $row['start'] || $purchase['ts'] > $end ) {
						continue;
					}
					$bought = true;
					++$row['later_orders'];
					$row['later_revenue'] += (int) $purchase['amount'];
				}
				$row['later_buyers'] += $bought ? 1 : 0;
			}
		}
		$out[ $id ] = $row;
	}
	uasort( $out, static fn( $a, $b ) => $a['start'] <=> $b['start'] );
	return $out;
}

/** Total cost of one workshop date (kit, venue, staff), in COP, or null when not recorded. */
function bsc_workshops_continuity_date_cost( int $workshop_id, string $slot_key ): ?int {
	$costs = get_post_meta( $workshop_id, '_bsc_workshop_date_costs', true );
	$cost  = is_array( $costs ) && isset( $costs[ $slot_key ] ) ? max( 0, (int) $costs[ $slot_key ] ) : null;
	$cost  = apply_filters( 'bsc_workshops_continuity_date_cost', $cost, $workshop_id, $slot_key );
	return null === $cost ? null : max( 0, (int) $cost );
}

/**
 * Read paid workshop bookings and orders and build the report.
 *
 * @param int $months Months of history for workshop dates and baseline anchors.
 */
function bsc_workshops_continuity_report( int $months = 12, ?int $now = null ): array {
	global $wpdb;
	$now   = $now ?? time();
	$since = $now - max( 1, $months ) * 30 * DAY_IN_SECONDS;
	$table = bsc_workshops_table();

	// Everyone who ever paid a workshop is excluded from the baseline.
	$attendee_all = array();
	$booked       = array();
	$unlinked     = array( 'bookings' => 0, 'seats' => 0 );
	$upcoming     = 0;
	$rows         = $wpdb->get_results( "SELECT workshop_id, slot_key, order_id, seats FROM {$table} WHERE status = 'confirmed' AND order_id > 0" );
	$settings     = array();
	$dates        = array();
	$own          = array(); // key => booking order ids, never counted as later sales.
	$goods_seen   = array(); // order id => true: goods of an entry order are counted once.
	foreach ( (array) $rows as $row ) {
		$order = wc_get_order( (int) $row->order_id );
		if ( ! $order instanceof WC_Order || ! bsc_workshops_order_is_paid( $order ) ) {
			continue;
		}
		$key  = bsc_workshops_continuity_identity( $order );
		$slot = bsc_workshops_order_slots( $order )[ $row->workshop_id . ':' . $row->slot_key ] ?? null;
		if ( ! $slot || $slot['seats'] < 1 ) {
			continue;
		}
		if ( '' !== $key ) {
			$attendee_all[ $key ] = true;
			$own[ $key ][]        = (int) $row->order_id;
		}
		$settings[ $row->workshop_id ] ??= bsc_workshops_settings( (int) $row->workshop_id );
		$start = (int) ( $settings[ $row->workshop_id ]['slots'][ $row->slot_key ]['start'] ?? 0 );
		$past  = $start > 0 && $start <= $now;
		if ( '' === $key ) {
			$unlinked['bookings']++;
			$unlinked['seats'] += $slot['seats'];
		} elseif ( ! $past ) {
			++$upcoming;
		}
		if ( ! $past || $start < $since ) {
			continue;
		}
		$goods = isset( $goods_seen[ $order->get_id() ] ) ? 0 : bsc_workshops_continuity_goods( $order )['amount'];
		$goods_seen[ $order->get_id() ] = true;

		$date_id = $row->workshop_id . ':' . $row->slot_key;
		$dates[ $date_id ] ??= array(
			'title' => get_the_title( (int) $row->workshop_id ), 'start' => $start, 'seats' => 0, 'unlinked_seats' => 0,
			'entry' => 0, 'same_order_goods' => 0, 'keys' => array(),
			'cost' => bsc_workshops_continuity_date_cost( (int) $row->workshop_id, (string) $row->slot_key ),
		);
		$dates[ $date_id ]['seats']            += $slot['seats'];
		$dates[ $date_id ]['entry']            += $slot['amount'];
		$dates[ $date_id ]['same_order_goods'] += $goods;
		if ( '' === $key ) {
			$dates[ $date_id ]['unlinked_seats'] += $slot['seats'];
			continue;
		}
		$dates[ $date_id ]['keys'][] = $key;

		// One person, one anchor: their earliest past date. Entry and goods add up across bookings.
		$prev = $booked[ $key ] ?? null;
		$booked[ $key ] = array(
			'key' => $key, 'anchor' => $prev ? min( $prev['anchor'], $start ) : $start,
			'order_id' => $prev && $prev['anchor'] <= $start ? $prev['order_id'] : (int) $row->order_id,
			'entry' => $slot['amount'] + ( $prev['entry'] ?? 0 ), 'goods' => $goods + ( $prev['goods'] ?? 0 ),
		);
	}
	foreach ( $booked as $key => $person ) {
		$booked[ $key ]['orders'] = array_values( array_unique( $own[ $key ] ) );
	}

	// Product purchases after the oldest anchor; entry-only orders are not purchases.
	$purchases = array();
	$first     = array();
	$page      = 1;
	do {
		$orders = wc_get_orders( array(
			'status' => wc_get_is_paid_statuses(), 'limit' => 200, 'paged' => $page, 'orderby' => 'ID', 'order' => 'ASC',
			'date_paid' => '>=' . $since, 'return' => 'objects',
		) );
		foreach ( $orders as $order ) {
			if ( ! bsc_workshops_continuity_order_paid( $order ) ) {
				continue;
			}
			$goods = bsc_workshops_continuity_goods( $order );
			$key   = bsc_workshops_continuity_identity( $order );
			if ( '' === $key || ! $goods['items'] ) {
				continue;
			}
			$ts = $order->get_date_paid()->getTimestamp();
			$purchases[] = array( 'key' => $key, 'ts' => $ts, 'order_id' => $order->get_id(), 'amount' => $goods['amount'], 'items' => $goods['items'] );
			if ( ! isset( $first[ $key ] ) || $ts < $first[ $key ]['anchor'] ) {
				$first[ $key ] = array( 'key' => $key, 'anchor' => $ts, 'order_id' => $order->get_id(), 'entry' => 0, 'goods' => $goods['amount'] );
			}
		}
		++$page;
	} while ( 200 === count( $orders ) );

	$baseline = array_diff_key( $first, $attendee_all );
	$cohorts  = bsc_workshops_continuity_compute( array( 'taller' => array_values( $booked ), 'base' => array_values( $baseline ) ), $purchases, $now, bsc_workshops_continuity_min_sample() );
	foreach ( $cohorts as &$cohort ) {
		foreach ( $cohort['products'] as $pid => $qty ) {
			$cohort['products'][ $pid ] = array( 'name' => get_the_title( $pid ) ?: 'Producto #' . $pid, 'units' => $qty );
		}
	}
	unset( $cohort );

	return array(
		'months' => $months, 'generated' => $now, 'min_sample' => bsc_workshops_continuity_min_sample(),
		'cohorts' => $cohorts, 'unlinked' => $unlinked, 'upcoming' => $upcoming,
		'dates' => bsc_workshops_continuity_dates( $dates, $purchases, $own, $now, bsc_workshops_continuity_min_sample() ),
	);
}

function bsc_workshops_continuity_money( int $value ): string {
	return '$' . number_format( $value, 0, ',', '.' );
}

function bsc_workshops_continuity_csv_rows( array $report ): array {
	$labels = array( 'taller' => 'Asistentes con reserva pagada', 'base' => 'Comparación: compradores sin taller' );
	$rows   = array( array( 'seccion', 'grupo', 'ventana_dias', 'personas', 'elegibles', 'ventana_inmadura', 'compradores', 'tasa_pct', 'pedidos', 'ingreso_productos', 'ingreso_por_persona', 'nota' ) );
	foreach ( $report['cohorts'] as $name => $cohort ) {
		foreach ( $cohort['windows'] as $days => $w ) {
			$rows[] = array( 'ventanas', $labels[ $name ], $days, $cohort['people'], $w['eligible'], $w['immature'], $w['buyers'],
				$w['sufficient'] ? $w['rate'] : 'muestra insuficiente', $w['orders'], $w['revenue'], $w['sufficient'] ? $w['per_person'] : 'muestra insuficiente', '' );
		}
		foreach ( $cohort['products'] as $product ) {
			$rows[] = array( 'productos_90_dias', $labels[ $name ], 90, '', '', '', '', '', '', '', '', $product['name'] . ': ' . $product['units'] . ' unidades' );
		}
	}
	$rows[] = array( 'ingreso_taller', $labels['taller'], '', $report['cohorts']['taller']['people'], '', '', '', '', '', $report['cohorts']['taller']['entry'], '', 'Entradas de taller, sin productos' );
	$rows[] = array( 'ingreso_taller', $labels['taller'], '', '', '', '', '', '', '', $report['cohorts']['taller']['same_order_goods'], '', 'Productos en la misma orden de la entrada' );
	foreach ( $report['dates'] ?? array() as $date ) {
		$money = static fn( $v ) => null === $v ? 'sin registrar' : (string) $v;
		$later = ! $date['mature'] ? 'ventana inmadura' : ( ! $date['sufficient'] ? 'muestra insuficiente' : null );
		$rows[] = array( 'fecha_taller', wp_date( 'Y-m-d', $date['start'] ) . ' ' . $date['title'], 90, $date['people'], '', $date['mature'] ? 'no' : 'si',
			$later ?? $date['later_buyers'], '', $later ?? $date['later_orders'], $later ?? $date['later_revenue'], $money( $date['cost_per_attendee'] ),
			sprintf( 'cupos %d; sin vinculo %d; entradas %d; productos misma orden %d; costo %s; margen %s',
				$date['seats'], $date['unlinked_seats'], $date['entry'], $date['same_order_goods'], $money( $date['cost'] ), $money( $date['margin'] ) ) );
	}
	$rows[] = array( 'sin_vinculo', 'Reservas pagadas sin correo ni cuenta','', '', '', '', '', '', $report['unlinked']['bookings'], '', '', $report['unlinked']['seats'] . ' cupos' );
	$rows[] = array( 'pendientes', 'Talleres futuros o sin fecha', '', '', '', '', '', '', $report['upcoming'], '', '', 'Reservas excluidas' );
	return $rows;
}

add_action( 'admin_post_bsc_workshops_continuity_csv', static function (): void {
	if ( ! function_exists( 'bsc_business_can_view' ) || ! bsc_business_can_view() ) {
		wp_die( 'Sin acceso al informe.', '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'bsc_workshops_continuity' );
	$report = bsc_workshops_continuity_report( bsc_workshops_continuity_months( wp_unslash( $_POST['months'] ?? '' ) ) );
	nocache_headers();
	header( 'X-Content-Type-Options: nosniff' );
	header( 'Content-Type: text/csv; charset=UTF-8' );
	header( 'Content-Disposition: attachment; filename="bsc-continuidad-talleres-' . gmdate( 'Y-m-d', $report['generated'] ) . '.csv"' );
	$out = fopen( 'php://output', 'w' );
	fwrite( $out, "\xEF\xBB\xBF" );
	foreach ( bsc_workshops_continuity_csv_rows( $report ) as $row ) {
		fputcsv( $out, function_exists( 'bsc_csv_safe_row' ) ? bsc_csv_safe_row( $row ) : $row, ',', '"', '' );
	}
	fclose( $out );
	exit;
} );

/** Save or clear the total cost of one workshop date. Empty clears it. */
function bsc_workshops_continuity_save_cost( int $workshop_id, string $slot_key, string $value ): bool {
	$settings = bsc_workshops_settings( $workshop_id );
	if ( 'bsc_workshop' !== get_post_type( $workshop_id ) || ! isset( $settings['slots'][ $slot_key ] ) ) {
		return false;
	}
	$value = trim( $value );
	if ( '' !== $value && ! preg_match( '/^\d{1,12}$/', $value ) ) {
		return false;
	}
	$costs = get_post_meta( $workshop_id, '_bsc_workshop_date_costs', true );
	$costs = is_array( $costs ) ? $costs : array();
	if ( '' === $value ) {
		unset( $costs[ $slot_key ] );
	} else {
		$costs[ $slot_key ] = (int) $value;
	}
	if ( $costs ) {
		update_post_meta( $workshop_id, '_bsc_workshop_date_costs', $costs );
	} else {
		delete_post_meta( $workshop_id, '_bsc_workshop_date_costs' );
	}
	return true;
}

add_action( 'admin_post_bsc_workshops_continuity_cost', static function (): void {
	if ( ! function_exists( 'bsc_business_can_view' ) || ! bsc_business_can_view() || ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( 'Sin acceso al informe.', '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'bsc_workshops_continuity_cost' );
	$saved = bsc_workshops_continuity_save_cost( absint( $_POST['workshop'] ?? 0 ), sanitize_text_field( wp_unslash( $_POST['slot'] ?? '' ) ), sanitize_text_field( wp_unslash( $_POST['cost'] ?? '' ) ) );
	wp_safe_redirect( add_query_arg( array( 'page' => 'bsc-reports', 'tab' => 'continuidad-talleres', 'months' => bsc_workshops_continuity_months( wp_unslash( $_POST['months'] ?? '' ) ), 'cost_saved' => $saved ? 1 : 0 ), admin_url( 'admin.php' ) ) );
	exit;
} );

function bsc_workshops_continuity_months( $value ): int {
	$months = (int) $value;
	return in_array( $months, array( 6, 12, 24 ), true ) ? $months : 12;
}

function bsc_reports_tab_continuidad_talleres(): void {
	if ( ! function_exists( 'bsc_business_can_view' ) || ! bsc_business_can_view() ) {
		wp_die( 'Sin acceso al informe.', '', array( 'response' => 403 ) );
	}
	$months = bsc_workshops_continuity_months( $_GET['months'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
	$report = bsc_workshops_continuity_report( $months );
	$names  = array( 'taller' => 'Asistentes con reserva pagada', 'base' => 'Comparación: compradores sin taller' );
	echo '<h2>Continuidad después del taller</h2>';
	echo '<p>Compras de productos después de la fecha del taller, a 30, 60 y 90 días. Solo se cuentan ventanas completas y cifras agregadas: no se muestran ni se contactan personas. Las personas se vinculan por el correo de facturación o la cuenta del pedido pagado.</p>';
	echo '<form method="get"><input type="hidden" name="page" value="bsc-reports"><input type="hidden" name="tab" value="continuidad-talleres"><label>Historial <select name="months">';
	foreach ( array( 6, 12, 24 ) as $option ) {
		printf( '<option value="%1$d"%2$s>%1$d meses</option>', $option, selected( $months, $option, false ) );
	}
	echo '</select></label> <button class="button">Ver</button></form>';
	foreach ( $report['cohorts'] as $name => $cohort ) {
		echo '<h3>' . esc_html( $names[ $name ] ) . ' (' . (int) $cohort['people'] . ' personas)</h3>';
		echo '<table class="widefat striped"><thead><tr><th>Ventana</th><th>Personas elegibles</th><th>Aún inmaduras</th><th>Volvieron a comprar</th><th>Tasa</th><th>Pedidos</th><th>Ingreso en productos</th><th>Por persona</th></tr></thead><tbody>';
		foreach ( $cohort['windows'] as $days => $w ) {
			$none = '<em>muestra insuficiente</em>';
			printf( '<tr><td>%d días</td><td>%d</td><td>%d</td><td>%d</td><td>%s</td><td>%d</td><td>%s</td><td>%s</td></tr>',
				$days, $w['eligible'], $w['immature'], $w['buyers'], $w['sufficient'] ? esc_html( number_format( $w['rate'], 1, ',', '.' ) ) . ' %' : $none,
				$w['orders'], esc_html( bsc_workshops_continuity_money( $w['revenue'] ) ), $w['sufficient'] ? esc_html( bsc_workshops_continuity_money( $w['per_person'] ) ) : $none );
		}
		echo '</tbody></table>';
		if ( $cohort['products'] ) {
			echo '<p><strong>Productos comprados a 90 días:</strong> ';
			echo esc_html( implode( ', ', array_map( static fn( $p ) => $p['name'] . ' (' . $p['units'] . ')', $cohort['products'] ) ) ) . '</p>';
		}
	}
	$t = $report['cohorts']['taller'];
	echo '<h3>Ingresos del taller, separados</h3><p>Entradas de taller: <strong>' . esc_html( bsc_workshops_continuity_money( $t['entry'] ) ) . '</strong>. Productos en la misma orden de la entrada: <strong>' . esc_html( bsc_workshops_continuity_money( $t['same_order_goods'] ) ) . '</strong>. Las ventas posteriores de la tabla no incluyen la orden de la reserva, así que ningún ingreso se cuenta dos veces.</p>';
	if ( ! empty( $report['dates'] ) ) {
		$can_edit = current_user_can( 'manage_woocommerce' );
		echo '<h3>Por fecha de taller</h3><p>Entradas, productos comprados en la misma orden y ventas posteriores (90 días, sin la orden de la reserva) van en columnas separadas. El margen de la fecha es entradas menos costo de la fecha. Si la ventana de 90 días no ha terminado se marca «ventana inmadura» en vez de contar cero.</p>';
		echo '<table class="widefat striped"><thead><tr><th>Fecha</th><th>Cupos pagados</th><th>Sin vínculo</th><th>Entradas</th><th>Productos misma orden</th><th>Costo de la fecha</th><th>Costo por asistente</th><th>Margen de la fecha</th><th>Ventas posteriores 90 días</th></tr></thead><tbody>';
		foreach ( $report['dates'] as $date_id => $date ) {
			$money = static fn( $v ) => null === $v ? '<em>sin registrar</em>' : esc_html( bsc_workshops_continuity_money( $v ) );
			if ( ! $date['mature'] ) {
				$later = '<em>ventana inmadura</em>';
			} elseif ( ! $date['sufficient'] ) {
				$later = '<em>muestra insuficiente</em>';
			} else {
				$later = esc_html( bsc_workshops_continuity_money( $date['later_revenue'] ) . ' · ' . $date['later_buyers'] . ' de ' . $date['people'] . ' personas · ' . $date['later_orders'] . ' pedidos' );
			}
			$cost = $money( $date['cost'] );
			if ( $can_edit ) {
				list( $wid, $slot_key ) = array_pad( explode( ':', (string) $date_id, 2 ), 2, '' );
				$cost = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . wp_nonce_field( 'bsc_workshops_continuity_cost', '_wpnonce', true, false )
					. '<input type="hidden" name="action" value="bsc_workshops_continuity_cost"><input type="hidden" name="workshop" value="' . (int) $wid . '"><input type="hidden" name="slot" value="' . esc_attr( $slot_key ) . '"><input type="hidden" name="months" value="' . (int) $months . '">'
					. '<input type="number" min="0" step="1" name="cost" class="small-text" aria-label="Costo total de la fecha en pesos" value="' . esc_attr( null === $date['cost'] ? '' : (string) $date['cost'] ) . '"> <button class="button">Guardar</button></form>';
			}
			printf( '<tr><td>%s</td><td>%d</td><td>%d</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
				esc_html( wp_date( 'Y-m-d', $date['start'] ) . ' · ' . $date['title'] ), $date['seats'], $date['unlinked_seats'],
				esc_html( bsc_workshops_continuity_money( $date['entry'] ) ), esc_html( bsc_workshops_continuity_money( $date['same_order_goods'] ) ),
				$cost, $money( $date['cost_per_attendee'] ), $money( $date['margin'] ), $later ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
		}
		echo '</tbody></table><p>El costo por asistente divide el costo de la fecha entre todos los cupos pagados, también los sin vínculo. Una persona que asistió a varias fechas aparece en cada una, por eso las ventas posteriores por fecha no se suman entre filas.</p>';
	}
	echo '<h3>Lo que el informe no cubre</h3><ul>';
	echo '<li>Reservas pagadas sin correo ni cuenta (sin vínculo): ' . (int) $report['unlinked']['bookings'] . ' reservas, ' . (int) $report['unlinked']['seats'] . ' cupos. No entran en las tasas.</li>';
	echo '<li>Reservas de talleres futuros o sin fecha: ' . (int) $report['upcoming'] . ' (excluidas).</li>';
	echo '<li>Muestra mínima por grupo: ' . (int) $report['min_sample'] . ' personas. Por debajo se indica «muestra insuficiente».</li>';
	echo '<li>Todavía no hay registro de asistencia real (QR): se mide a quienes pagaron la reserva. El costo de cada fecha se registra a mano en la tabla por fecha; sin costo, el costo por asistente y el margen dicen «sin registrar». La ocupación y la contribución por fecha están en la pestaña «Plazas por fecha».</li>';
	echo '<li>La comparación con y sin recordatorio autorizado queda pendiente hasta que exista el permiso por finalidad.</li>';
	echo '<li>El grupo de comparación son compradores de producto sin taller, medidos desde su primera compra del periodo; no es un experimento aleatorio.</li></ul>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'bsc_workshops_continuity' );
	echo '<input type="hidden" name="action" value="bsc_workshops_continuity_csv"><input type="hidden" name="months" value="' . (int) $months . '"><button class="button button-primary">Descargar CSV de agregados</button></form>';
}
