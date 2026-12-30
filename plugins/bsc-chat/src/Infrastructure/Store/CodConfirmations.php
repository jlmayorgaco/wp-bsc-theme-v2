<?php
/**
 * Libro de la confirmación de contraentrega y de su reserva de existencias (NEG04 y PAGO02).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use BSC\Chat\Domain\Sales\CodConfirmation;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Ports\PaymentReviews;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/**
 * Adaptador de las funciones del libro de `ConfirmCod`. Lee el pedido y la titularidad con `Tracking` (la lectura de POS01),
 * guarda el ciclo en `cod_confirmations` y la reserva en `cod_holds`, marca el pedido con metadatos privados y deja notas privadas.
 *
 * No cambia el estado de WooCommerce ni sus existencias: la reserva es un registro del chat, no un movimiento de inventario. No
 * lee correo, teléfono ni dirección, no envía nada y no llama a ninguna red.
 */
final class CodConfirmations {
	/** Marcas privadas del pedido. */
	public const META_STATE  = '_bsc_cod_state';
	public const META_REASON = '_bsc_cod_reason';
	public const META_AT     = '_bsc_cod_at';
	public const META_ORIGIN = '_bsc_cod_origin';
	/** Prefijo de los motivos en la marca de pagos por revisar. */
	private const ALERT_PREFIX = 'cod_';
	/** Lecturas de pedido por pasada y días de antigüedad. */
	private const MAX_READS = 300;

	/** @var string Prefijo de tablas del chat. */
	private readonly string $p;

