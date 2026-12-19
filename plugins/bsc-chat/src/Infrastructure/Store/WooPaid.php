<?php
/**
 * Pedido pagado de WooCommerce y su fila en el libro del chat.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Ports\PaidLedger;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/**
 * Adaptador de `PaidLedger`. Lee el pedido con el CRUD de WooCommerce (HPOS, nunca `post_meta`) y escribe solo en
 * `bsc_chat_orders`, con escrituras condicionales. No toca inventario, estados ni la notificación de compra del tema.
 */
final class WooPaid implements PaidLedger {
	/** Monto aprobado que el tema debería guardar junto a la transacción (dependencia del tema; hoy puede faltar). */
	private const APPROVED_CENTS = '_bsc_wompi_approved_cents';
	/** Filas por página del barrido y páginas máximas por llamada. */
	private const SWEEP_PAGE  = 100;
	private const SWEEP_PAGES = 10;

	/**
	 * Recibe la conexión compartida con las transacciones.
	 *
	 * @param wpdb       $db Conexión de WordPress.
	 * @param UnitOfWork $work Transacciones cortas sobre esa conexión.
	 * @throws InvalidArgumentException Si la conexión o el prefijo no son seguros.
	 */
	public function __construct( private readonly wpdb $db, private readonly UnitOfWork $work ) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]{1,45}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_database' );
		}
	}

	/**
	 * Relee el pedido sin escribir.
	 *
	 * @param int $order_id Pedido.
	 */
	public function order( int $order_id ): ?array {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return null;
		}
		$order = wc_get_order( $order_id );
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
			return null;
		}
		$order->read_meta_data( true );
		$cents   = (string) $order->get_meta( self::APPROVED_CENTS, true );
		$version = (string) $order->get_meta( '_bsc_chat_cart_version', true );
		return array(
			'gateway'        => (string) $order->get_payment_method(),
			'status'         => (string) $order->get_status(),
			'paid'           => null !== $order->get_date_paid(),
			'currency'       => (string) $order->get_currency(),
			'total_cents'    => max( 0, (int) round( (float) $order->get_total() * 100 ) ),
			'paid_cents'     => ctype_digit( $cents ) ? (int) $cents : null,
			'transaction_id' => (string) $order->get_transaction_id(),
			'approved_id'    => (string) $order->get_meta( '_bsc_wompi_approved_id', true ),
			'stock_review'   => '' !== (string) $order->get_meta( '_bsc_stock_review_required', true ),
			'payment_review' => '' !== (string) $order->get_meta( '_bsc_payment_review_required', true ),
			'number'         => (string) $order->get_order_number(),
			'cart_id'        => (string) $order->get_meta( '_bsc_chat_cart_id', true ),
			'cart_version'   => ctype_digit( $version ) ? (int) $version : 0,
			'thread_id'      => (string) $order->get_meta( '_bsc_chat_thread_id', true ),
		);
	}

	/**
	 * Instante en que Wompi dejó el cobro `PENDING` (marca del tema), o cero.
	 *
	 * @param int $order_id Pedido.
	 */
	public function payment_in_progress( int $order_id ): int {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return 0;
		}
		$order = wc_get_order( $order_id );
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
			return 0;
		}
		$order->read_meta_data( true );
		$id = (string) $order->get_meta( '_bsc_wompi_pending_id', true );
		$at = (string) $order->get_meta( '_bsc_wompi_pending_at', true );
		return '' !== $id && ctype_digit( $at ) && (int) $at > 0 ? (int) $at : 0;
	}

	/**
	 * Fila del pedido con el equipo de su hilo. Sin escrituras.
	 *
	 * @param int $order_id Pedido.
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function row( int $order_id ): ?array {
		$p   = $this->db->prefix . 'bsc_chat_';
		$row = $this->db->get_row(
			$this->db->prepare(
				"SELECT o.cart_id,o.cart_version,o.thread_id,COALESCE(t.team_id,0) AS team_id,LOWER(HEX(o.verified_payment_key)) AS verified,o.requires_review FROM `{$p}orders` o LEFT JOIN `{$p}threads` t ON t.id=o.thread_id WHERE o.order_id=%d",
				$order_id
			),
			ARRAY_A
		);
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'paid_read_failed' );
		}
		if ( null === $row ) {
			return null;
		}
		return array(
			'cart_id'      => (string) $row['cart_id'],
			'cart_version' => (int) $row['cart_version'],
			'thread_id'    => (string) $row['thread_id'],
			'team_id'      => (int) $row['team_id'],
			'verified'     => (string) ( $row['verified'] ?? '' ),
			'review'       => '1' === (string) $row['requires_review'],
		);
	}

	/**
	 * Escribe la huella solo si la fila aún no tiene ninguna, dentro de la transacción en curso.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $key Huella hexadecimal de 64 caracteres.
	 * @throws InvalidArgumentException Si la huella no es válida. Una falla de MySQL sale como RuntimeException.
	 */
	public function verify( int $order_id, string $key ): string {
		if ( 1 !== preg_match( '/^[0-9a-f]{64}$/D', $key ) ) {
			throw new InvalidArgumentException( 'invalid_payment_key' );
		}
		return $this->work->run_or_join(
			function () use ( $order_id, $key ): string {
				$p    = $this->db->prefix . 'bsc_chat_';
				$conn = $this->work->connection_id();
				$won  = $this->db->query(
					$this->db->prepare(
						"UPDATE `{$p}orders` SET verified_payment_key=UNHEX(%s),updated_at=UTC_TIMESTAMP(6) WHERE order_id=%d AND verified_payment_key IS NULL AND CONNECTION_ID()={$conn}",
						$key,
						$order_id
					)
				);
				if ( false === $won ) {
					throw new RuntimeException( 'paid_write_failed' );
				}
				if ( 1 === (int) $won ) {
					return self::WON;
				}
				$have = $this->db->get_row( $this->db->prepare( "SELECT LOWER(HEX(verified_payment_key)) AS k FROM `{$p}orders` WHERE order_id=%d", $order_id ), ARRAY_A );
				if ( '' !== $this->db->last_error ) {
					throw new RuntimeException( 'paid_read_failed' );
				}
				if ( null === $have || null === $have['k'] ) {
					return self::MISSING;
				}
				return $key === $have['k'] ? self::SAME : self::OTHER;
			}
		);
	}

	/**
	 * Marca la fila y el pedido para revisión, una vez por motivo.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $reason Motivo interno.
	 * @throws RuntimeException Si falla la escritura de la fila.
	 */
	public function review( int $order_id, string $reason ): void {
		$p    = $this->db->prefix . 'bsc_chat_';
		$done = $this->db->query( $this->db->prepare( "UPDATE `{$p}orders` SET requires_review=1,updated_at=UTC_TIMESTAMP(6) WHERE order_id=%d AND requires_review=0", $order_id ) );
		if ( false === $done ) {
			throw new RuntimeException( 'paid_write_failed' );
		}
		if ( ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( is_object( $order ) && $reason !== (string) $order->get_meta( '_bsc_chat_review', true ) ) {
			$order->update_meta_data( '_bsc_chat_review', $reason );
			$order->add_order_note( 'Chat: pago confirmado que requiere revisión (' . $reason . ').' );
			$order->save();
		}
	}

	/**
	 * Filas sin verificar y sin revisión de los últimos días cuyo pedido parece pagado. Lee en páginas y descarta los pedidos
	 * pendientes de pago, que son la mayoría de las filas recientes, para que no agoten el límite.
	 *
	 * @param int $limit Máximo de pedidos.
	 * @param int $days Antigüedad máxima de la fila, en días.
	 * @throws InvalidArgumentException Si el límite o los días no son válidos.
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function pending( int $limit, int $days ): array {
		if ( $limit < 1 || $limit > 200 || $days < 1 || $days > 60 ) {
			throw new InvalidArgumentException( 'invalid_sweep_window' );
		}
		$p     = $this->db->prefix . 'bsc_chat_';
		$found = array();
		$more  = true;
		for ( $page = 0; $page < self::SWEEP_PAGES && $more; ++$page ) {
			$ids = $this->db->get_col(
				$this->db->prepare(
					"SELECT order_id FROM `{$p}orders` WHERE verified_payment_key IS NULL AND requires_review=0 AND updated_at>=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL %d DAY) ORDER BY updated_at DESC,order_id DESC LIMIT %d OFFSET %d",
					$days,
					self::SWEEP_PAGE,
					$page * self::SWEEP_PAGE
				)
			);
			if ( '' !== $this->db->last_error ) {
				throw new RuntimeException( 'paid_read_failed' );
			}
			foreach ( $ids as $id ) {
				$order = $this->order( (int) $id );
				if ( null !== $order && $order['paid'] && '' !== $order['approved_id'] && $order['approved_id'] === $order['transaction_id'] ) {
					$found[] = (int) $id;
					if ( count( $found ) >= $limit ) {
						break;
					}
				}
			}
			$more = count( $found ) < $limit && count( $ids ) >= self::SWEEP_PAGE;
		}
		return $found;
	}
}
