<?php
/**
 * Pedidos de WooCommerce vinculados con las reservas del chat.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Sales\BindOrder;
use BSC\Chat\Domain\Sales\OrderLink;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Ports\OrderStore;
use Closure;
use Exception;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use wpdb;

/**
 * Adaptador de `OrderStore`: marcas privadas con el CRUD de pedidos de WooCommerce (HPOS, nunca `post_meta`), intento
 * de checkout y vínculo en las tablas del chat, y los cinco hooks del checkout clásico. No toca inventario: eso es
 * de `BSC_Order_Stock`, que reserva en `woocommerce_checkout_order_created` con prioridad 20.
 */
final class WooOrders implements OrderStore {
	/** Segundos que un intento sin pedido bloquea a otro antes de considerarse huérfano. */
	private const ATTEMPT_SECONDS = 120;
	/** Clave de sesión de WooCommerce donde `WooCheckout` anota los enlaces aplicados. */
	private const SESSION_MARKER = 'bsc_chat_applied_links';
	private const MESSAGES       = array(
		BindOrder::CONFLICT => 'Tu cotización del chat cambió o venció. Abre el enlace nuevo que te enviamos para continuar.',
		BindOrder::BUSY     => 'Estamos procesando tu pedido. Espera un momento antes de volver a intentarlo.',
		BindOrder::FOREIGN  => 'Este enlace de compra se abrió desde otra sesión. Pide uno nuevo a tu asesora.',
		BindOrder::BOUND    => 'Esta cotización ya tiene un pedido. Revisa tu correo o pide una cotización nueva.',
		BindOrder::PAYING   => 'Tienes un pago en proceso para esta compra; espera la confirmación o escríbenos.',
		BindOrder::REVIEW   => 'El envío a esta dirección tiene otro valor. Revisa el total actualizado y confirma de nuevo.',
		BindOrder::HOLD     => 'Cambiaste el destino de un pedido que ya espera pago y el envío cambia de valor. Escríbenos por WhatsApp para revisarlo antes de pagar.',
		'generic'           => 'No pudimos confirmar tu pedido. Intenta de nuevo en unos minutos o escríbenos por WhatsApp.',
	);

