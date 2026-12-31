<?php
/**
 * Fuentes de WooCommerce y del libro del tema para el informe CNX05.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * Solo lectura, compatible con HPOS. Entrega a `ChatOutcomesReport` filas seudonimizadas:
 *
 * - Pedidos con cobro verificado (`bsc_analytics_order_is_paid`, la misma regla del libro de Informes) por fecha de pago,
 *   con el canal del hilo marcado en `_bsc_chat_thread_id` (o null si no vino del chat) y una clave HMAC de la cuenta
 *   (null para compras sin cuenta: nunca se une por correo, teléfono ni dirección).
 * - Devoluciones por fecha de la devolución, con el canal del pedido padre.
 * - El libro del puente de ventas (BI-01): `BSC_Business_Store::collect` por día local, sumando todos sus canales.
 *
 * Importes en centavos, como el resto del chat. Ningún nombre, correo, teléfono, dirección ni número de pedido sale de aquí.
 */
final class ChatSalesSource {
	private const PAGE = 200;

	/**
	 * Canal de un hilo.
	 *
	 * @var Closure(string):?string
	 */
	private Closure $channel_of;

	/**
	 * Recibe la resolución hilo a canal y la sal de la clave de cuenta.
	 *
	 * @param callable $channel_of `( string $thread_id ): ?string` con `whatsapp`, `instagram` o null.
	 * @param string   $salt Secreto de al menos 32 bytes para la clave opaca de cuenta.
	 * @throws RuntimeException Si la sal es débil.
	 */
	public function __construct( callable $channel_of, private readonly string $salt ) {
		if ( strlen( $salt ) < 32 ) {
			throw new RuntimeException( 'weak_salt' );
		}
		$this->channel_of = Closure::fromCallable( $channel_of );
	}

	/**
	 * Pedidos cobrados en un período UTC semiabierto.
	 *
	 * @param string $from Inicio UTC `Y-m-d H:i:s.u`.
	 * @param string $until Fin UTC, exclusivo.
	 * @return list<array<string,mixed>>
	 * @throws RuntimeException Si WooCommerce no está disponible.
	 */
	public function orders( string $from, string $until ): array {
		$out = array();
		foreach ( $this->records( 'shop_order', 'date_paid', $from, $until ) as $order ) {
			if ( ! $this->paid( $order ) ) {
				continue;
			}
			$customer = (int) $order->get_customer_id();
			$out[]    = array(
				'order_id'   => (int) $order->get_id(),
				'paid_at'    => gmdate( 'Y-m-d H:i:s', $order->get_date_paid()->getTimestamp() ) . '.000000',
				'currency'   => (string) $order->get_currency(),
				'paid_minor' => (int) round( (float) $order->get_total() * 100 ),
				'channel'    => $this->channel( $order ),
				'buyer'      => $customer > 0 ? 'k' . substr( hash_hmac( 'sha256', 'customer:' . $customer, $this->salt ), 0, 31 ) : null,
			);
		}
		return $out;
	}

	/**
	 * Devoluciones creadas en un período UTC semiabierto, de pedidos cobrados.
	 *
	 * @param string $from Inicio UTC.
	 * @param string $until Fin UTC, exclusivo.
	 * @return list<array<string,mixed>>
	 * @throws RuntimeException Si WooCommerce no está disponible.
	 */
	public function refunds( string $from, string $until ): array {
		$out = array();
		foreach ( $this->records( 'shop_order_refund', 'date_created', $from, $until ) as $refund ) {
			$parent = wc_get_order( $refund->get_parent_id() );
			$amount = (int) round( (float) $refund->get_amount() * 100 );
			if ( ! is_object( $parent ) || ! $this->paid( $parent ) || $amount < 1 || ! $refund->get_date_created() ) {
				continue;
			}
			$out[] = array(
				'refund_id'    => (int) $refund->get_id(),
				'order_id'     => (int) $parent->get_id(),
				'refunded_at'  => gmdate( 'Y-m-d H:i:s', $refund->get_date_created()->getTimestamp() ) . '.000000',
				'currency'     => (string) $parent->get_currency(),
				'amount_minor' => $amount,
				'channel'      => $this->channel( $parent ),
			);
		}
		return $out;
	}

