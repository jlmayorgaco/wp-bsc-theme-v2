<?php
/** Shared report definitions and bounded, aggregate-only WooCommerce queries.
 *
 * @package BSC
 */

namespace BSC\MCP;

defined( 'ABSPATH' ) || exit;

/** Aggregate WooCommerce data for both transports. */
final class Reports {
	private const PAGE_SIZE = 50;
	private const MAX_ROWS  = 3000;
	private const CACHE_TTL = 60;

	/** This is the complete allowlist for both transports. */
	public const DESCRIPTIONS = array(
		'status'    => 'Fecha local, zona horaria, moneda y disponibilidad de métricas de BSC. Consultar antes de calcular fechas relativas.',
		'sales'     => 'Cobros verificados por fecha de pago y devoluciones por fecha de devolución. Totales, neto, ticket medio, canales y días. Fechas locales inclusivas, máximo 93 días.',
		'orders'    => 'Pedidos por fecha de creación, agrupados por estado actual y canal. Incluye estados de Wompi. Fechas locales inclusivas, máximo 93 días.',
		'products'  => 'Productos publicados más vendidos por unidades de pedidos pagados, antes de devoluciones. Importes de líneas sin envío ni impuestos. Fechas locales inclusivas, máximo 93 días.',
		'inventory' => 'Inventario actual de productos publicados sin talleres. Totales globales y páginas de 50 productos, con bodega y tienda. Bajo significa entre una y cinco unidades. Sigue next_page para completar el listado.',
		'carts'     => 'Conteos actuales de carritos conservados por BSC. Las categorías pueden solaparse. No es una serie histórica.',
	);

