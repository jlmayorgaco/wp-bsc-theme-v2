<?php
/**
 * BSC-13: grupo comparable para medir recuperaciones de carrito.
 *
 * Apagado de fábrica (`bsc_abandoned_cart_control_percent` = 0): sin porcentaje nada cambia.
 * Con porcentaje, esa fracción de las cuentas elegibles no recibe el recordatorio. La asignación es
 * estable por cuenta y el resultado se compara por grupo asignado, se haya podido enviar o no.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

function bsc_abandoned_cart_control_percent(): int {
	return max( 0, min( 50, (int) get_option( 'bsc_abandoned_cart_control_percent', 0 ) ) );
}

/** `control`, `treatment` o vacío si no hay medición encendida. */
function bsc_abandoned_cart_group( int $customer_id ): string {
	$percent = bsc_abandoned_cart_control_percent();
	if ( $percent < 1 || $customer_id < 1 ) {
		return '';
	}
	$bucket = hexdec( substr( hash_hmac( 'sha256', 'cart-control|' . $customer_id, wp_salt( 'auth' ) ), 0, 7 ) ) % 100;
	return $bucket < $percent ? 'control' : 'treatment';
}

/**
 * Compradores y ventas por grupo dentro de la ventana, solo con filas maduras y sin datos personales.
 * Los grupos menores que `$min_people` no muestran cifras. No calcula margen: el tema no conoce costos.
 *
 * Las filas se borran a los días de retención, así que el informe cubre ese periodo y no un histórico.
 *
 * @return array{window_days:int,comparable:bool,margin:null,groups:array<string,array<string,int|float|null>>}
 */
function bsc_abandoned_cart_experiment_report( int $window_days = 7, int $min_people = 5 ): array {
	$window_days = max( 1, min( 30, $window_days ) );
	$people      = array( 'treatment' => array(), 'control' => array() );
	foreach ( bsc_abandoned_cart_prune_rows( bsc_abandoned_cart_get_rows() ) as $row ) {
		$group    = (string) ( $row['group'] ?? '' );
		$customer = (int) ( $row['customer_id'] ?? 0 );
		$start    = (int) ( $row['group_at'] ?? 0 );
		if ( ! isset( $people[ $group ] ) || $customer < 1 || $start < 1 || $start + $window_days * DAY_IN_SECONDS > time() ) {
			continue;
		}
		$people[ $group ][ $customer ] = min( $start, $people[ $group ][ $customer ] ?? $start );
	}

	$groups     = array();
	$comparable = true;
	foreach ( $people as $group => $members ) {
		$buyers  = 0;
		$revenue = 0.0;
		foreach ( $members as $customer => $start ) {
			$orders = wc_get_orders(
				array(
					'customer_id'  => $customer,
					'status'       => array( 'processing', 'preparing', 'shipped', 'completed' ),
					'date_created' => $start . '...' . ( $start + $window_days * DAY_IN_SECONDS ),
					'limit'        => 20,
				)
			);
			$bought = false;
			foreach ( is_array( $orders ) ? $orders : array() as $order ) {
				$bought   = true;
				$revenue += (float) $order->get_total() - (float) $order->get_total_refunded();
			}
			$buyers += $bought ? 1 : 0;
		}
		$count             = count( $members );
		$enough            = $count >= max( 1, $min_people );
		$comparable        = $comparable && $enough;
		$groups[ $group ] = array(
			'people'             => $enough ? $count : null,
			'buyers'             => $enough ? $buyers : null,
			'purchase_rate'      => $enough ? round( 100 * $buyers / $count, 1 ) : null,
			'revenue_per_person' => $enough ? round( $revenue / $count, 2 ) : null,
		);
	}

	return array( 'window_days' => $window_days, 'comparable' => $comparable, 'margin' => null, 'groups' => $groups );
}
