<?php
/**
 * RET-04: visible Bubble Points benefits and a read-only ledger reconciliation.
 *
 * Only the rules that already exist in code are explained here: 1 point per
 * COP 1.000 of the paid order total, credit once payment is confirmed, and the
 * coupon tiers in config/coupons.php. Nothing here changes a balance.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'bsc_bp_points_for_total' ) ) {
	/** Points an order total would earn; same rule as bsc_calculate_order_bubble_points(). */
	function bsc_bp_points_for_total( float $total ): int {
		return max( 0, (int) floor( $total / 1000 ) );
	}
}

if ( ! function_exists( 'bsc_bp_get_tiers' ) ) {
	/** Redeemable coupon tiers sorted by points, each with 'points' and 'price' (COP). */
	function bsc_bp_get_tiers(): array {
		$tiers = require dirname( __DIR__ ) . '/config/coupons.php';
		$tiers = array_map(
			static fn( array $tier ): array => array(
				'points' => (int) $tier['points'],
				'price'  => (int) $tier['price'],
			),
			$tiers
		);
		usort( $tiers, static fn( array $a, array $b ): int => $a['points'] <=> $b['points'] );
		return $tiers;
	}
}

if ( ! function_exists( 'bsc_bp_tier_status' ) ) {
	/** Highest tier the balance can redeem and the next one it cannot yet. */
	function bsc_bp_tier_status( int $balance ): array {
		$affordable = null;
		$next       = null;
		foreach ( bsc_bp_get_tiers() as $tier ) {
			if ( $tier['points'] <= $balance ) {
				$affordable = $tier;
			} elseif ( null === $next ) {
				$next = $tier;
			}
		}
		return array(
			'affordable' => $affordable,
			'next'       => $next,
		);
	}
}

if ( ! function_exists( 'bsc_bp_points_page_url' ) ) {
	function bsc_bp_points_page_url(): string {
		$page = get_page_by_path( 'mi-cuenta/bubble-points' );
		return $page ? (string) get_permalink( $page ) : home_url( '/mi-cuenta/bubble-points/' );
	}
}

if ( ! function_exists( 'bsc_bp_fmt_points' ) ) {
	/** Colombian thousands separator, independent of the site locale. */
	function bsc_bp_fmt_points( int $points ): string {
		return number_format( $points, 0, ',', '.' );
	}
}

if ( ! function_exists( 'bsc_bp_money_html' ) ) {
	function bsc_bp_money_html( int $amount ): string {
		return function_exists( 'wc_price' ) ? wc_price( $amount ) : '$' . number_format( $amount, 0, ',', '.' );
	}
}

if ( ! function_exists( 'bsc_bp_benefit_lines' ) ) {
	/**
	 * Explanation lines (HTML) shown before paying.
	 *
	 * @param int    $user_id        0 for guests.
	 * @param int    $balance        Current balance (ignored for guests).
	 * @param int    $earn           Points the current cart would earn.
	 * @param int    $applied_points Points spent on a Bubble Points coupon already applied.
	 * @return string[]
	 */
	function bsc_bp_benefit_lines( int $user_id, int $balance, int $earn, int $applied_points = 0 ): array {
		$lines = array();
		if ( $earn > 0 ) {
			$lines[] = sprintf(
				'Esta compra suma aproximadamente <strong>%s Bubble Points</strong>: 1 por cada $1.000 COP del total que pagas al final: productos más envío, menos descuentos (si el envío es gratis, no suma). Se acreditan cuando se confirma el pago.',
				esc_html( bsc_bp_fmt_points( $earn ) )
			);
		} else {
			$lines[] = 'Cada $1.000 COP del total que pagas al final suma 1 Bubble Point. Se acreditan cuando se confirma el pago.';
		}

		if ( $applied_points > 0 ) {
			$lines[] = sprintf(
				'El cupón aplicado salió de un canje de %s puntos. Esos puntos ya se descontaron de tu saldo cuando lo canjeaste.',
				esc_html( bsc_bp_fmt_points( $applied_points ) )
			);
		}

		if ( $user_id <= 0 ) {
			$lines[] = sprintf(
				'Para recuperarlos, <a href="%s">inicia sesión o crea tu cuenta</a> con el mismo correo de esta compra.',
				esc_url( function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'myaccount' ) : home_url( '/mi-cuenta/' ) )
			);
			return $lines;
		}

		$status = bsc_bp_tier_status( $balance );
		if ( $balance <= 0 ) {
			$lines[] = 'Todavía no tienes puntos acumulados.';
		} else {
			$lines[] = sprintf( 'Tu saldo actual es de <strong>%s Bubble Points</strong>.', esc_html( bsc_bp_fmt_points( $balance ) ) );
		}
		if ( $status['affordable'] ) {
			$lines[] = sprintf(
				'Con tu saldo puedes canjear un cupón de %1$s en <a href="%2$s">Mis Bubble Points</a>. Se genera al canjear, vale una sola vez y dura 60 días.',
				bsc_bp_money_html( $status['affordable']['price'] ),
				esc_url( bsc_bp_points_page_url() )
			);
		} elseif ( $status['next'] ) {
			$lines[] = sprintf(
				'Con %1$s puntos canjeas un cupón de %2$s. Te faltan %3$s.',
				esc_html( bsc_bp_fmt_points( $status['next']['points'] ) ),
				bsc_bp_money_html( $status['next']['price'] ),
				esc_html( bsc_bp_fmt_points( max( 0, $status['next']['points'] - $balance ) ) )
			);
		}
		return $lines;
	}
}

