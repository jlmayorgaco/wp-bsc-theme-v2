<?php
declare(strict_types=1);
namespace BSC\Warehouse;

/** BSC allocations have already reduced stock. Never subtract them a second time. */
final class Inventory {
	public static function holds( iterable $orders ): array {
		$out = [];
		foreach ( $orders as $order ) {
			foreach ( $order->get_items() as $id => $item ) {
				$sku = \BSC_Business_Economics::reference( (int) $item->get_product_id(),
					sanitize_key( $item->get_meta( '_bsc_product_variant_key' ) ), (int) $item->get_variation_id() );
				if ( 'encargo' === $item->get_meta( '_bsc_stock_source' ) ) {
					// Woo devuelve la cantidad reembolsada en negativo. Lo reembolsado ya no está pendiente.
					$open = max( 0, (int) $item->get_quantity() + (int) $order->get_qty_refunded_for_item( $id ) );
					$out[ $sku ]['backorders'] = ( $out[ $sku ]['backorders'] ?? 0 ) + $open;
				} elseif ( $order->has_status( [ 'pending', 'on-hold' ] ) && $item->get_meta( '_bsc_stock_allocated_at' )
					&& !$item->get_meta( '_bsc_stock_released' ) ) {
					foreach ( [ 'bodega', 'tienda' ] as $site ) {
						$allocated = (int) $item->get_meta( "_bsc_stock_{$site}_qty" );
						$restored = (int) $item->get_meta( '_bsc_stock_restored_' . $site );
						$out[ $sku ][ $site ] = ( $out[ $sku ][ $site ] ?? 0 ) + max( 0, $allocated - $restored );
					}
				}
			}
		}
		return $out;
	}

	public static function capture( Database $db ): int {
		global $wpdb;
		$now = time();
		$day = Contract::day( $now );
		$stock = \BSC_Business_Store::warehouse_inventory();
		$holds = self::holds( \BSC_Business_Store::records( [
			'type' => 'shop_order', 'status' => [ 'pending', 'on-hold', 'processing', 'preparing', 'abono-pendiente' ],
		] ) );
		if ( !$stock || $wpdb->last_error || Contract::day( time() ) !== $day ) {
			throw new \RuntimeException( 'inventario_incompleto' );
		}
		// Every captured SKU gets a slot so sources can tell a known zero from an unknown value.
		$signals = array_fill_keys( array_map( 'strval', array_keys( $stock ) ), [] );
		foreach ( bsc_metrics_get_store()['product_days'][ $day ] ?? [] as $product => $metrics ) {
			$signals[ 'P' . (int) $product ] = [ 'views' => $metrics['views'] ?? null ];
		}
		// Only accept non-identifying, already aggregated signals per SKU.
		$signals = apply_filters( 'bsc_dw_inventory_signals', $signals, $day );
		return self::save( $db, $now, $stock, $holds, $signals );
	}

	public static function save( Database $db, int $now, array $stock, array $holds, array $signals ): int {
		$day = Contract::day( $now );
		return $db->exclusive( static function () use ( $db, $day, $now, $stock, $holds, $signals ) {
			return $db->transaction( static function () use ( $db, $day, $now, $stock, $holds, $signals ) {
				if ( $db->query( 'SELECT 1 FROM dw_stock WHERE business_day=? LIMIT 1', [ $day ] )->fetchColumn() ) {
					return 0;
				}
				$n = 0;
				foreach ( $stock as $sku => $row ) {
					$locations = [ 'bodega' => $row['warehouse'], 'tienda' => $row['store'] ];
					if ( null === $row['warehouse'] && null === $row['store'] ) {
						$locations = [ 'woo' => $row['stock'] ];
					}
					$info = $signals[ $sku ] ?? [];
					if ( isset( $info['batch'] ) && !preg_match( '/^[a-z0-9_-]{1,64}$/iD', $info['batch'] ) ) {
						throw new \RuntimeException( 'lote_invalido' );
					}
					foreach ( [ 'views', 'unavailable_requests' ] as $counter ) {
						if ( isset( $info[ $counter ] ) && ( !is_int( $info[ $counter ] ) || $info[ $counter ] < 0 ) ) {
							throw new \RuntimeException( 'senal_invalida' );
						}
					}
					foreach ( $locations as $site => $available ) {
						$reserved = 'woo' === $site ? null : ( $holds[ $sku ][ $site ] ?? 0 );
						if ( $available < 0 || $reserved < 0 ) {
							throw new \RuntimeException( 'inventario_negativo' );
						}
						$db->insert( 'dw_stock', [
							'business_day' => $day, 'sku' => $sku, 'location' => $site,
							'available' => $available, 'reserved' => $reserved,
							'captured_utc' => gmdate( 'Y-m-d H:i:s', $now ),
						] );
						++$n;
					}
					// SKU-level metrics have no physical location. Keep them out of site totals.
					$db->insert( 'dw_stock', [
						'business_day' => $day, 'sku' => $sku, 'location' => 'signal',
						'backorders' => $holds[ $sku ]['backorders'] ?? 0,
						'views' => $info['views'] ?? null, 'unavailable_requests' => $info['unavailable_requests'] ?? null,
						'batch' => $info['batch'] ?? null, 'expiry' => isset( $info['expiry'] ) ? Inputs::date( $info['expiry'] ) : null,
						'captured_utc' => gmdate( 'Y-m-d H:i:s', $now ),
					] );
				}
				return $n;
			} );
		} );
	}
}
