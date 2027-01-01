<?php
declare(strict_types=1);
namespace BSC\Warehouse;

use BSC_Business_Economics;
use WC_Order;

/** Rebuild the current facts of one order, including each distinct Woo refund. */
final class Projector {
	public static function channel( WC_Order $order ): array {
		$via = $order->get_created_via();
		$origin = (string) ( $order->get_meta( '_bsc_sale_origin' ) ?: $order->get_meta( '_bsc_showroom_origin' ) );
		if ( 'bsc-whatsapp' === $via ) {
			$origin = 'whatsapp';
		}
		if ( !in_array( $origin, [ 'whatsapp', 'instagram', 'talleres', 'showroom', 'web', 'otro' ], true ) ) {
			$origin = 'unknown';
		}
		$channel = (string) $order->get_meta( '_bsc_sale_closure' );
		if ( $order->get_meta( '_bsc_is_showroom_sale' ) ) {
			$channel = 'showroom';
		} elseif ( 'bsc-whatsapp' === $via ) {
			$channel = 'chat';
		} elseif ( !in_array( $channel, [ 'chat', 'showroom', 'web', 'manual' ], true ) ) {
			$channel = bsc_analytics_is_checkout_order( $order ) ? 'web' : 'unknown';
		}
		// Acquisition on Instagram is not evidence that someone assisted the purchase.
		$declared = $order->get_meta( '_bsc_sale_assisted' );
		// A web checkout has no automatic signal; an operator review on the order prevails over "unknown".
		if ( 'web' === $channel ) {
			require_once dirname( __DIR__ ) . '/assistance.php';
			$review = \BSC_Business_Assistance::normalize( $order->get_meta( \BSC_Business_Assistance::META ) );
			if ( 'unknown' !== $review['type'] ) {
				$declared = 'assisted' === $review['type'] ? 'yes' : 'no';
			}
		}
		$assisted = in_array( $channel, [ 'chat', 'showroom' ], true ) || 'yes' === $declared
			? 1 : ( 'no' === $declared ? 0 : -1 );
		return compact( 'origin', 'channel', 'assisted' );
	}

	private static function method( string $value ): string {
		if ( bsc_is_wompi_gateway_id( $value ) ) {
			return 'wompi';
		}
		if ( in_array( $value, [ 'bacs', 'transferencia', 'transfer' ], true ) ) {
			return 'transferencia';
		}
		return in_array( $value, [ 'cod', 'efectivo', 'tarjeta', 'cheque', 'abono' ], true ) ? $value : 'unknown';
	}

	/** Split the first payment by actual tender. The order total must never be added on top of advances. */
	private static function payments( WC_Order $order, int $total, int $paid ): array {
		$time = (int) $order->get_meta( '_bsc_showroom_initial_paid_at' );
		if ( !$time || !$order->get_meta( '_bsc_is_showroom_sale' ) ) {
			return [ 'sale' => [ self::method( $order->get_payment_method() ), $total, $paid ] ];
		}
		$payments = [];
		$regular = Contract::cents( $order->get_meta( '_bsc_showroom_initial_paid' ) );
		foreach ( $order->get_items() as $id => $item ) {
			$amount = Contract::cents( $item->get_meta( '_bsc_showroom_deposit_amount' ) ?: 0 );
			if ( $amount > 0 ) {
				$payments[ 'item-' . $id ] = [ self::method( $item->get_meta( '_bsc_showroom_deposit_method' ) ), $amount, $time ];
				$regular -= $amount;
			}
		}
		if ( $regular < 0 ) {
			throw new \RuntimeException( 'abono_incoherente' );
		}
		if ( $regular ) {
			$payments['regular'] = [ self::method( $order->get_meta( '_bsc_showroom_regular_method' ) ), $regular, $time ];
		}
		$final = (array) $order->get_meta( '_bsc_showroom_final_payment' );
		if ( !empty( $final['amount'] ) ) {
			$payments['final'] = [ self::method( $final['method'] ), Contract::cents( $final['amount'] ), (int) $final['paid_at'] ];
		}
		return $payments;
	}

	private static function line( $item, int $id ): array {
		$sku = BSC_Business_Economics::reference( (int) $item->get_product_id(),
			sanitize_key( (string) $item->get_meta( '_bsc_product_variant_key' ) ), (int) $item->get_variation_id() );
		$net = Contract::cents( $item->get_total() );
		// Woo lee 0 si el producto se borró definitivamente; la línea conserva el ID guardado.
		$product = (int) $item->get_product_id() ?: (int) get_metadata( 'order_item', $id, '_product_id', true );
		$workshop = (int) $item->get_meta( '_bsc_workshop_id' );
		// -1 = sin clasificar: línea sin ningún ID de producto, o producto de taller sin la marca de entrada en la línea.
		if ( $workshop <= 0 && ( $product <= 0 || (int) get_post_meta( $product, '_bsc_workshop_id', true ) > 0 ) ) {
			$workshop = -1;
		}
		return [
			'line_id' => $id, 'original_id' => $id, 'sku' => $sku,
			'workshop' => $workshop,
			'qty' => (int) $item->get_quantity(), 'net' => $net,
			'discount' => Contract::cents( $item->get_subtotal() ) - $net,
		];
	}