if ( ! function_exists( 'bsc_bp_cart_applied_points' ) ) {
	/** Points used for any Bubble Points coupon currently applied to the cart. */
	function bsc_bp_cart_applied_points(): int {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return 0;
		}
		$points = 0;
		foreach ( WC()->cart->get_coupons() as $coupon ) {
			$points += (int) get_post_meta( $coupon->get_id(), '_bsc_bp_points_used', true );
		}
		return $points;
	}
}

if ( ! function_exists( 'bsc_bp_render_cart_benefits_row' ) ) {
	/** Show the benefit breakdown in the cart, before the payment step. */
	function bsc_bp_render_cart_benefits_row(): void {
		if ( ! function_exists( 'WC' ) || ! WC()->cart || WC()->cart->is_empty() ) {
			return;
		}
		$user_id = get_current_user_id();
		$balance = $user_id ? bsc_bp_get_balance( $user_id ) : 0;
		$earn    = bsc_bp_points_for_total( (float) WC()->cart->get_total( 'edit' ) );
		$lines   = bsc_bp_benefit_lines( $user_id, $balance, $earn, bsc_bp_cart_applied_points() );
		echo '<tr class="bsc-bp-benefit"><td colspan="2"><div class="bsc-bp-benefit__box"><p class="bsc-bp-benefit__title">Tus Bubble Points</p><ul class="bsc-bp-benefit__list">';
		foreach ( $lines as $line ) {
			echo '<li>' . wp_kses_post( $line ) . '</li>';
		}
		echo '</ul></div></td></tr>';
	}
}
add_action( 'woocommerce_cart_totals_after_order_total', 'bsc_bp_render_cart_benefits_row', 20 );

if ( ! function_exists( 'bsc_bp_order_net_points' ) ) {
	/** Net points the ledger holds for one order (credit, refund adjustments, reconciliation). */
	function bsc_bp_order_net_points( int $order_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT COALESCE(SUM(delta),0) FROM ' . bsc_bp_table() . " WHERE order_id = %d AND reason IN ('order_complete','order_refund','order_reconcile')", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Internal table name.
			$order_id
		) );
	}
}

if ( ! function_exists( 'bsc_bp_order_receipt_note' ) ) {
	/** One sentence for the receipt explaining the points state of an order. */
	function bsc_bp_order_receipt_note( WC_Order $order ): string {
		$status   = bsc_bp_normalize_order_status( $order->get_status() );
		$expected = bsc_bp_points_for_total( (float) $order->get_total() );
		$is_guest = ! $order->get_user_id();

		if ( in_array( $status, array( 'cancelled', 'failed' ), true ) ) {
			return 'Este pedido no está pagado, por eso no suma Bubble Points.';
		}
		if ( 'refunded' === $status || (float) $order->get_total_refunded() > 0 ) {
			if ( $is_guest ) {
				return 'Este pedido tiene una devolución; los puntos se ajustan en proporción a lo devuelto.';
			}
			$net = bsc_bp_order_net_points( $order->get_id() );
			return sprintf( 'Por la devolución, los puntos de este pedido se ajustaron en proporción a lo devuelto. Hoy conservas %s.', bsc_bp_fmt_points( max( 0, $net ) ) . ' Bubble Points' );
		}
		if ( ! bsc_bp_order_is_awardable( $order ) ) {
			return $expected > 0
				? sprintf( 'Cuando se confirme el pago, esta compra sumará aproximadamente %s Bubble Points.', bsc_bp_fmt_points( $expected ) )
				: '';
		}
		return '';
	}
}