	/**
	 * @param wpdb           $db Conexión de WordPress.
	 * @param UnitOfWork     $work Transacciones cortas sobre esa conexión.
	 * @param Tracking       $tracking Lectura del pedido y titularidad.
	 * @param PaymentReviews $reviews Marca de revisión y contador del pedido (la de PAGO01).
	 * @param Closure        $dispatched Dice si una lectura de pedido de `Tracking` ya tiene guía válida.
	 * @phpstan-param Closure(array<string,mixed>):bool $dispatched
	 * @throws InvalidArgumentException Si la conexión o el prefijo no son seguros.
	 */
	public function __construct(
		private readonly wpdb $db,
		private readonly UnitOfWork $work,
		private readonly Tracking $tracking,
		private readonly PaymentReviews $reviews,
		private readonly Closure $dispatched
	) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]{1,45}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_database' );
		}
		$this->p = $db->prefix . 'bsc_chat_';
	}

	/**
	 * Funciones con el nombre que pide `ConfirmCod`.
	 *
	 * @return array<string,callable>
	 */
	public function functions(): array {
		return array(
			'order'      => $this->order( ... ),
			'owner'      => $this->owner( ... ),
			'row'        => $this->row( ... ),
			'move'       => $this->move( ... ),
			'mark'       => $this->mark( ... ),
			'alert'      => $this->alert( ... ),
			'note'       => $this->note( ... ),
			'unasked'    => $this->unasked( ... ),
			'pending'    => $this->pending( ... ),
			'hold'       => $this->hold( ... ),
			'hold_state' => $this->hold_state( ... ),
			'stock'      => $this->stock( ... ),
		);
	}

	/**
	 * Relee el pedido con el CRUD, sin escribir.
	 *
	 * @param int $order_id Pedido.
	 * @return array<string,mixed>|null
	 */
	public function order( int $order_id ): ?array {
		$read = $this->tracking->order( $order_id );
		$wc   = null === $read || ! function_exists( 'wc_get_order' ) ? null : wc_get_order( $order_id );
		if ( null === $read || ! is_object( $wc ) || ! method_exists( $wc, 'get_payment_method' ) ) {
			return null;
		}
		$created = $wc->get_date_created();
		return $read + array(
			'method'      => (string) $wc->get_payment_method(),
			'created_at'  => is_object( $created ) ? (int) $created->getTimestamp() : 0,
			'dispatched'  => true === ( $this->dispatched )( $read ),
			'total_cents' => (int) round( (float) $wc->get_total() * 100 ),
		);
	}

	/**
	 * Hilo con titularidad comprobada (la regla de `Delivery::owner`): la fila del chat y la marca privada del pedido coinciden; sin
	 * fila, la identidad `account` verificada del cliente.
	 *
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $order Lectura del pedido.
	 * @return array{thread_id:string,team_id:int,channel:string}|null
	 */
	public function owner( int $order_id, array $order ): ?array {
		$link = $this->tracking->link( $order_id );
		if ( is_array( $link ) ) {
			if ( $link['review'] || '' === (string) ( $order['thread_mark'] ?? '' ) || $order['thread_mark'] !== $link['thread_id'] ) {
				return null;
			}
			if ( (int) $order['customer_id'] > 0 && null !== $link['customer_id'] && $link['customer_id'] !== (int) $order['customer_id'] ) {
				return null;
			}
			return array(
				'thread_id' => $link['thread_id'],
				'team_id'   => $link['team_id'],
				'channel'   => $link['channel'],
			);
		}
		return (int) ( $order['customer_id'] ?? 0 ) < 1 ? null : $this->tracking->account( (int) $order['customer_id'] );
	}

	/**
	 * Fila del ciclo del pedido.
	 *
	 * @param int  $order_id Pedido.
	 * @param bool $lock Si bloquea la fila.
	 * @return array{state:string,reason:string,thread_id:string,asked_at:int}|null
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function row( int $order_id, bool $lock = false ): ?array {
		if ( $order_id < 1 ) {
			return null;
		}
		$row = $this->db->get_row(
			$this->db->prepare( "SELECT state,reason,thread_id,asked_at FROM `{$this->p}cod_confirmations` WHERE order_id=%d" . ( $lock ? ' FOR UPDATE' : '' ), $order_id ),
			ARRAY_A
		);
		$this->check( 'cod_read_failed' );
		return null === $row ? null : array(
			'state'     => (string) $row['state'],
			'reason'    => (string) $row['reason'],
			'thread_id' => (string) $row['thread_id'],
			'asked_at'  => (int) $row['asked_at'],
		);
	}

	/**
	 * Escritura condicional dentro de la transacción en curso. `expected` null inserta (false si ya existe); si no, solo actualiza si
	 * la fila sigue en ese estado y no se repite el mismo estado con el mismo motivo.
	 *
	 * @param int         $order_id Pedido.
	 * @param string|null $expected Estado esperado.
	 * @param string      $state Estado nuevo.
	 * @param string      $reason Motivo.
	 * @param string      $thread Hilo.
	 * @param string      $origin Origen.
	 * @param int         $actor Responsable o cero.
	 * @param int         $at Instante.
	 * @throws RuntimeException Si falla la escritura.
	 */
	public function move( int $order_id, ?string $expected, string $state, string $reason, string $thread, string $origin, int $actor, int $at ): bool {
		if ( $order_id < 1 ) {
			return false;
		}
		$t = $this->p . 'cod_confirmations';
		if ( null === $expected ) {
			$this->db->query( $this->db->prepare( "INSERT IGNORE INTO `{$t}` (order_id,state,reason,thread_id,origin,actor_id,asked_at,updated_at) VALUES (%d,%s,%s,%s,%s,%d,%d,%d)", $order_id, $state, $reason, $thread, $origin, $actor, $at, $at ) );
		} else {
			$asked = CodConfirmation::ASKED === $state ? $this->db->prepare( 'asked_at=%d,', $at ) : '';
			$this->db->query( $this->db->prepare( "UPDATE `{$t}` SET state=%s,reason=%s,{$asked}origin=%s,actor_id=%d,updated_at=%d WHERE order_id=%d AND state=%s AND NOT (state=%s AND reason=%s)", $state, $reason, $origin, $actor, $at, $order_id, $expected, $state, $reason ) );
		}
		$this->check( 'cod_write_failed' );
		return (int) $this->db->rows_affected > 0;
	}

	/**
	 * Marca privada del pedido. No cambia su estado de WooCommerce.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $state `confirmed` o `review`.
	 * @param string $reason Motivo.
	 * @param string $origin Origen.
	 * @param int    $at Instante.
	 * @throws RuntimeException Si el pedido no se puede guardar.
	 */
	public function mark( int $order_id, string $state, string $reason, string $origin, int $at ): bool {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( ! is_object( $order ) || ! method_exists( $order, 'update_meta_data' ) ) {
			return false;
		}
		$order->update_meta_data( self::META_STATE, $state );
		$order->update_meta_data( self::META_REASON, $reason );
		$order->update_meta_data( self::META_AT, (string) $at );
		$order->update_meta_data( self::META_ORIGIN, $origin );
		$order->save_meta_data();
		return true;
	}

	/**
	 * Aviso al equipo fuera del hilo: la marca y el contador de pagos por revisar (PAGO01), con un motivo propio. Idempotente.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $reason Motivo de revisión.
	 */
	public function alert( int $order_id, string $reason ): void {
		$this->reviews->record( $order_id, CodConfirmation::LATE_PAYMENT === $reason ? $reason : self::ALERT_PREFIX . $reason );
	}

	/**
	 * Nota privada del pedido.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $text Nota.
	 */
	public function note( int $order_id, string $text ): void {
		$this->tracking->note( $order_id, $text );
	}

	/**
	 * Pedidos contraentrega recientes sin fila que valen una lectura.
	 *
	 * @param int     $limit Máximo.
	 * @param int     $days Antigüedad máxima en días.
	 * @param Closure $due_of Decide si toca preguntar.
	 * @return list<int>
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function unasked( int $limit, int $days, Closure $due_of ): array {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		$ids   = (array) wc_get_orders(
			array(
				'limit'          => self::MAX_READS,
				'payment_method' => 'cod',
				'status'         => array( 'processing', 'on-hold' ),
				'date_created'   => '>' . ( time() - $days * 86400 ),
				'orderby'        => 'date',
				'order'          => 'DESC',
				'return'         => 'ids',
			)
		);
		$found = array();
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( null !== $this->row( $id ) ) {
				continue;
			}
			$order = $this->order( $id );
			if ( null !== $order && true === $due_of( $order ) ) {
				$found[] = $id;
				if ( count( $found ) >= $limit ) {
					break;
				}
			}
		}
		return $found;
	}

	/**
	 * Pedidos con la pregunta abierta cuyo plazo ya venció.
	 *
	 * @param int     $limit Máximo.
	 * @param Closure $due_of Recibe la fila y dice si venció.
	 * @return list<int>
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function pending( int $limit, Closure $due_of ): array {
		$rows = $this->db->get_results(
			$this->db->prepare( "SELECT order_id,state,asked_at FROM `{$this->p}cod_confirmations` WHERE state=%s ORDER BY asked_at ASC LIMIT %d", CodConfirmation::ASKED, 500 ),
			ARRAY_A
		);
		$this->check( 'cod_read_failed' );
		$found = array();
		foreach ( (array) $rows as $row ) {
			if ( true === $due_of( array( 'state' => (string) $row['state'], 'asked_at' => (int) $row['asked_at'] ) ) ) {
				$found[] = (int) $row['order_id'];
				if ( count( $found ) >= $limit ) {
					break;
				}
			}
		}
		return $found;
	}

	/**
	 * Pedido con la pregunta abierta en un hilo, para dirigir un texto libre de la clienta.
	 *
	 * @param string $thread_id Hilo.
	 * @return int|null Pedido de la pregunta más reciente, o null.
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function asked_order( string $thread_id ): ?int {
		$id = $this->db->get_var(
			$this->db->prepare( "SELECT order_id FROM `{$this->p}cod_confirmations` WHERE thread_id=%s AND state=%s ORDER BY asked_at DESC,order_id DESC LIMIT 1", $thread_id, CodConfirmation::ASKED )
		);
		$this->check( 'cod_read_failed' );
		return null === $id ? null : (int) $id;
	}

	/**
	 * Acción sobre la reserva, condicional y dentro de la transacción en curso (`CodConfirmation::hold_allows`).
	 *
	 * @param int    $order_id Pedido.
	 * @param string $action `take`, `keep` o `release`.
	 * @param int    $until Vence en (solo `take`).
	 * @param int    $at Instante.
	 * @throws RuntimeException Si falla la escritura.
	 */
	public function hold( int $order_id, string $action, int $until, int $at ): bool {
		$t = $this->p . 'cod_holds';
		if ( CodConfirmation::HOLD_TAKE === $action ) {
			$cart = $this->db->get_var( $this->db->prepare( "SELECT cart_id FROM `{$this->p}orders` WHERE order_id=%d", $order_id ) );
			$cart = is_string( $cart ) && 1 === preg_match( '/^[A-Za-z0-9-]{36}$/D', $cart ) ? $cart : null;
			$cart_sql = null === $cart ? 'NULL' : $this->db->prepare( '%s', $cart );
			$this->db->query( $this->db->prepare( "INSERT IGNORE INTO `{$t}` (order_id,cart_id,state,until_at,updated_at) VALUES (%d,{$cart_sql},%s,%d,%d)", $order_id, CodConfirmation::HOLD_HELD, $until, $at ) );
		} else {
			$to = CodConfirmation::HOLD_KEEP === $action ? CodConfirmation::HOLD_KEPT : CodConfirmation::HOLD_RELEASED;
			$this->db->query( $this->db->prepare( "UPDATE `{$t}` SET state=%s,updated_at=%d WHERE order_id=%d AND state=%s", $to, $at, $order_id, CodConfirmation::HOLD_HELD ) );
		}
		$this->check( 'cod_write_failed' );
		return (int) $this->db->rows_affected > 0;
	}

	/**
	 * Estado de la reserva, con bloqueo de la fila si hay una transacción en curso.
	 *
	 * @param int $order_id Pedido.
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function hold_state( int $order_id ): ?string {
		$state = $this->db->get_var( $this->db->prepare( "SELECT state FROM `{$this->p}cod_holds` WHERE order_id=%d FOR UPDATE", $order_id ) );
		$this->check( 'cod_read_failed' );
		return is_string( $state ) ? $state : null;
	}

	/**
	 * Repone lo reservado por un presupuesto cancelado, una sola vez. Toca las reservas que siguen `held` y están atadas al
	 * presupuesto por su propio `cart_id` o, si ese quedó nulo (el pedido se enlazó después de preguntar), por el enlace
	 * pedido-presupuesto. Una confirmada o ya liberada no se mueve.
	 *
	 * @param string $cart_id Presupuesto.
	 * @return bool True solo si esta llamada liberó alguna reserva.
	 * @throws RuntimeException Si falla la escritura.
	 */
	public function release_cart( string $cart_id ): bool {
		if ( 1 !== preg_match( '/^[A-Za-z0-9-]{36}$/D', $cart_id ) ) {
			return false;
		}
		$this->db->query(
			$this->db->prepare(
				"UPDATE `{$this->p}cod_holds` h LEFT JOIN `{$this->p}orders` o ON o.order_id=h.order_id SET h.state=%s,h.updated_at=%d WHERE h.state=%s AND (h.cart_id=%s OR o.cart_id=%s)",
				CodConfirmation::HOLD_RELEASED,
				time(),
				CodConfirmation::HOLD_HELD,
				$cart_id,
				$cart_id
			)
		);
		$this->check( 'cod_write_failed' );
		return (int) $this->db->rows_affected > 0;
	}

	/**
	 * Reintento acotado de la reposición: libera las reservas `held` cuyo presupuesto ya está cancelado (por `cart_id` o por el
	 * enlace del pedido). Idempotente: solo toca `held`, y una reserva confirmada o liberada no se mueve.
	 *
	 * @param int $limit Reservas por pasada (1 a 200).
	 * @return int Reservas liberadas.
	 * @throws InvalidArgumentException Si el límite no es válido.
	 * @throws RuntimeException Si falla la lectura o la escritura.
	 */
	public function release_cancelled( int $limit = 50 ): int {
		if ( $limit < 1 || $limit > 200 ) {
			throw new InvalidArgumentException( 'invalid_sweep_limit' );
		}
		$ids = $this->db->get_col(
			$this->db->prepare(
				"SELECT h.order_id FROM `{$this->p}cod_holds` h LEFT JOIN `{$this->p}orders` o ON o.order_id=h.order_id INNER JOIN `{$this->p}carts` c ON c.id=COALESCE(h.cart_id,o.cart_id) WHERE h.state=%s AND c.state=%s ORDER BY h.order_id LIMIT %d",
				CodConfirmation::HOLD_HELD,
				'cancelled',
				$limit
			)
		);
		$this->check( 'cod_read_failed' );
		if ( array() === $ids ) {
			return 0;
		}
		$list = implode( ',', array_map( 'intval', $ids ) );
		$this->db->query( $this->db->prepare( "UPDATE `{$this->p}cod_holds` SET state=%s,updated_at=%d WHERE order_id IN ({$list}) AND state=%s", CodConfirmation::HOLD_RELEASED, time(), CodConfirmation::HOLD_HELD ) );
		$this->check( 'cod_write_failed' );
		return (int) $this->db->rows_affected;
	}

	/**
	 * Si hoy alcanza la existencia de todas las líneas. Solo lectura: null si no se puede leer, y nunca decide nada.
	 *
	 * @param int $order_id Pedido.
	 * @return bool|null
	 */
	public function stock( int $order_id ): ?bool {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_items' ) ) {
			return null;
		}
		$lines = 0;
		foreach ( (array) $order->get_items() as $item ) {
			$product = is_object( $item ) && method_exists( $item, 'get_product' ) ? $item->get_product() : null;
			if ( ! is_object( $product ) ) {
				return null;
			}
			++$lines;
			if ( ! $product->is_in_stock() ) {
				return false;
			}
			if ( $product->managing_stock() && null !== $product->get_stock_quantity() && (int) $product->get_stock_quantity() < 0 ) {
				return false;
			}
		}
		return $lines > 0 ? true : null;
	}

	/**
	 * @param string $code Código de la excepción.
	 * @throws RuntimeException Si la última sentencia falló.
	 */
	private function check( string $code ): void {
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( $code );
		}
	}
}
