<?php
/** Enlace de un pedido del chat. Solo lo materializa el transporte autorizado. */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use BSC\Chat\Domain\Sales\OrderLink;
use SensitiveParameter;

final class WompiCheckout {
	private static function keys(): ?array {
		$gateway = bsc_get_wompi_gateway();
		if ( ! $gateway || 'yes' !== $gateway->enabled || '' === bsc_wompi_event_secret() ) {
			return null;
		}
		$public = bsc_get_wompi_gateway_public_key( $gateway );
		$secret = bsc_get_wompi_gateway_integrity_key( $gateway );
		$env = bsc_wompi_environment();
		return str_starts_with( $public, 'pub_' . $env . '_' ) && str_starts_with( $secret, $env . '_integrity_' )
			? array( $public, $secret ) : null;
	}

	public static function ready(): bool {
		return null !== self::keys();
	}

	/** El webhook de la tienda exige el ID numérico de Woo como referencia. */
	public static function url( int $id, int $cents, int $expires, string $public, #[SensitiveParameter] string $secret ): string {
		if ( $id < 1 || $cents < 1 || $expires < 1 || '' === $public || '' === $secret ) {
			throw new \InvalidArgumentException( 'invalid_payment' );
		}
		$date = gmdate( 'Y-m-d\TH:i:s.000\Z', $expires );
		return 'https://checkout.wompi.co/p/?' . http_build_query(
			array(
				'public-key'          => $public,
				'currency'            => 'COP',
				'amount-in-cents'     => $cents,
				'reference'           => $id,
				'expiration-time'     => $date,
				'signature:integrity' => hash( 'sha256', $id . $cents . 'COP' . $date . $secret ),
			),
			'', '&', PHP_QUERY_RFC3986
		);
	}

	/** Valida el pedido antes de emitir o mostrar un enlace. */
	private static function eligible( $order, string $thread, int $generation, int $now ): bool {
		if ( ! $order instanceof \WC_Order || '' === $thread || $generation < 1 ||
			'bsc-whatsapp' !== $order->get_created_via() ||
			$thread !== $order->get_meta( OrderLink::MARK_THREAD ) || $generation !== (int) $order->get_meta( '_bsc_chat_generation' ) ||
			! in_array( $order->get_status(), array( 'pending', 'failed' ), true ) || ! $order->needs_payment() ||
			$order->get_date_paid() || $order->get_transaction_id() || 'wompi' !== $order->get_payment_method() || 'COP' !== $order->get_currency() ) {
			return false;
		}
		foreach ( array( '_bsc_wompi_pending_id', '_bsc_wompi_approved_id', '_bsc_payment_review_required', '_bsc_stock_review_required', '_bsc_chat_review' ) as $key ) {
			if ( $order->get_meta( $key ) ) {
				return false;
			}
		}
		$cents = (int) round( 100 * (float) $order->get_total() );
		if ( $cents < 1 || $cents !== (int) $order->get_meta( '_bsc_chat_approved_cents' ) ||
			(int) $order->get_meta( '_bsc_stock_reservation_expires' ) <= $now + 30 ) {
			return false;
		}
		// Una liberación parcial puede conservar la fecha de reserva.
		if ( method_exists( $order, 'get_items' ) ) {
			foreach ( $order->get_items() as $item ) {
				if ( $item->get_meta( '_bsc_stock_released' ) || $item->get_meta( '_bsc_stock_allocation_error' ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Solo para una solicitud explícita del titular ya verificado del hilo.
	 * Conserva un enlace vigente y limita cualquier renovación a la reserva existente.
	 */
	public static function renew( int $id, string $thread, int $generation, int $customer, int $now ): bool {
		if ( $id < 1 || $customer < 1 || ! class_exists( '\\BSC_DB_Lock' ) || ! self::ready() ) {
			return false;
		}
		$result = \BSC_DB_Lock::run( 'payment-order:' . $id, static function () use ( $id, $thread, $generation, $customer, $now ) {
			return \BSC_DB_Lock::run( 'stock-order:' . $id, static function () use ( $id, $thread, $generation, $customer, $now ) {
				$order = wc_get_order( $id );
				if ( ! $order instanceof \WC_Order ) {
					return false;
				}
				$order->read_meta_data( true );
				if ( ! method_exists( $order, 'get_items' ) || $customer !== (int) $order->get_customer_id() || ! self::eligible( $order, $thread, $generation, $now ) ) {
					return false;
				}
				$reserved = (int) $order->get_meta( '_bsc_stock_reservation_expires' );
				$until = (int) $order->get_meta( '_bsc_chat_pay_until' );
				if ( $until > $reserved || $until < 1 ) {
					return false;
				}
				if ( $until > $now ) {
					return $until > $now + 30;
				}
				$until = min( $now + 15 * 60, $reserved );
				$order->update_meta_data( '_bsc_chat_pay_until', $until );
				return (bool) $order->save();
			} );
		} );
		return true === $result;
	}

	public static function message( int $id, string $thread, int $generation, int $now, ?int $verified = null ): ?string {
		$order = wc_get_order( $id );
		if ( ! self::eligible( $order, $thread, $generation, $now ) || (int) $order->get_customer_id() !== ( $verified ?? 0 ) ) {
			return null;
		}
		$cents = (int) round( 100 * (float) $order->get_total() );
		$expires = (int) $order->get_meta( '_bsc_chat_pay_until' );
		if ( $cents < 1 || $cents !== (int) $order->get_meta( '_bsc_chat_approved_cents' ) ||
			$expires <= $now + 30 || $expires > (int) $order->get_meta( '_bsc_stock_reservation_expires' ) ) {
			return null;
		}
		$keys = self::keys();
		if ( null === $keys ) {
			return null;
		}
		$minutes = (int) ceil( ( $expires - $now ) / 60 );
		return "Tu pedido #$id está listo. Paga en Wompi dentro de los próximos $minutes min. Te confirmaré el pago por aquí cuando Wompi lo apruebe.\n" .
			self::url( $id, $cents, $expires, ...$keys );
	}
}