	/**
	 * Recibe la conexión compartida y, opcionalmente, los puntos de lectura de la sesión de tienda.
	 *
	 * @param wpdb         $db Conexión de WordPress.
	 * @param UnitOfWork   $work Transacciones cortas sobre esa conexión.
	 * @param Closure|null $applied Devuelve los enlaces aplicados por la sesión. Por defecto, el marcador de WooCommerce.
	 * @param Closure|null $awaiting Devuelve el pedido pendiente de pago que WooCommerce reutilizará, o cero.
	 * @param Closure|null $forget Olvida en la sesión los enlaces ya consumidos. Por defecto, el marcador de WooCommerce.
	 * @throws InvalidArgumentException Si la conexión o el prefijo no son seguros.
	 */
	public function __construct(
		private readonly wpdb $db,
		private readonly UnitOfWork $work,
		private readonly ?Closure $applied = null,
		private readonly ?Closure $awaiting = null,
		private readonly ?Closure $forget = null
	) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]{1,45}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_database' );
		}
	}

	/**
	 * Verdadero fuera de REST y de la Store API: el checkout de Blocks no es compatible y no se vincula.
	 */
	public static function is_classic_request(): bool {
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return false;
		}
		if ( function_exists( 'WC' ) ) {
			$woo = WC();
			if ( is_object( $woo ) && method_exists( $woo, 'is_rest_api_request' ) && $woo->is_rest_api_request() ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Conecta la secuencia del apartado 5 al checkout clásico. Lo llama `Module` solo con el interruptor encendido.
	 *
	 * @param BindOrder $bind Caso de uso.
	 */
	public function register( BindOrder $bind ): void {
		add_action(
			'woocommerce_after_checkout_validation',
			function ( $data, $errors ) use ( $bind ): void {
				$outcome = $bind->validate( $this->awaiting_order() );
				if ( BindOrder::blocked( $outcome ) && is_object( $errors ) && method_exists( $errors, 'add' ) ) {
					$errors->add( 'bsc_chat_' . $outcome, self::message( $outcome ) );
				}
			},
			20,
			2
		);
		add_action(
			'woocommerce_checkout_create_order',
			function ( $order ) use ( $bind ): void {
				try {
					$bind->stamp( $order, (int) $order->get_id(), $this->awaiting_order() );
				} catch ( Throwable $error ) {
					// WooCommerce solo dispara `woocommerce_checkout_order_exception` con una `Exception`.
					throw new Exception( esc_html( self::message( $error instanceof OperationRejected ? $error->reason : 'generic' ) ) );
				}
			},
			20,
			1
		);
		add_action(
			'woocommerce_checkout_order_created',
			static function ( $order ) use ( $bind ): void {
				try {
					$bind->link( $order, (int) $order->get_id() );
				} catch ( Throwable $error ) {
					throw new Exception( esc_html( self::message( $error instanceof OperationRejected ? $error->reason : 'generic' ) ) );
				}
			},
			30,
			1
		);
		add_action(
			'woocommerce_checkout_order_processed',
			static function ( $order_id, $posted, $order ) use ( $bind ): void {
				try {
					if ( is_object( $order ) ) {
						$bind->pending( $order, (int) $order_id );
					}
				} catch ( Throwable $error ) {
					// Suspender recordatorios es secundario: un fallo no detiene un pedido ya creado.
					return;
				}
			},
			30,
			3
		);
		add_action(
			'woocommerce_checkout_order_exception',
			static function ( $order ) use ( $bind ): void {
				if ( is_object( $order ) ) {
					$bind->release( $order );
				}
			},
			30,
			1
		);
		add_action(
			'woocommerce_order_status_changed',
			static function ( $order_id, $from, $to, $order ) use ( $bind ): void {
				if ( is_object( $order ) && 'cancelled' === $to ) {
					$bind->closed( $order, (int) $order_id );
				}
			},
			30,
			4
		);
	}

	/**
	 * Enlace aplicado por esta sesión. Sin enlaces en la sesión no hace ninguna consulta.
	 *
	 * @param string $session Huella de la sesión de tienda.
	 */
	public function intent( string $session ): ?OrderLink {
		$ids = $this->applied_ids();
		if ( array() === $ids ) {
			return null;
		}
		$links = $this->table( 'links' );
		$carts = $this->table( 'carts' );
		$found = array();
		foreach ( $ids as $id ) {
			$row = $this->db->get_row(
				$this->db->prepare(
					"SELECT l.id,l.thread_id,l.cart_id,l.cart_version,c.version AS now_version,c.state AS cart_state FROM `{$links}` l JOIN `{$carts}` c ON c.id=l.cart_id WHERE l.id=%s AND (l.state IN ('claimed','applied') OR (l.state='used' AND c.state='ordered'))",
					$id
				),
				ARRAY_A
			);
			$this->check_read();
			if ( null !== $row ) {
				$found[] = $row;
			}
		}
		$current = array_values(
			array_filter(
				$found,
				static fn( array $row ): bool => (int) $row['cart_version'] === (int) $row['now_version'] && in_array( $row['cart_state'], array( 'quoted', 'ordering', 'ordered' ), true )
			)
		);
		// Un único enlace vigente manda. Sin vigentes, un único enlace viejo permite informar el conflicto. Si hay duda, ninguno.
		$pick = 1 === count( $current ) ? $current[0] : ( array() === $current && 1 === count( $found ) ? $found[0] : null );
		if ( null === $pick ) {
			return null;
		}
		$lines = $this->quoted_lines( (string) $pick['cart_id'] );
		try {
			return new OrderLink( (string) $pick['cart_id'], (int) $pick['cart_version'], (string) $pick['thread_id'], (string) $pick['id'], $session, $lines );
		} catch ( InvalidArgumentException $error ) {
			return null;
		}
	}

	/**
	 * Intención por el pedido pendiente de pago de la sesión: sus marcas dicen carrito y versión, y el vínculo debe apuntarle.
	 *
	 * @param int    $order_id Pedido pendiente de pago.
	 * @param string $session Huella de la sesión de tienda.
	 */
	public function pending_intent( int $order_id, string $session ): ?OrderLink {
		if ( $order_id < 1 || ! function_exists( 'wc_get_order' ) ) {
			return null;
		}
		$order = wc_get_order( $order_id );
		if ( ! is_object( $order ) ) {
			return null;
		}
		$marks = $this->marks( $order, $session );
		if ( null === $marks || $order_id !== $this->bound_order( $marks ) ) {
			return null;
		}
		$row = $this->db->get_row(
			$this->db->prepare( "SELECT id FROM `{$this->table( 'links' )}` WHERE cart_id=%s AND cart_version=%d ORDER BY used_at DESC LIMIT 1", $marks->cart_id, $marks->cart_version ),
			ARRAY_A
		);
		$this->check_read();
		try {
			return new OrderLink( $marks->cart_id, $marks->cart_version, $marks->thread_id, null === $row ? '' : (string) $row['id'], $session, $this->quoted_lines( $marks->cart_id ), $marks->attempt );
		} catch ( InvalidArgumentException $error ) {
			return null;
		}
	}

	/**
	 * Situación del checkout, solo lectura.
	 *
	 * @param OrderLink $link Vínculo.
	 */
	public function status( OrderLink $link ): string {
		$table = $this->table( 'carts' );
		$row   = $this->db->get_row(
			$this->db->prepare(
				'SELECT version,state,LOWER(HEX(session_key)) AS owner,expires_at>UTC_TIMESTAMP(6) AS valid,updated_at>=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL ' . self::ATTEMPT_SECONDS . " SECOND) AS fresh FROM `{$table}` WHERE id=%s",
				$link->cart_id
			),
			ARRAY_A
		);
		$this->check_read();
		return $this->classify( $row, $link );
	}

	/**
	 * Pedido vinculado a este carrito y versión.
	 *
	 * @param OrderLink $link Vínculo.
	 */
	public function bound_order( OrderLink $link ): ?int {
		$value = $this->db->get_var( $this->db->prepare( "SELECT order_id FROM `{$this->table( 'orders' )}` WHERE cart_id=%s AND cart_version=%d", $link->cart_id, $link->cart_version ) );
		$this->check_read();
		return null === $value ? null : (int) $value;
	}

	/**
	 * Pedido con las marcas de este carrito y versión, por la consulta de pedidos de WooCommerce (compatible con HPOS).
	 * Se acepta el pedido del intento indicado, el del dueño vigente del carrito o el ya vinculado.
	 *
	 * @param OrderLink $link Vínculo.
	 */
	public function marked_order( OrderLink $link ): ?int {
		if ( ! function_exists( 'wc_get_orders' ) || ! function_exists( 'wc_get_order' ) ) {
			return null;
		}
		$ids = wc_get_orders(
			array(
				'limit'      => 20,
				'return'     => 'ids',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Búsqueda puntual de recuperación por las marcas del pedido, limitada a veinte.
					array(
						'key'   => OrderLink::MARK_CART,
						'value' => $link->cart_id,
					),
					array(
						'key'   => OrderLink::MARK_VERSION,
						'value' => (string) $link->cart_version,
					),
				),
			)
		);
		if ( ! is_array( $ids ) || array() === $ids ) {
			return null;
		}
		$bound = $this->bound_order( $link );
		$owner = (string) $this->db->get_var( $this->db->prepare( "SELECT LOWER(HEX(session_key)) FROM `{$this->table( 'carts' )}` WHERE id=%s", $link->cart_id ) );
		$this->check_read();
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( $id === $bound ) {
				return $id;
			}
			$order = wc_get_order( $id );
			if ( ! is_object( $order ) ) {
				continue;
			}
			$attempt = (string) $order->get_meta( OrderLink::MARK_ATTEMPT, true );
			if ( '' === $attempt ) {
				continue;
			}
			if ( ( '' !== $link->attempt && $attempt === $link->attempt ) || ( '' !== $owner && $link->attempt( $attempt )->owner() === $owner ) ) {
				return $id;
			}
		}
		return null;
	}

	/**
	 * Reserva el intento con el carrito bloqueado.
	 *
	 * @param OrderLink $link Vínculo con intento.
	 * @throws InvalidArgumentException Sin intento.
	 */
	public function reserve( OrderLink $link ): string {
		if ( '' === $link->attempt ) {
			throw new InvalidArgumentException( 'attempt_required' );
		}
		return $this->work->run_or_join(
			function () use ( $link ): string {
				$state = $this->classify( $this->lock_cart( $link->cart_id ), $link );
				if ( self::STALE === $state ) {
					return self::STALE;
				}
				if ( self::MINE === $state ) {
					return self::SAME;
				}
				if ( self::READY !== $state ) {
					return self::LOST;
				}
				$conn = $this->work->connection_id();
				$this->write(
					$this->db->prepare(
						"UPDATE `{$this->table( 'carts' )}` SET state='ordering',session_key=UNHEX(%s),updated_at=UTC_TIMESTAMP(6) WHERE id=%s AND version=%d AND state IN ('quoted','ordering') AND CONNECTION_ID()={$conn}",
						$link->owner(),
						$link->cart_id,
						$link->cart_version
					),
					true
				);
				return self::WON;
			}
		);
	}

	/**
	 * Confirma el pedido del intento. Serializa por carrito: nadie más inserta el vínculo a la vez.
	 *
	 * @param OrderLink $link Vínculo con intento.
	 * @param int       $order_id Pedido guardado.
	 * @param string    $row_id Identificador de la fila nueva.
	 * @throws InvalidArgumentException Sin intento o sin pedido.
	 */
	public function bind( OrderLink $link, int $order_id, string $row_id ): string {
		if ( '' === $link->attempt || $order_id < 1 ) {
			throw new InvalidArgumentException( 'attempt_required' );
		}
		return $this->work->run_or_join(
			function () use ( $link, $order_id, $row_id ): string {
				$cart     = $this->lock_cart( $link->cart_id );
				$orders   = $this->table( 'orders' );
				$existing = $this->db->get_var( $this->db->prepare( "SELECT order_id FROM `{$orders}` WHERE cart_id=%s AND cart_version=%d", $link->cart_id, $link->cart_version ) );
				$this->check_read();
				if ( null !== $existing ) {
					return (int) $existing === $order_id ? self::SAME : self::LOST;
				}
				if ( null === $cart || (int) $cart['version'] !== $link->cart_version || 'ordering' !== $cart['state'] || $cart['owner'] !== $link->owner() ) {
					return self::LOST;
				}
				$elsewhere = $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM `{$orders}` WHERE order_id=%d", $order_id ) );
				$this->check_read();
				if ( (int) $elsewhere > 0 ) {
					return self::LOST;
				}
				$conn = $this->work->connection_id();
				$this->write(
					$this->db->prepare(
						"INSERT INTO `{$orders}` (id,thread_id,cart_id,cart_version,order_id,updated_at) SELECT %s,%s,%s,%d,%d,UTC_TIMESTAMP(6) WHERE CONNECTION_ID()={$conn}",
						$row_id,
						$link->thread_id,
						$link->cart_id,
						$link->cart_version,
						$order_id
					),
					true
				);
				$this->write(
					$this->db->prepare(
						"UPDATE `{$this->table( 'carts' )}` SET state='ordered',active_thread_id=NULL,updated_at=UTC_TIMESTAMP(6) WHERE id=%s AND version=%d AND state='ordering' AND session_key=UNHEX(%s) AND CONNECTION_ID()={$conn}",
						$link->cart_id,
						$link->cart_version,
						$link->owner()
					),
					true
				);
				// El enlace queda consumido: la intención sigue viva solo por el pedido pendiente.
				$this->write(
					$this->db->prepare(
						"UPDATE `{$this->table( 'links' )}` SET state='used',used_at=COALESCE(used_at,UTC_TIMESTAMP(6)) WHERE cart_id=%s AND cart_version=%d AND state IN ('claimed','applied') AND CONNECTION_ID()={$conn}",
						$link->cart_id,
						$link->cart_version
					)
				);
				return self::BOUND;
			}
		);
	}

	/**
	 * Cancela los recordatorios pendientes del carrito cuando ya tiene pedido vinculado y la sesión olvida el enlace.
	 *
	 * @param OrderLink $link Vínculo con intento.
	 */
	public function pending( OrderLink $link ): void {
		$done = $this->work->run_or_join(
			function () use ( $link ): bool {
				if ( null === $this->bound_order( $link ) ) {
					return false;
				}
				$conn = $this->work->connection_id();
				$this->write(
					$this->db->prepare(
						"UPDATE `{$this->table( 'jobs' )}` SET state='cancelled',version=version+1,lease_id=NULL,lease_until=NULL,last_reason='order_created' WHERE ref_id=%s AND state IN ('pending','queued','leased') AND CONNECTION_ID()={$conn}",
						$link->cart_id
					)
				);
				return true;
			}
		);
		if ( $done ) {
			$ids = $this->db->get_col( $this->db->prepare( "SELECT id FROM `{$this->table( 'links' )}` WHERE cart_id=%s AND cart_version=%d", $link->cart_id, $link->cart_version ) );
			$this->check_read();
			$this->forget_links( $ids );
		}
	}

	/**
	 * Devuelve el carrito a «cotizado» solo si el intento es el de este vínculo y no hay pedido.
	 *
	 * @param OrderLink $link Vínculo con intento.
	 */
	public function release( OrderLink $link ): void {
		if ( '' === $link->attempt ) {
			return;
		}
		$this->work->run_or_join( fn(): bool => $this->reopen( $link, 'ordering', $link->owner(), false ) );
	}

	/**
	 * Deshace el vínculo del pedido cerrado y reabre o vence el carrito.
	 *
	 * @param OrderLink $link Vínculo leído de las marcas.
	 * @param int       $order_id Pedido cerrado.
	 */
	public function undo( OrderLink $link, int $order_id ): bool {
		return $this->work->run_or_join(
			function () use ( $link, $order_id ): bool {
				$cart = $this->lock_cart( $link->cart_id );
				if ( null === $cart || (int) $cart['version'] !== $link->cart_version || 'ordered' !== $cart['state'] ) {
					return false;
				}
				$conn = $this->work->connection_id();
				$gone = $this->db->query(
					$this->db->prepare(
						"DELETE FROM `{$this->table( 'orders' )}` WHERE cart_id=%s AND cart_version=%d AND order_id=%d AND CONNECTION_ID()={$conn}",
						$link->cart_id,
						$link->cart_version,
						$order_id
					)
				);
				if ( 1 !== $gone ) {
					return false;
				}
				return $this->reopen( $link, 'ordered', null, false );
			}
		);
	}

	/**
	 * Recupera los intentos vencidos sin pedido, de uno en uno y en lotes acotados.
	 */
	public function recover_stale(): int {
		$rows = $this->db->get_results(
			"SELECT id,version,thread_id FROM `{$this->table( 'carts' )}` WHERE state='ordering' AND updated_at<DATE_SUB(UTC_TIMESTAMP(6),INTERVAL " . self::ATTEMPT_SECONDS . ' SECOND) ORDER BY updated_at LIMIT 50',
			ARRAY_A
		);
		$this->check_read();
		$count = 0;
		foreach ( $rows as $row ) {
			try {
				$link = new OrderLink( (string) $row['id'], (int) $row['version'], (string) $row['thread_id'], '', str_repeat( '0', 64 ) );
			} catch ( InvalidArgumentException $error ) {
				continue;
			}
			if ( $this->work->run_or_join( fn(): bool => $this->reopen( $link, 'ordering', null, true ) ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Pedido que sigue admitiendo pago.
	 *
	 * @param int $order_id Pedido.
	 */
	public function payable( int $order_id ): bool {
		if ( $order_id < 1 || ! function_exists( 'wc_get_order' ) ) {
			return false;
		}
		$order = wc_get_order( $order_id );
		return is_object( $order ) && method_exists( $order, 'needs_payment' ) && method_exists( $order, 'get_status' )
			&& in_array( $order->get_status(), array( 'pending', 'failed' ), true ) && $order->needs_payment();
	}

	/**
	 * Marcas privadas por el CRUD de pedidos. El checkout guarda el pedido después.
	 *
	 * @param object    $order Pedido de WooCommerce.
	 * @param OrderLink $link Vínculo con intento.
	 */
	public function stamp( object $order, OrderLink $link ): void {
		$this->crud( $order );
		$order->update_meta_data( OrderLink::MARK_CART, $link->cart_id );
		$order->update_meta_data( OrderLink::MARK_VERSION, (string) $link->cart_version );
		$order->update_meta_data( OrderLink::MARK_THREAD, $link->thread_id );
		$order->update_meta_data( OrderLink::MARK_ATTEMPT, $link->attempt );
	}

	/**
	 * Lee las marcas del pedido.
	 *
	 * @param object $order Pedido de WooCommerce.
	 * @param string $session Huella de la sesión actual.
	 */
	public function marks( object $order, string $session ): ?OrderLink {
		$this->crud( $order );
		$cart    = (string) $order->get_meta( OrderLink::MARK_CART, true );
		$version = (string) $order->get_meta( OrderLink::MARK_VERSION, true );
		$thread  = (string) $order->get_meta( OrderLink::MARK_THREAD, true );
		if ( '' === $cart || '' === $version || '' === $thread || ! ctype_digit( $version ) ) {
			return null;
		}
		try {
			return new OrderLink( $cart, (int) $version, $thread, '', $session, array(), (string) $order->get_meta( OrderLink::MARK_ATTEMPT, true ) );
		} catch ( InvalidArgumentException $error ) {
			return null;
		}
	}

	/**
	 * Quita las marcas de un pedido sin guardarlo.
	 *
	 * @param object $order Pedido de WooCommerce.
	 */
	public function unstamp( object $order ): void {
		$this->crud( $order );
		foreach ( array( OrderLink::MARK_CART, OrderLink::MARK_VERSION, OrderLink::MARK_THREAD, OrderLink::MARK_ATTEMPT ) as $key ) {
			$order->delete_meta_data( $key );
		}
	}

	/**
	 * Texto para la clienta según el motivo.
	 *
	 * @param string $reason Motivo de BindOrder.
	 */
	public static function message( string $reason ): string {
		return self::MESSAGES[ $reason ] ?? self::MESSAGES['generic'];
	}

	/**
	 * Líneas cotizadas del carrito.
	 *
	 * @param string $cart_id Carrito.
	 * @return array<int,array{product_id:int,variation_id:?int,variant_key:?string,quantity:int}>
	 */
	private function quoted_lines( string $cart_id ): array {
		$rows = $this->db->get_results(
			$this->db->prepare( "SELECT product_id,variation_id,variant_key,quantity FROM `{$this->table( 'lines' )}` WHERE cart_id=%s ORDER BY position_no", $cart_id ),
			ARRAY_A
		);
		$this->check_read();
		$lines = array();
		foreach ( $rows as $line ) {
			$lines[] = array(
				'product_id'   => (int) $line['product_id'],
				'variation_id' => null === $line['variation_id'] ? null : (int) $line['variation_id'],
				'variant_key'  => null === $line['variant_key'] ? null : (string) $line['variant_key'],
				'quantity'     => (int) $line['quantity'],
			);
		}
		return $lines;
	}

	/**
	 * Decide el estado a partir de la fila del carrito.
	 *
	 * @param array<string,mixed>|null $row Fila leída.
	 * @param OrderLink                $link Vínculo.
	 */
	private function classify( ?array $row, OrderLink $link ): string {
		if ( null === $row || (int) $row['version'] !== $link->cart_version ) {
			return self::STALE;
		}
		if ( 'ordered' === $row['state'] ) {
			return self::BOUND;
		}
		if ( 'ordering' === $row['state'] ) {
			if ( '1' !== (string) ( $row['fresh'] ?? '1' ) ) {
				return self::READY;
			}
			return '' !== $link->attempt && ( $row['owner'] ?? '' ) === $link->owner() ? self::MINE : self::BUSY;
		}
		return 'quoted' === $row['state'] && '0' !== (string) ( $row['valid'] ?? '1' ) ? self::READY : self::STALE;
	}

	/**
	 * Reabre el carrito como cotizado, o lo vence si la oferta caducó o su hilo ya tiene otra cotización.
	 *
	 * @param OrderLink   $link Carrito y versión.
	 * @param string      $from Estado esperado: `ordering` u `ordered`.
	 * @param string|null $owner Dueño del intento que debe coincidir, o null.
	 * @param bool        $stale_only Solo si el intento ya venció.
	 */
	private function reopen( OrderLink $link, string $from, ?string $owner, bool $stale_only ): bool {
		$cart = $this->lock_cart( $link->cart_id );
		if ( null === $cart || (int) $cart['version'] !== $link->cart_version || $from !== $cart['state']
			|| ( null !== $owner && $cart['owner'] !== $owner ) || ( $stale_only && '1' === (string) $cart['fresh'] ) ) {
			return false;
		}
		$orders = $this->table( 'orders' );
		if ( 'ordering' === $from ) {
			$has = $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM `{$orders}` WHERE cart_id=%s AND cart_version=%d", $link->cart_id, $link->cart_version ) );
			$this->check_read();
			if ( (int) $has > 0 ) {
				return false;
			}
		}
		$carts = $this->table( 'carts' );
		$busy  = $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM `{$carts}` WHERE active_thread_id=%s AND id<>%s", (string) $cart['thread_id'], $link->cart_id ) );
		$this->check_read();
		$conn = $this->work->connection_id();
		if ( '0' !== (string) $cart['valid'] && 0 === (int) $busy ) {
			$sql = $this->db->prepare(
				"UPDATE `{$carts}` SET state='quoted',active_thread_id=%s,session_key=NULL,updated_at=UTC_TIMESTAMP(6) WHERE id=%s AND version=%d AND state=%s AND CONNECTION_ID()={$conn}",
				(string) $cart['thread_id'],
				$link->cart_id,
				$link->cart_version,
				$from
			);
		} else {
			$sql = $this->db->prepare(
				"UPDATE `{$carts}` SET state='expired',active_thread_id=NULL,session_key=NULL,version=version+1,updated_at=UTC_TIMESTAMP(6) WHERE id=%s AND version=%d AND state=%s AND CONNECTION_ID()={$conn}",
				$link->cart_id,
				$link->cart_version,
				$from
			);
		}
		$this->write( $sql, true );
		return true;
	}

	/**
	 * Quita de la sesión los enlaces consumidos.
	 *
	 * @param array<int,string> $ids Enlaces.
	 */
	private function forget_links( array $ids ): void {
		if ( array() === $ids ) {
			return;
		}
		if ( null !== $this->forget ) {
			( $this->forget )( $ids );
			return;
		}
		if ( function_exists( 'WC' ) && is_object( WC() ) && is_object( WC()->session ) ) {
			$marks = (array) WC()->session->get( self::SESSION_MARKER, array() );
			foreach ( $ids as $id ) {
				unset( $marks[ $id ] );
			}
			WC()->session->set( self::SESSION_MARKER, $marks );
		}
	}

	/**
	 * Lee y bloquea la fila del carrito dentro de la transacción.
	 *
	 * @param string $cart_id Carrito.
	 * @return array<string,mixed>|null
	 */
	private function lock_cart( string $cart_id ): ?array {
		$conn = $this->work->connection_id();
		$row  = $this->db->get_row(
			$this->db->prepare(
				'SELECT version,state,thread_id,LOWER(HEX(session_key)) AS owner,expires_at>UTC_TIMESTAMP(6) AS valid,updated_at>=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL ' . self::ATTEMPT_SECONDS . " SECOND) AS fresh FROM `{$this->table( 'carts' )}` WHERE id=%s AND CONNECTION_ID()={$conn} FOR UPDATE",
				$cart_id
			),
			ARRAY_A
		);
		$this->check_read();
		return $row;
	}

	/**
	 * Enlaces aplicados por la sesión, con formato válido y acotados.
	 *
	 * @return list<string>
	 */
	private function applied_ids(): array {
		if ( null !== $this->applied ) {
			$raw = ( $this->applied )();
		} elseif ( function_exists( 'WC' ) && is_object( WC() ) && is_object( WC()->session ) ) {
			$raw = array_keys( array_filter( (array) WC()->session->get( self::SESSION_MARKER, array() ) ) );
		} else {
			$raw = array();
		}
		$ids = array();
		foreach ( (array) $raw as $id ) {
			if ( is_string( $id ) && 1 === preg_match( '/^[A-Za-z0-9-]{1,36}$/D', $id ) ) {
				$ids[] = $id;
			}
		}
		return array_slice( $ids, 0, 5 );
	}

	/**
	 * Pedido pendiente de pago que WooCommerce reutilizará en este checkout.
	 */
	private function awaiting_order(): int {
		if ( null !== $this->awaiting ) {
			return (int) ( $this->awaiting )();
		}
		return function_exists( 'WC' ) && is_object( WC() ) && is_object( WC()->session ) ? absint( WC()->session->get( 'order_awaiting_payment' ) ) : 0;
	}

	/**
	 * Comprueba que el objeto ofrece el CRUD de metadatos de pedidos de WooCommerce.
	 *
	 * @param object $order Pedido.
	 * @throws InvalidArgumentException Si no es un pedido de WooCommerce.
	 */
	private function crud( object $order ): void {
		if ( ! method_exists( $order, 'update_meta_data' ) || ! method_exists( $order, 'get_meta' ) || ! method_exists( $order, 'delete_meta_data' ) ) {
			throw new InvalidArgumentException( 'invalid_order' );
		}
	}

	/**
	 * Nombre de tabla con prefijo.
	 *
	 * @param string $name Tabla lógica.
	 */
	private function table( string $name ): string {
		return $this->db->prefix . 'bsc_chat_' . $name;
	}

	/**
	 * Ejecuta una escritura comprobada.
	 *
	 * @param string $sql Sentencia preparada.
	 * @param bool   $required Exige exactamente una fila afectada.
	 * @throws RuntimeException Si no se completó.
	 */
	private function write( string $sql, bool $required = false ): void {
		$result = $this->db->query( $sql );
		if ( false === $result || ( $required && 1 !== $result ) ) {
			throw new RuntimeException( 'order_write_failed' );
		}
	}

	/**
	 * Rechaza lecturas fallidas.
	 *
	 * @throws RuntimeException Si la sentencia falló.
	 */
	private function check_read(): void {
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'order_read_failed' );
		}
	}
}