	private static function charges( $wc, int $sign ): array {
		$fees = 0;
		foreach ( $wc->get_fees() as $fee ) {
			$fees += Contract::cents( $fee->get_total() );
		}
		return [
			$sign * abs( Contract::cents( $wc->get_shipping_total() ) ),
			$sign * abs( Contract::cents( $wc->get_total_tax() ) ),
			$sign < 0 ? -abs( $fees ) : $fees,
		];
	}

	/** Bank credits are keyed by installment. A transfer must have independent evidence. */
	public static function project( WC_Order $order, array $bank = [] ): array {
		$id = (int) $order->get_id();
		$events = [];
		$currency = $order->get_currency();
		$total = Contract::cents( $order->get_total() );
		$paid = $order->get_date_paid()?->getTimestamp() ?? 0;
		$exclude = static function ( string $reason ) use ( &$events, $total, $currency, $order, $paid ): array {
			$day = Contract::day( $paid ?: $order->get_date_created()->getTimestamp() );
			return [ 'events' => $events, 'excluded' => [ 'reason' => $reason, 'amount' => $total, 'currency' => $currency, 'business_day' => $day ] ];
		};
		if ( 'COP' !== $currency || $total <= 0 || $order->get_meta( '_bsc_dw_internal' ) ) {
			return $exclude( 'COP' !== $currency ? 'currency' : ( $total <= 0 ? 'free' : 'internal' ) );
		}
		$channel = self::channel( $order );
		$add = static function ( string $key, string $kind, int $at, string $method, int $amount, array $lines, array $charges, int $advance ) use ( &$events, $id, $currency, $channel ): void {
			$event_key = $id . ':' . $key;
			// Lo sin clasificar conserva su línea, pero su importe queda «Por asignar» e impide cerrar.
			$classified = array_filter( $lines, static fn( $line ) => $line['workshop'] >= 0 );
			$metrics = Contract::movement( $kind, $amount, $classified, $charges[0], $charges[1], $charges[2], $advance );
			if ( count( $classified ) !== count( $lines ) ) {
				$metrics['issues'] = 1;
			}
			Contract::verify( $metrics );
			$events[ $event_key ] = [
				'row' => compact( 'event_key', 'kind', 'method', 'currency' ) + $channel + [
					'order_id' => $id, 'business_day' => Contract::day( $at ), 'occurred_utc' => gmdate( 'Y-m-d H:i:s', $at ),
				] + $metrics,
				'lines' => $lines,
			];
		};

		$parts = self::payments( $order, $total, $paid );
		if ( $order->has_status( 'failed' ) && 'wompi' === ( $parts['sale'][0] ?? '' ) ) {
			return $exclude( $paid || $order->get_meta( '_bsc_wompi_approved_id' ) ? 'unverified' : 'unpaid' );
		}
		if ( isset( $parts['sale'] ) && !bsc_analytics_order_is_paid( $order ) ) {
			$unconfirmed = $bank || ( $paid && 'wompi' === $parts['sale'][0] && !$order->has_status( [ 'cancelled', 'failed' ] ) );
			return $exclude( $unconfirmed ? 'unverified' : 'unpaid' );
		}
		$advances = 0;
		$verified = 0;
		$missing = false;
		$method = self::method( $order->get_payment_method() );
		foreach ( $parts as $part => [ $tender, $amount, $when ] ) {
			if ( 'transferencia' === $tender ) {
				if ( !isset( $bank[ $part ] ) || (int) $bank[ $part ]['amount'] !== $amount ) {
					$missing = true;
					continue;
				}
				$when = strtotime( $bank[ $part ]['paid_utc'] . ' UTC' );
				$paid = 'sale' === $part ? $when : max( $paid, $when );
				unset( $bank[ $part ] );
			}
			if ( 'unknown' === $tender || $amount <= 0 || !$when ) {
				$missing = true;
				continue;
			}
			$verified += $amount;
			if ( 'sale' !== $part ) {
				$add( $part, 'deposit', $when, $tender, $amount, [], [ 0, 0, 0 ], $amount );
				$advances += $amount;
			}
		}
		if ( $bank || $missing || $verified !== $total || !bsc_analytics_order_is_paid( $order ) || $order->has_status( 'abono-pendiente' ) ) {
			return $exclude( $bank ? 'bank_conflict' : ( $missing ? 'unverified' : ( $advances ? 'pending_balance' : 'unpaid' ) ) );
		}
		$lines = [];
		foreach ( $order->get_items() as $key => $item ) {
			$lines[ $key ] = self::line( $item, (int) $key );
		}
		$add( 'sale', 'sale', $paid, $method, $total - $advances, $lines, self::charges( $order, 1 ), -$advances );
		foreach ( $order->get_refunds() as $refund ) {
			$amount = abs( Contract::cents( $refund->get_amount() ) );
			if ( !$amount ) {
				continue;
			}
			$returns = [];
			foreach ( $refund->get_items() as $key => $item ) {
				$original = (int) $item->get_meta( '_refunded_item_id' );
				if ( !isset( $lines[ $original ] ) ) {
					continue;
				}
				$line = $lines[ $original ];
				$line['line_id'] = (int) $key;
				$line['net'] = -abs( Contract::cents( $item->get_total() ) );
				$line['qty'] = -abs( (int) $item->get_quantity() );
				$line['discount'] = 0;
				$returns[ $key ] = $line;
			}
			$add( 'refund-' . $refund->get_id(), 'refund', $refund->get_date_created()->getTimestamp(),
				$method, -$amount, $returns, self::charges( $refund, -1 ), 0 );
		}
		return [ 'events' => $events, 'excluded' => null ];
	}
}