/* -------------------------------------------------------------------------
 * Read-only reconciliation. Never writes to the ledger, balances or orders.
 * ---------------------------------------------------------------------- */

if ( ! function_exists( 'bsc_bp_reconciliation_report' ) ) {
	/**
	 * Check that each order movement was credited and adjusted once and that
	 * balances equal the ledger. Returns anomalies; an empty list means clean.
	 *
	 * @param array $args limit (orders/users/coupons inspected, default 500), user_id (restrict to one user).
	 * @return array{checked: array<string,int>, anomalies: array<int,array<string,mixed>>}
	 */
	function bsc_bp_reconciliation_report( array $args = array() ): array {
		global $wpdb;
		$table   = bsc_bp_table();
		$limit   = max( 1, min( 5000, (int) ( $args['limit'] ?? 500 ) ) );
		$user_id = (int) ( $args['user_id'] ?? 0 );
		$scope   = $user_id ? $wpdb->prepare( ' AND user_id = %d', $user_id ) : '';
		$report  = array(
			'checked'   => array( 'orders' => 0, 'users' => 0, 'coupons' => 0 ),
			'anomalies' => array(),
		);

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only checks on the internal ledger; scope and limit are prepared or cast.
		// 1. More than one credit for the same order.
		$dupes = $wpdb->get_results( "SELECT order_id, COUNT(*) AS n FROM {$table} WHERE reason = 'order_complete' AND order_id IS NOT NULL{$scope} GROUP BY order_id HAVING n > 1 LIMIT {$limit}" );
		foreach ( (array) $dupes as $row ) {
			$report['anomalies'][] = array( 'type' => 'duplicate_credit', 'order_id' => (int) $row->order_id, 'detail' => $row->n . ' abonos por compra' );
		}

		// 2. Per-order net against what the refund rule expects.
		$orders = $wpdb->get_results( "SELECT order_id, user_id, SUM(delta) AS net, SUM(CASE WHEN reason = 'order_complete' THEN delta ELSE 0 END) AS awarded FROM {$table} WHERE order_id IS NOT NULL AND reason IN ('order_complete','order_refund','order_reconcile'){$scope} GROUP BY order_id, user_id ORDER BY MAX(id) DESC LIMIT {$limit}" );
		foreach ( (array) $orders as $row ) {
			$report['checked']['orders']++;
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $row->order_id ) : null;
			if ( ! $order ) {
				$report['anomalies'][] = array( 'type' => 'order_missing', 'order_id' => (int) $row->order_id, 'detail' => 'El pedido ya no existe y conserva ' . (int) $row->net . ' puntos' );
				continue;
			}
			$awarded = (int) $row->awarded;
			$total   = (float) $order->get_total();
			$target  = ( $awarded > 0 && $total > 0 ) ? (int) floor( $awarded * max( 0, $total - (float) $order->get_total_refunded() ) / $total ) : 0;
			if ( ! bsc_bp_order_is_awardable( $order ) ) {
				$target = 0;
			}
			if ( (int) $row->net !== $target ) {
				$report['anomalies'][] = array( 'type' => 'order_net_mismatch', 'order_id' => (int) $row->order_id, 'detail' => 'Libro: ' . (int) $row->net . ', esperado: ' . $target . ' (estado ' . $order->get_status() . ')' );
			}
			$meta = (int) $order->get_meta( '_bsc_bp_points_awarded', true );
			if ( $awarded > 0 && $meta !== $awarded ) {
				$report['anomalies'][] = array( 'type' => 'order_meta_mismatch', 'order_id' => (int) $row->order_id, 'detail' => 'El pedido anota ' . $meta . ' y el libro ' . $awarded );
			}
		}

		// 3. Balance stored for the user against the ledger sum.
		$users = $wpdb->get_results( "SELECT user_id, SUM(delta) AS total FROM {$table} WHERE 1=1{$scope} GROUP BY user_id ORDER BY MAX(id) DESC LIMIT {$limit}" );
		foreach ( (array) $users as $row ) {
			$report['checked']['users']++;
			$stored = bsc_bp_get_balance( (int) $row->user_id );
			if ( $stored !== (int) $row->total ) {
				$report['anomalies'][] = array( 'type' => 'balance_mismatch', 'user_id' => (int) $row->user_id, 'detail' => 'Saldo ' . $stored . ', libro ' . (int) $row->total );
			}
		}

		// 4. Redemptions: every debit has a published coupon and every coupon has one debit.
		$redeems = $wpdb->get_results( "SELECT id, user_id, delta, event_key FROM {$table} WHERE reason = 'redeem'{$scope} ORDER BY id DESC LIMIT {$limit}" );
		foreach ( (array) $redeems as $row ) {
			$report['checked']['coupons']++;
			$coupon_id = (int) str_replace( 'redeem:coupon:', '', (string) $row->event_key );
			$status    = $coupon_id ? get_post_status( $coupon_id ) : false;
			if ( 'publish' !== $status && 'trash' !== $status ) {
				$report['anomalies'][] = array( 'type' => 'debit_without_coupon', 'user_id' => (int) $row->user_id, 'detail' => 'Débito ' . (int) $row->id . ' sin cupón activo' );
			}
		}
		$coupons = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_bsc_bp_points_used' WHERE p.post_type = 'shop_coupon' AND p.post_status = 'publish' ORDER BY p.ID DESC LIMIT %d", $limit ) );
		foreach ( (array) $coupons as $coupon_id ) {
			$owner = (int) get_post_meta( (int) $coupon_id, '_bsc_bp_user_id', true );
			if ( $user_id && $owner !== $user_id ) {
				continue;
			}
			$found = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE event_key = %s AND reason = 'redeem'", 'redeem:coupon:' . (int) $coupon_id ) );
			if ( 1 !== $found ) {
				$report['anomalies'][] = array( 'type' => 'coupon_without_debit', 'user_id' => $owner, 'detail' => 'Cupón ' . (int) $coupon_id . ' con ' . $found . ' débitos' );
			}
		}
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return $report;
	}
}

