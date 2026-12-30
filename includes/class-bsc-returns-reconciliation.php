<?php
/**
 * LOG-04: conciliación de solo lectura entre reembolsos de WooCommerce, inventario devuelto,
 * Bubble Points y estado del pedido. No crea reembolsos, no mueve stock ni llama a Wompi.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BSC_Returns_Reconciliation {
	public const DUPLICATE_WINDOW = 600;

	/** Códigos de hallazgo => array( etiqueta, severidad ). */
	public static function codes(): array {
		return array(
			'reembolso_sin_reposicion' => array( 'Reembolso de artículo sin stock devuelto (confirmar si estaba dañado)', 'revisar' ),
			'reposicion_sin_reembolso' => array( 'Stock devuelto sin un reembolso que lo respalde', 'error' ),
			'reposicion_excede'        => array( 'Stock devuelto mayor que la cantidad reembolsada', 'error' ),
			'reembolso_duplicado'      => array( 'Posible reembolso duplicado (mismo monto y artículos en minutos)', 'error' ),
			'reembolso_excede_total'   => array( 'Total reembolsado mayor que el total del pedido', 'error' ),
			'estado_incoherente'       => array( 'Estado del pedido no coincide con lo reembolsado', 'revisar' ),
			'puntos_desajustados'      => array( 'Bubble Points no coinciden con el saldo neto esperado tras el reembolso', 'error' ),
		);
	}

	/** Analiza un pedido. Devuelve la lista de hallazgos (código + detalle sin datos personales). */
	public static function analyze_order( WC_Order $order ): array {
		$findings = array();
		$refunds  = $order->get_refunds();
		if ( ! $refunds ) {
			return $findings;
		}
		$refund_ids = array();
		$by_item    = array();
		foreach ( $refunds as $refund ) {
			$refund_ids[] = (int) $refund->get_id();
			foreach ( $refund->get_items() as $line ) {
				$parent = (int) $line->get_meta( '_refunded_item_id', true );
				if ( $parent && abs( (int) $line->get_quantity() ) > 0 ) {
					$by_item[ $parent ][ (int) $refund->get_id() ] = abs( (int) $line->get_quantity() );
				}
			}
		}
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$item->read_meta_data( true );
			$allocated = $item->get_meta( '_bsc_stock_allocated_at', true );
			$managed   = $allocated && 'encargo' !== $item->get_meta( '_bsc_stock_source', true );
			$events    = array_filter( (array) $item->get_meta( '_bsc_stock_restore_events', true ), 'is_string' );
			$restored  = (int) $item->get_meta( '_bsc_stock_restored_bodega', true ) + (int) $item->get_meta( '_bsc_stock_restored_tienda', true );
			$item_id   = (int) $item->get_id();
			$refunded_qty = abs( (int) $order->get_qty_refunded_for_item( $item_id ) );
			foreach ( $by_item[ $item_id ] ?? array() as $rid => $qty ) {
				if ( $managed && ! $item->get_meta( '_bsc_stock_released', true ) && ! in_array( 'refund:' . $rid, $events, true ) ) {
					$findings[] = array( 'code' => 'reembolso_sin_reposicion', 'detail' => 'reembolso #' . $rid . ', artículo #' . $item_id );
				}
			}
			foreach ( $events as $event ) {
				if ( 0 === strpos( $event, 'refund:' ) && ! in_array( (int) substr( $event, 7 ), $refund_ids, true ) ) {
					$findings[] = array( 'code' => 'reposicion_sin_reembolso', 'detail' => $event . ', artículo #' . $item_id );
				}
			}
			if ( $managed && ! $item->get_meta( '_bsc_stock_released', true ) && $restored > $refunded_qty ) {
				$findings[] = array( 'code' => 'reposicion_excede', 'detail' => 'artículo #' . $item_id . ': devuelto ' . $restored . ', reembolsado ' . $refunded_qty );
			}
		}
		$seen = array();
		foreach ( $refunds as $refund ) {
			$lines = array();
			foreach ( $refund->get_items() as $line ) {
				$lines[] = (int) $line->get_meta( '_refunded_item_id', true ) . 'x' . (int) $line->get_quantity();
			}
			sort( $lines );
			$key = wc_format_decimal( $refund->get_amount(), 2 ) . '|' . implode( ',', $lines );
			$ts  = $refund->get_date_created() ? $refund->get_date_created()->getTimestamp() : 0;
			if ( isset( $seen[ $key ] ) && abs( $ts - $seen[ $key ] ) <= self::DUPLICATE_WINDOW ) {
				$findings[] = array( 'code' => 'reembolso_duplicado', 'detail' => 'reembolso #' . (int) $refund->get_id() );
			}
			$seen[ $key ] = $ts;
		}
		$total    = round( (float) $order->get_total(), 2 );
		$refunded = round( (float) $order->get_total_refunded(), 2 );
		if ( $refunded > $total + 0.009 ) {
			$findings[] = array( 'code' => 'reembolso_excede_total', 'detail' => 'reembolsado ' . $refunded . ' de ' . $total );
		}
		$status = $order->get_status();
		if ( $total > 0 && $refunded >= $total - 0.009 && ! in_array( $status, array( 'refunded', 'cancelled' ), true ) ) {
			$findings[] = array( 'code' => 'estado_incoherente', 'detail' => 'reembolso total con estado ' . $status );
		} elseif ( 'refunded' === $status && $refunded < $total - 0.009 ) {
			$findings[] = array( 'code' => 'estado_incoherente', 'detail' => 'estado reembolsado con reembolso parcial' );
		}
		$points = self::points_gap( $order );
		if ( null !== $points && 0 !== $points ) {
			$findings[] = array( 'code' => 'puntos_desajustados', 'detail' => 'diferencia de ' . $points . ' puntos' );
		}
		return $findings;
	}

	/** Diferencia entre el neto del libro de puntos y el esperado; null si no aplica o no se puede verificar. */
	private static function points_gap( WC_Order $order ): ?int {
		global $wpdb;
		$user_id = (int) $order->get_user_id();
		if ( ! $user_id || ! function_exists( 'bsc_bp_table' ) ) {
			return null;
		}
		$table = bsc_bp_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Read-only admin reconciliation; table name comes from the plugin helper.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT SUM(delta) AS net, SUM(CASE WHEN reason = 'order_complete' THEN delta ELSE 0 END) AS awarded FROM {$table} WHERE user_id = %d AND order_id = %d AND reason IN ('order_complete', 'order_refund', 'order_reconcile')", $user_id, $order->get_id() ) );
		$awarded = (int) ( $row->awarded ?? 0 );
		if ( $awarded <= 0 ) {
			return null;
		}
		$total  = (float) $order->get_total();
		$target = $total > 0 ? (int) floor( $awarded * max( 0, $total - (float) $order->get_total_refunded() ) / $total ) : 0;
		if ( function_exists( 'bsc_bp_order_is_awardable' ) && ! bsc_bp_order_is_awardable( $order ) ) {
			$target = 0;
		}
		return (int) $row->net - $target;
	}

	/** Pedidos con reembolsos creados en el rango. Devuelve filas agregadas, sin datos personales. */
	public static function scan( string $date_start, string $date_end, int $limit = 500 ): array {
		$refunds = wc_get_orders( array(
			'type'         => 'shop_order_refund',
			'limit'        => $limit,
			'date_created' => $date_start . '...' . $date_end,
			'return'       => 'objects',
		) );
		$order_ids = array();
		foreach ( $refunds as $refund ) {
			$order_ids[ (int) $refund->get_parent_id() ] = true;
		}
		$rows = array();
		foreach ( array_keys( $order_ids ) as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order ) {
				continue;
			}
			$rows[] = array(
				'order_id'  => $order_id,
				'number'    => $order->get_order_number(),
				'refunds'   => count( $order->get_refunds() ),
				'refunded'  => (float) $order->get_total_refunded(),
				'status'    => $order->get_status(),
				'findings'  => self::analyze_order( $order ),
			);
		}
		return $rows;
	}

	/** Totales por código para el CSV agregado. */
	public static function aggregate( array $rows ): array {
		$out = array();
		foreach ( self::codes() as $code => $meta ) {
			$out[ $code ] = array( 'label' => $meta[0], 'severity' => $meta[1], 'orders' => 0, 'amount' => 0.0 );
		}
		foreach ( $rows as $row ) {
			foreach ( array_unique( wp_list_pluck( $row['findings'], 'code' ) ) as $code ) {
				if ( isset( $out[ $code ] ) ) {
					++$out[ $code ]['orders'];
					$out[ $code ]['amount'] += $row['refunded'];
				}
			}
		}
		return $out;
	}
}
