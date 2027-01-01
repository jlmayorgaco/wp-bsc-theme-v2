<?php
/**
 * LOG-04: cierre del caso de devolución de un pedido.
 *
 * Cerrar es explícito (un administrador o código que lo llame); nada se cierra solo.
 * Al cerrar: se vuelve a conciliar el crédito comercial (Bubble Points) contra lo reembolsado,
 * se revisa la conciliación y se guarda una foto de auditoría en el pedido más una nota privada.
 * Repetir el cierre no cambia nada. No crea reembolsos, no mueve stock, no envía correos.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class BSC_Return_Case {
	public const META   = '_bsc_return_case';
	public const ACTION = 'bsc_close_return_case';

	public static function init(): void {
		add_filter( 'woocommerce_order_actions', array( __CLASS__, 'order_action' ), 20, 2 );
		add_action( 'woocommerce_order_action_' . self::ACTION, array( __CLASS__, 'run_order_action' ) );
	}

	/** @return array|null Foto de auditoría guardada, o null si el caso no está cerrado. */
	public static function get( WC_Order $order ): ?array {
		$case = $order->get_meta( self::META, true );
		return is_array( $case ) && 'closed' === ( $case['status'] ?? '' ) ? $case : null;
	}

	/**
	 * Cierra el caso. Idempotente: si ya estaba cerrado devuelve la foto existente.
	 *
	 * @param int   $order_id Pedido con al menos un reembolso.
	 * @param array $args     reason (texto corto), actor (ID de usuario; por defecto el actual).
	 * @return array|WP_Error Foto de auditoría.
	 */
	public static function close( int $order_id, array $args = array() ) {
		return BSC_DB_Lock::run( 'return-case:' . $order_id, static function () use ( $order_id, $args ) {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order || $order instanceof WC_Order_Refund ) {
				return new WP_Error( 'return_case_order', 'Pedido no encontrado.' );
			}
			$existing = self::get( $order );
			if ( $existing ) {
				return $existing;
			}
			$refunds = $order->get_refunds();
			if ( ! $refunds ) {
				return new WP_Error( 'return_case_no_refund', 'El pedido no tiene reembolsos: no hay devolución que cerrar.' );
			}

			// Revertir el crédito comercial antes de cerrar: el libro de puntos debe reflejar lo reembolsado.
			if ( function_exists( 'bsc_bp_reconcile_order_points' ) ) {
				$points = bsc_bp_reconcile_order_points( $order_id, false );
				if ( is_wp_error( $points ) || ( is_array( $points ) && empty( $points['ok'] ) ) ) {
					return new WP_Error( 'return_case_points', 'No se pudo revertir el crédito de Bubble Points; el caso sigue abierto.' );
				}
			}

			$order    = wc_get_order( $order_id );
			$findings = class_exists( 'BSC_Returns_Reconciliation' ) ? BSC_Returns_Reconciliation::analyze_order( $order ) : array();
			$codes    = class_exists( 'BSC_Returns_Reconciliation' ) ? BSC_Returns_Reconciliation::codes() : array();
			$blocking = array_values( array_unique( array_filter(
				wp_list_pluck( $findings, 'code' ),
				static fn( $code ) => 'error' === ( $codes[ $code ][1] ?? '' )
			) ) );
			if ( $blocking ) {
				return new WP_Error( 'return_case_findings', 'La devolución no cuadra; corrige antes de cerrar: ' . implode( ', ', $blocking ) . '.', $blocking );
			}

			$restored = 0;
			$damaged  = 0;
			foreach ( $order->get_items() as $item ) {
				if ( $item instanceof WC_Order_Item_Product ) {
					$item->read_meta_data( true );
					$restored += (int) $item->get_meta( '_bsc_stock_restored_bodega', true ) + (int) $item->get_meta( '_bsc_stock_restored_tienda', true );
					$damaged  += array_sum( array_map( 'intval', (array) $item->get_meta( '_bsc_return_damaged', true ) ) );
				}
			}
			$case = array(
				'status'       => 'closed',
				'closed_at'    => gmdate( 'c' ),
				'closed_by'    => absint( $args['actor'] ?? get_current_user_id() ),
				'reason'       => sanitize_text_field( (string) ( $args['reason'] ?? '' ) ),
				'refund_ids'   => array_map( static fn( $r ) => (int) $r->get_id(), $refunds ),
				'refunded'     => (float) $order->get_total_refunded(),
				'order_total'  => (float) $order->get_total(),
				'restocked'    => $restored,
				'damaged'      => $damaged,
				'points_net'   => self::points_net( $order ),
				'review_codes' => array_values( array_unique( wp_list_pluck( $findings, 'code' ) ) ),
			);
			$order->update_meta_data( self::META, $case );
			$order->save();
			$order->add_order_note( sprintf(
				'Caso de devolución cerrado. Reembolsado %1$s de %2$s en %3$d reembolso(s); %4$d unidad(es) repuestas, %5$d dañada(s) fuera del disponible; Bubble Points netos del pedido: %6$s.%7$s',
				wc_format_decimal( $case['refunded'], 2 ),
				wc_format_decimal( $case['order_total'], 2 ),
				count( $case['refund_ids'] ),
				$restored,
				$damaged,
				null === $case['points_net'] ? 'n/a' : (string) $case['points_net'],
				$case['review_codes'] ? ' Revisado: ' . implode( ', ', $case['review_codes'] ) . '.' : ''
			), 0, false );
			return $case;
		} );
	}

	/** Neto del libro de puntos para el pedido, o null si no aplica. */
	private static function points_net( WC_Order $order ): ?int {
		global $wpdb;
		$user_id = (int) $order->get_user_id();
		if ( ! $user_id || ! function_exists( 'bsc_bp_table' ) ) {
			return null;
		}
		$table = bsc_bp_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Lectura puntual; nombre de tabla interno.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(delta),0) FROM {$table} WHERE user_id = %d AND order_id = %d AND reason IN ('order_complete', 'order_refund', 'order_reconcile')", $user_id, $order->get_id() ) );
	}

	public static function order_action( array $actions, $order = null ): array {
		if ( $order instanceof WC_Order && current_user_can( 'manage_woocommerce' ) && $order->get_refunds() && ! self::get( $order ) ) {
			$actions[ self::ACTION ] = 'Cerrar caso de devolución';
		}
		return $actions;
	}

	public static function run_order_action( WC_Order $order ): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$result = self::close( (int) $order->get_id() );
		if ( is_wp_error( $result ) ) {
			$order->add_order_note( 'No se cerró el caso de devolución: ' . $result->get_error_message(), 0, false );
		}
	}
}
BSC_Return_Case::init();