if ( ! function_exists( 'bsc_bp_render_reconciliation_panel' ) ) {
	/** Admin panel: runs the read-only report only when asked (nonce-protected link). */
	function bsc_bp_render_reconciliation_panel(): void {
		$url = wp_nonce_url( add_query_arg( array( 'page' => 'bsc-bubble-points', 'bp_check' => 1 ), admin_url( 'admin.php' ) ), 'bsc_bp_check' );
		echo '<section class="bsc-admin-panel bsc-bp-admin__section"><h2 class="bsc-admin-panel__title">Conciliación de movimientos</h2>';
		echo '<p class="bsc-admin-panel__description">Revisión de solo lectura: un abono por compra, ajuste proporcional en devoluciones y anulaciones, saldos iguales al libro y un débito por cada cupón. No modifica nada.</p>';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified below.
		if ( isset( $_GET['bp_check'] ) && check_admin_referer( 'bsc_bp_check' ) ) {
			$report = bsc_bp_reconciliation_report( array( 'limit' => 500 ) );
			printf( '<p>Revisados: %d pedidos, %d clientes, %d canjes.</p>', (int) $report['checked']['orders'], (int) $report['checked']['users'], (int) $report['checked']['coupons'] );
			if ( ! $report['anomalies'] ) {
				echo '<p><strong>Sin diferencias.</strong></p>';
			} else {
				echo '<table class="wp-list-table widefat striped"><thead><tr><th>Tipo</th><th>Pedido</th><th>Cliente</th><th>Detalle</th></tr></thead><tbody>';
				foreach ( $report['anomalies'] as $item ) {
					printf(
						'<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
						esc_html( (string) $item['type'] ),
						esc_html( isset( $item['order_id'] ) ? '#' . $item['order_id'] : '' ),
						esc_html( isset( $item['user_id'] ) ? '#' . $item['user_id'] : '' ),
						esc_html( (string) $item['detail'] )
					);
				}
				echo '</tbody></table>';
			}
		}
		echo '<p><a class="button" href="' . esc_url( $url ) . '">Revisar movimientos</a></p>';
		if ( function_exists( 'bsc_bp_render_aggregate_metrics' ) ) {
			bsc_bp_render_aggregate_metrics();
		}
		echo '</section>';
	}
}