	/**
	 * Describe the accepted filters for both transports.
	 *
	 * @param string $name Report key.
	 */
	public static function schema( string $name ): array {
		$date  = array(
			'type'        => 'string',
			'format'      => 'date',
			'description' => 'AAAA-MM-DD en la zona horaria de la tienda.',
		);
		$range = in_array( $name, array( 'sales', 'orders', 'products' ), true );
		$props = $range ? array(
			'from' => $date,
			'to'   => $date,
		) : array();
		if ( 'products' === $name ) {
			$props['limit'] = array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 50,
				'default' => 10,
			);
		} elseif ( 'inventory' === $name ) {
			$props['page']  = array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 60,
				'default' => 1,
			);
			$props['state'] = array(
				'type'    => 'string',
				'enum'    => array( 'all', 'out', 'low', 'available', 'untracked' ),
				'default' => 'all',
			);
		}
		return array(
			'type'                 => 'object',
			'properties'           => (object) $props,
			'required'             => $range ? array( 'from', 'to' ) : array(),
			'additionalProperties' => false,
		);
	}

	/**
	 * Reject unknown fields and invalid dates before any query.
	 *
	 * @param string $name Report key.
	 * @param array  $input Request fields.
	 * @param bool   $query Allow integer strings in query parameters.
	 * @throws \InvalidArgumentException On unsupported input.
	 */
	private static function validate( string $name, array $input, bool $query ): array {
		$schema = self::schema( $name );
		$props  = (array) $schema['properties'];
		if ( array_diff_key( $input, $props ) || array_diff( $schema['required'], array_keys( $input ) ) ) {
			throw new \InvalidArgumentException();
		}
		$args = array();
		foreach ( $props as $key => $rule ) {
			$v = array_key_exists( $key, $input ) ? $input[ $key ] : $rule['default'];
			if ( 'integer' === $rule['type'] ) {
				if ( $query && is_string( $v ) && preg_match( '/^[1-9][0-9]?$/D', $v ) ) {
					$v = (int) $v;
				}
				if ( ! is_int( $v ) || $v < $rule['minimum'] || $v > $rule['maximum'] ) {
					throw new \InvalidArgumentException();
				}
			} elseif ( ! is_string( $v ) || ( isset( $rule['enum'] ) && ! in_array( $v, $rule['enum'], true ) ) ) {
				throw new \InvalidArgumentException();
			} elseif ( isset( $rule['format'] ) && ( ! preg_match( '/^(20[0-9]{2})-([0-9]{2})-([0-9]{2})$/D', $v, $parts )
				|| ! checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ) ) {
				throw new \InvalidArgumentException();
			}
			$args[ $key ] = $v;
		}
		if ( isset( $args['from'] ) ) {
			$start = new \DateTimeImmutable( $args['from'], wp_timezone() );
			$end   = new \DateTimeImmutable( $args['to'], wp_timezone() );
			if ( $end < $start || $end > $start->modify( '+92 days' ) ) {
				throw new \InvalidArgumentException();
			}
		}
		return $args;
	}

	/**
	 * Resolve a report from a short-lived snapshot or the store.
	 *
	 * @param string $name Report key.
	 * @param array  $input Request fields.
	 * @param bool   $query Whether the input came from the query string.
	 * @throws \InvalidArgumentException For an unknown report.
	 * @throws \RuntimeException If WooCommerce is unavailable.
	 */
	public static function run( string $name, array $input, bool $query = false ): array {
		if ( ! isset( self::DESCRIPTIONS[ $name ] ) ) {
			throw new \InvalidArgumentException();
		}
		$args = self::validate( $name, $input, $query );
		if ( ! function_exists( 'wc_get_orders' ) || ! function_exists( 'wc_get_products' ) ) {
			throw new \RuntimeException();
		}
		$now  = current_datetime();
		$meta = array(
			'generated_at' => $now->format( DATE_ATOM ),
			'timezone'     => wp_timezone_string(),
			'currency'     => get_woocommerce_currency(),
		);
		if ( 'status' === $name ) {
			return $meta + array(
				'version'       => VERSION,
				'read_only'     => true,
				'cache_seconds' => self::CACHE_TTL,
				'dual_stock'    => self::dual_stock(),
				'carts'         => function_exists( 'bsc_metrics_get_abandoned_cart_snapshot' ),
				'payment_rule'  => function_exists( 'bsc_analytics_order_is_paid' ) ? 'theme' : 'plugin',
			);
		}

		// Page and limit only affect presentation. Keep a single catalog snapshot.
		$period = array_intersect_key(
			$args,
			array(
				'from' => true,
				'to'   => true,
			)
		);
		$key    = 'bsc_mcp_' . md5( wp_json_encode( array( VERSION, $name, $period, $meta['timezone'], $meta['currency'] ) ) );
		$data   = get_transient( $key );
		if ( false === $data ) {
			$range = $period ? $args['from'] . '...' . $args['to'] : '';
			$data  = $meta + $period + match ( $name ) {
				'sales'     => self::sales( $range ),
				'orders'    => self::orders( $range ),
				'products'  => self::products( $range ),
				'inventory' => self::inventory(),
				'carts'     => self::carts(),
			};
			set_transient( $key, $data, self::CACHE_TTL );
		}
		if ( 'inventory' === $name ) {
			$state             = $args['state'];
			$page              = $args['page'];
			$rows              = array_filter( $data['items'], static fn( $row ) => 'all' === $state || $row['state'] === $state );
			$data['matched']   = count( $rows );
			$data['page']      = $page;
			$data['next_page'] = count( $rows ) > $page * self::PAGE_SIZE ? $page + 1 : null;
			$data['items']     = array_slice( $rows, ( $page - 1 ) * self::PAGE_SIZE, self::PAGE_SIZE );
		} elseif ( 'products' === $name ) {
			$data['items'] = array_slice( $data['items'], 0, $args['limit'] );
		}
		return $data;
	}

	/**
	 * Page through WooCommerce CRUD on HPOS and legacy storage.
	 *
	 * @param string $range Inclusive date range.
	 * @param string $field WooCommerce date field.
	 * @param string $type Order or refund.
	 * @throws \RuntimeException On an invalid response.
	 * @throws \OverflowException To avoid returning partial totals.
	 */
	private static function records( string $range, string $field, string $type = 'shop_order' ): iterable {
		$count = 0;
		$page  = 1;
		do {
			$rows = wc_get_orders(
				array(
					'type'    => $type,
					$field    => $range,
					'limit'   => 100,
					'paged'   => $page++,
					'orderby' => 'ID',
					'order'   => 'ASC',
				)
			);
			if ( ! is_array( $rows ) ) {
				throw new \RuntimeException();
			}
			foreach ( $rows as $row ) {
				if ( ++$count > self::MAX_ROWS ) {
					throw new \OverflowException();
				}
				if ( 'shop_order' === $type && ( $row->has_status( 'checkout-draft' ) || 'test' === $row->get_meta( '_bsc_wompi_approved_environment', true ) ) ) {
					continue;
				}
				yield $row;
			}
			$more = 100 === count( $rows );
		} while ( $more );
	}

	/**
	 * Recognize both BSC payment gateway IDs.
	 *
	 * @param \WC_Order $order Source order.
	 */
	private static function wompi( \WC_Order $order ): bool {
		$id = $order->get_payment_method();
		return function_exists( 'bsc_is_wompi_gateway_id' ) ? bsc_is_wompi_gateway_id( $id ) : in_array( $id, array( 'wompi', 'wompi_wwp' ), true );
	}

	/**
	 * Use BSC payment verification rules, including on older themes.
	 *
	 * @param \WC_Order $order Source order.
	 */
	private static function paid( \WC_Order $order ): bool {
		if ( function_exists( 'bsc_analytics_order_is_paid' ) ) {
			return bsc_analytics_order_is_paid( $order );
		}
		if ( ! $order->get_date_paid() || (float) $order->get_total() <= 0 || 'shop_order' !== $order->get_type()
			|| 'test' === $order->get_meta( '_bsc_wompi_approved_environment', true )
			|| 'voided' === $order->get_meta( '_bsc_payment_review_required', true ) ) {
			return false;
		}
		$tx = $order->get_transaction_id();
		if ( self::wompi( $order ) ) {
			return '' !== $tx && $tx === (string) $order->get_meta( '_bsc_wompi_approved_id', true );
		}
		return ( 'cod' !== $order->get_payment_method() || '' !== $tx )
			&& ( $order->is_paid() || $order->has_status( array( 'preparing', 'shipped', 'refunded' ) ) );
	}

	/**
	 * Separate physical sales from web checkout and other sources.
	 *
	 * @param \WC_Order $order Source order.
	 */
	private static function channel( \WC_Order $order ): string {
		if ( $order->get_meta( '_bsc_is_showroom_sale', true ) ) {
			return 'showroom';
		}
		$web = function_exists( 'bsc_analytics_is_checkout_order' ) ? bsc_analytics_is_checkout_order( $order )
			: in_array( $order->get_created_via(), array( 'checkout', 'store-api' ), true ) || $order->get_meta( '_bsc_metrics_purchase_recorded', true );
		return $web ? 'web' : 'other';
	}

	/**
	 * Add one movement to a total, excluding refunds from the average ticket.
	 *
	 * @param array $bucket Aggregate to update.
	 * @param bool  $refund Whether the event is a refund.
	 * @param float $amount Positive amount in the store currency.
	 */
	private static function add_amount( array &$bucket, bool $refund, float $amount ): void {
		$bucket        += array(
			'paid_orders'    => 0,
			'gross'          => 0.0,
			'refunds'        => 0.0,
			'net'            => 0.0,
			'average_ticket' => null,
		);
		$decimals       = wc_get_price_decimals();
		$key            = $refund ? 'refunds' : 'gross';
		$bucket[ $key ] = round( $bucket[ $key ] + $amount, $decimals );
		$bucket['net']  = round( $bucket['gross'] - $bucket['refunds'], $decimals );
		if ( ! $refund ) {
			++$bucket['paid_orders'];
			$bucket['average_ticket'] = round( $bucket['gross'] / $bucket['paid_orders'], $decimals );
		}
	}

	/**
	 * Group payments and refunds on their respective dates.
	 *
	 * @param string $range Inclusive date range.
	 */
	private static function sales( string $range ): array {
		$total = array();
		self::add_amount( $total, true, 0.0 );
		$days     = array();
		$channels = array();
		$excluded = array(
			'unverified'     => 0,
			'other_currency' => 0,
		);
		foreach ( array(
			'shop_order'        => 'date_paid',
			'shop_order_refund' => 'date_created',
		) as $type => $field ) {
			$refund = 'shop_order_refund' === $type;
			foreach ( self::records( $range, $field, $type ) as $event ) {
				$order = $refund ? wc_get_order( $event->get_parent_id() ) : $event;
				if ( ! $order instanceof \WC_Order || ! self::paid( $order ) ) {
					++$excluded['unverified'];
					continue;
				}
				if ( get_woocommerce_currency() !== $order->get_currency() ) {
					++$excluded['other_currency'];
					continue;
				}
				$date               = $refund ? $event->get_date_created() : $order->get_date_paid();
				$day                = wp_date( 'Y-m-d', $date->getTimestamp() );
				$via                = self::channel( $order );
				$sum                = (float) ( $refund ? $event->get_amount() : $order->get_total() );
				$days[ $day ]     ??= array();
				$channels[ $via ] ??= array();
				self::add_amount( $total, $refund, $sum );
				self::add_amount( $days[ $day ], $refund, $sum );
				self::add_amount( $channels[ $via ], $refund, $sum );
			}
		}
		ksort( $days );
		return compact( 'total', 'days', 'channels', 'excluded' );
	}

	/**
	 * Summarize current states for orders created during a period.
	 *
	 * @param string $range Inclusive date range.
	 */
	private static function orders( string $range ): array {
		$total    = 0;
		$statuses = array();
		$channels = array();
		$wompi    = array();
		foreach ( self::records( $range, 'date_created' ) as $order ) {
			++$total;
			$status              = $order->get_status();
			$via                 = self::channel( $order );
			$statuses[ $status ] = 1 + ( $statuses[ $status ] ?? 0 );
			$channels[ $via ]    = 1 + ( $channels[ $via ] ?? 0 );
			if ( self::wompi( $order ) ) {
				$state = match ( true ) {
					self::paid( $order ) => 'paid',
					'voided' === $order->get_meta( '_bsc_payment_review_required', true ) => 'review',
					'cancelled' === $status && 'yes' === $order->get_meta( '_bsc_wompi_timed_out', true ) => 'expired',
					in_array( $status, array( 'cancelled', 'failed' ), true ) => $status,
					in_array( $status, array( 'on-hold', 'pending' ), true ) => 'pending',
					default => 'review',
				};
				$wompi[ $state ] = 1 + ( $wompi[ $state ] ?? 0 );
			}
		}
		return compact( 'total', 'statuses', 'channels', 'wompi' );
	}

	/**
	 * Rank paid units per product, before returns.
	 *
	 * @param string $range Inclusive date range.
	 */
	private static function products( string $range ): array {
		$items = array();
		foreach ( self::records( $range, 'date_paid' ) as $order ) {
			if ( ! self::paid( $order ) || $order->get_currency() !== get_woocommerce_currency() ) {
				continue;
			}
			foreach ( $order->get_items() as $line ) {
				$id = (int) $line->get_product_id();
				if ( ! $id || 'publish' !== get_post_status( $id ) || 'product' !== get_post_type( $id ) ) {
					continue;
				}
				// Never return a custom order line label, notes or arbitrary metadata.
				$items[ $id ]              ??= array(
					'id'         => $id,
					'name'       => self::label( get_post_field( 'post_title', $id, 'raw' ) ),
					'units'      => 0,
					'line_sales' => 0.0,
				);
				$items[ $id ]['units']      += (int) $line->get_quantity();
				$items[ $id ]['line_sales'] += (float) $line->get_total();
			}
		}
		usort( $items, static fn( $a, $b ) => $b['units'] === $a['units'] ? $a['id'] <=> $b['id'] : $b['units'] <=> $a['units'] );
		return array( 'items' => $items );
	}

	/**
	 * Limit catalog label size in tool results.
	 *
	 * @param string $text Catalog label.
	 */
	private static function label( string $text ): string {
		return wp_html_excerpt( wp_strip_all_tags( $text, true ), 150 );
	}

	/** Check for BSC location-aware stock helpers. */
	private static function dual_stock(): bool {
		return is_callable( array( 'BSC_Stock', 'has_dual_stock' ) ) && is_callable( array( 'BSC_Stock', 'get_stock' ) );
	}

	/**
	 * Read published products in bounded pages.
	 *
	 * @throws \RuntimeException On an invalid catalog response.
	 * @throws \OverflowException When the catalog exceeds the scan limit.
	 */
	private static function inventory(): array {
		$items  = array();
		$counts = array(
			'out'       => 0,
			'low'       => 0,
			'available' => 0,
			'untracked' => 0,
		);
		$page   = 1;
		do {
			$rows = wc_get_products(
				array(
					'status'  => 'publish',
					'limit'   => 100,
					'page'    => $page++,
					'orderby' => 'ID',
					'order'   => 'ASC',
				)
			);
			if ( ! is_array( $rows ) ) {
				throw new \RuntimeException();
			}
			foreach ( $rows as $product ) {
				if ( $product->get_meta( '_bsc_workshop_id' ) ) {
					continue;
				}
				if ( count( $items ) >= self::MAX_ROWS ) {
					throw new \OverflowException();
				}
				$id    = $product->get_id();
				$stock = self::dual_stock() && \BSC_Stock::has_dual_stock( $id ) ? \BSC_Stock::get_stock( $id ) : null;
				$qty   = $stock ? max( 0, $stock['bodega'] ) + max( 0, $stock['tienda'] ) : $product->get_stock_quantity();
				$state = match ( true ) {
					null === $qty => $product->is_in_stock() ? 'untracked' : 'out',
					$qty <= 0 => 'out',
					$qty <= 5 => 'low',
					default => 'available',
				};
				++$counts[ $state ];
				$items[] = array(
					'id'       => $id,
					'name'     => self::label( $product->get_name() ),
					'sku'      => self::label( $product->get_sku() ),
					'price'    => '' === $product->get_price() ? null : (float) $product->get_price(),
					'bodega'   => $stock['bodega'] ?? null,
					'tienda'   => $stock['tienda'] ?? null,
					'quantity' => $qty,
					'state'    => $state,
				);
			}
			$more = 100 === count( $rows );
		} while ( $more );
		return compact( 'counts', 'items' );
	}

	/**
	 * Expose only four counters, never a cart record.
	 *
	 * @throws \RuntimeException If the BSC snapshot helper is unavailable.
	 */
	private static function carts(): array {
		if ( ! function_exists( 'bsc_metrics_get_abandoned_cart_snapshot' ) ) {
			throw new \RuntimeException();
		}
		$snapshot = bsc_metrics_get_abandoned_cart_snapshot();
		$counts   = array();
		foreach ( array( 'active', 'reminded', 'recovered', 'converted' ) as $key ) {
			$counts[ $key ] = (int) $snapshot[ $key ];
		}
		return array( 'counts' => $counts );
	}
}