	/**
	 * Libro del tema por día local en centavos, sumando todos los canales del puente de ventas.
	 *
	 * @param string $from_day Primer día local.
	 * @param string $until_day Último día, exclusivo.
	 * @return array<string,array{orders:int,refunds:int,paid_minor:int,returned_minor:int}>
	 * @throws RuntimeException Si el libro no está disponible o la zona horaria de la tienda no es la del informe.
	 */
	public function ledger( string $from_day, string $until_day ): array {
		if ( ! $this->ledger_available() ) {
			throw new RuntimeException( 'ledger_unavailable' );
		}
		$zone = wp_timezone();
		$data = \BSC_Business_Store::collect( new DateTimeImmutable( $from_day, $zone ), new DateTimeImmutable( $until_day, $zone ) );
		$out  = array();
		foreach ( $data['days'] ?? array() as $day => $row ) {
			$sum = array(
				'orders'         => 0,
				'refunds'        => 0,
				'paid_minor'     => 0,
				'returned_minor' => 0,
			);
			foreach ( $row['channels'] as $channel ) {
				$sum['orders']         += (int) $channel['orders'];
				$sum['refunds']        += (int) $channel['refunds'];
				$sum['paid_minor']     += (int) round( (float) $channel['paid'] * 100 );
				$sum['returned_minor'] += (int) round( (float) $channel['returned'] * 100 );
			}
			$out[ (string) $day ] = $sum;
		}
		return $out;
	}

	/**
	 * Si el libro del tema se puede cuadrar día a día: existe y la tienda cuenta los días en hora de Bogotá. Si no, quien
	 * construye el informe pasa `null` como libro y el cuadre sale «sin dato», nunca un cuadre sobre días distintos.
	 */
	public function ledger_available(): bool {
		if ( function_exists( 'bsc_business_load' ) ) {
			bsc_business_load();
		}
		if ( ! class_exists( 'BSC_Business_Store' ) || ! function_exists( 'wp_timezone' ) ) {
			return false;
		}
		$bogota = new DateTimeZone( 'America/Bogota' );
		$store  = wp_timezone();
		foreach ( array( '2026-01-01', '2026-07-01' ) as $day ) {
			if ( ( new DateTimeImmutable( $day, $store ) )->getOffset() !== ( new DateTimeImmutable( $day, $bogota ) )->getOffset() ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Recorre registros de WooCommerce por páginas.
	 *
	 * @param string $type Tipo de pedido.
	 * @param string $field Campo de fecha.
	 * @param string $from Inicio UTC.
	 * @param string $until Fin UTC, exclusivo.
	 * @return iterable<\WC_Abstract_Order>
	 * @throws RuntimeException Si WooCommerce no está disponible.
	 */
	private function records( string $type, string $field, string $from, string $until ): iterable {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			throw new RuntimeException( 'store_unavailable' );
		}
		$start = ( new DateTimeImmutable( $from, new DateTimeZone( 'UTC' ) ) )->getTimestamp();
		$end   = ( new DateTimeImmutable( $until, new DateTimeZone( 'UTC' ) ) )->getTimestamp() - 1;
		if ( $end < $start ) {
			return;
		}
		for ( $page = 1; ; ++$page ) {
			$rows = wc_get_orders(
				array(
					'type'    => $type,
					'status'  => 'any',
					$field    => $start . '...' . $end,
					'limit'   => self::PAGE,
					'page'    => $page,
					'orderby' => 'ID',
					'order'   => 'ASC',
				)
			);
			if ( ! is_array( $rows ) ) {
				throw new RuntimeException( 'store_unavailable' );
			}
			foreach ( $rows as $row ) {
				if ( is_object( $row ) ) {
					yield $row;
				}
			}
			if ( count( $rows ) < self::PAGE ) {
				return;
			}
		}
	}

	/**
	 * Cobro verificado con la regla del libro.
	 *
	 * @param object $order Pedido.
	 */
	private function paid( object $order ): bool {
		if ( function_exists( 'bsc_analytics_order_is_paid' ) && $order instanceof \WC_Order ) {
			return bsc_analytics_order_is_paid( $order );
		}
		return method_exists( $order, 'get_date_paid' ) && null !== $order->get_date_paid() && (float) $order->get_total() > 0;
	}

	/**
	 * Canal del chat del pedido, o null.
	 *
	 * @param object $order Pedido.
	 */
	private function channel( object $order ): ?string {
		$thread = (string) $order->get_meta( '_bsc_chat_thread_id', true );
		if ( '' === $thread ) {
			return null;
		}
		$channel = ( $this->channel_of )( $thread );
		return in_array( $channel, array( 'whatsapp', 'instagram' ), true ) ? $channel : null;
	}
}
