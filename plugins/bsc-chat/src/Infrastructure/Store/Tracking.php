<?php
/**
 * Guía de despacho del pedido y huella única de cada aviso.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Ports\TrackingLedger;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/**
 * Adaptador de `OnTracking`. Lee el pedido con el CRUD de WooCommerce (nunca `get_post_meta`), y escribe solo en las filas de
 * `bsc_chat_events` de clase `order.tracking` (la huella de cada guía avisada) y en las marcas y notas propias del pedido.
 * No lee correo, teléfono ni dirección del pedido, no toca inventario ni estados, no envía correo y no llama a ninguna red.
 *
 * La última guía avisada de cada pedido es una sola fila de `bsc_chat_events` (`dedupe_key` único por pedido, `body_digest` con
 * la huella vigente) que se inserta o se actualiza con una escritura condicional: dos procesos que tratan la misma guía
 * producen un solo aviso, y volver a una guía anterior es una corrección. Los rechazos terminales (`skipped_*`) son otras filas,
 * una por pedido y guía. Ambas tienen estado `stored` o `skipped_*`: ningún procesador de eventos las toma.
 */
final class Tracking implements TrackingLedger {
	/** Clase de la fila de huella en `bsc_chat_events`. */
	public const KIND = 'order.tracking';
	/** Marca del pedido con un caso de posventa abierto: mientras exista, las promociones están suspendidas. */
	public const CASE_META = '_bsc_chat_case_open';
	/** Marca del pedido con la confirmación de entrega de la clienta. Nunca se deduce del estado ni de la guía. */
	public const DELIVERY_META = '_bsc_chat_delivery_confirmed_at';

	/** Marca del pedido con una solicitud de cambio de dirección del chat sin validar: `instante|solicitud`, nunca la dirección. */
	public const ADDRESS_META = '_bsc_address_change_pending';

	/** Clase de la fila de rechazo terminal. */
	public const SKIPPED = 'order.tracking.skipped';

	/** Meses que se conserva una huella antes de que la retención del módulo pueda borrarla. */
	private const RETENTION_DAYS = 400;
	/** Filas por página del barrido y páginas máximas por llamada. */
	private const SWEEP_PAGE  = 100;
	private const SWEEP_PAGES = 10;
	/** Lecturas de pedido por pasada del barrido, por defecto. */
	private const MAX_READS = 300;

	/**
	 * Tabla de eventos.
	 *
	 * @var string
	 */
	private readonly string $events;
	/**
	 * Prefijo de las tablas del chat.
	 *
	 * @var string
	 */
	private readonly string $p;

	/**
	 * Recibe la conexión compartida con las transacciones.
	 *
	 * @param wpdb       $db Conexión de WordPress.
	 * @param UnitOfWork $work Transacciones cortas sobre esa conexión.
	 * @param int        $max_reads Lecturas de pedido por pasada del barrido (1 a 5000).
	 * @throws InvalidArgumentException Si la conexión o el prefijo no son seguros.
	 */
	public function __construct( private readonly wpdb $db, private readonly UnitOfWork $work, private readonly int $max_reads = self::MAX_READS ) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]{1,45}$/D', $db->prefix ) || $max_reads < 1 || $max_reads > 5000 ) {
			throw new InvalidArgumentException( 'invalid_database' );
		}
		$this->p      = $db->prefix . 'bsc_chat_';
		$this->events = $this->p . 'events';
	}

	/**
	 * Marca que escribe el tema.
	 *
	 * Pedidos BSC guarda la guía y las marcas del correo de despacho con `update_post_meta`, que con HPOS sin sincronía no llega al
	 * pedido: se lee primero la marca del pedido y, si no está, la de la tabla de entradas.
	 *
	 * @param object $order Pedido.
	 * @param string $key Clave de la marca.
	 */
	private function theme_meta( object $order, string $key ): mixed {
		$value = $order->get_meta( $key, true );
		if ( ( '' === $value || null === $value ) && function_exists( 'get_post_meta' ) && method_exists( $order, 'get_id' ) ) {
			return get_post_meta( (int) $order->get_id(), $key, true );
		}
		return $value;
	}

	/**
	 * Relee el pedido sin escribir. Null si no existe.
	 *
	 * `kind`: `ship` (con envío por transportadora), `pickup` (recogida en tienda o venta de showroom) o `none` (sin línea de envío,
	 * como el cupo de un taller). `code` y `link` son los valores guardados por Pedidos BSC, sin normalizar. `mail` indica que el
	 * correo de despacho del tema ya salió para esta misma guía. `thread_mark` es la marca privada `_bsc_chat_thread_id`.
	 *
	 * @param int $order_id Pedido.
	 * @return array{id:int,number:string,status:string,paid:bool,customer_id:int,kind:string,code:string,link:string,saved_at:int,mail:bool,case_open:bool,delivery_confirmed:bool,thread_mark:string}|null
	 */
	public function order( int $order_id ): ?array {
		if ( $order_id < 1 || ! function_exists( 'wc_get_order' ) ) {
			return null;
		}
		$order = wc_get_order( $order_id );
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
			return null;
		}
		$order->read_meta_data( true );
		$status = (string) $order->get_status();
		$code   = (string) $this->theme_meta( $order, '_bsc_tracking_code' );
		$link   = (string) $this->theme_meta( $order, '_bsc_tracking_link' );
		$kind   = 'ship';
		if ( 'abono-pendiente' === $status || '1' === (string) $order->get_meta( '_bsc_is_showroom_sale', true ) ) {
			$kind = 'pickup';
		} else {
			$methods = array();
			foreach ( (array) $order->get_shipping_methods() as $line ) {
				$methods[] = strtolower( (string) $line->get_method_id() );
			}
			if ( array() === $methods ) {
				$kind = 'none';
			} elseif ( array() === array_filter( $methods, static fn( string $id ): bool => ! str_contains( $id, 'pickup' ) ) ) {
				$kind = 'pickup';
			}
		}
		return array(
			'id'                 => $order_id,
			'number'             => (string) $order->get_order_number(),
			'status'             => $status,
			'paid'               => null !== $order->get_date_paid(),
			'customer_id'        => max( 0, (int) $order->get_customer_id() ),
			'kind'               => $kind,
			'code'               => $code,
			'link'               => $link,
			'saved_at'           => max( 0, (int) $this->theme_meta( $order, '_bsc_tracking_saved_at' ) ),
			'mail'               => '' !== (string) $this->theme_meta( $order, '_bsc_shipping_email_sent_at' )
				&& $code === (string) $this->theme_meta( $order, '_bsc_shipping_email_tracking_code' )
				&& $link === (string) $this->theme_meta( $order, '_bsc_shipping_email_tracking_link' ),
			'case_open'          => '' !== (string) $order->get_meta( self::CASE_META, true ),
			'delivery_confirmed' => '' !== (string) $order->get_meta( self::DELIVERY_META, true ),
			'thread_mark'        => (string) $order->get_meta( '_bsc_chat_thread_id', true ),
		);
	}

	/**
	 * Fila de `bsc_chat_orders` del pedido con el hilo, su equipo, su canal y el cliente de la identidad si está verificada.
	 * Solo lectura.
	 *
	 * @param int $order_id Pedido.
	 * @return array{thread_id:string,team_id:int,channel:string,review:bool,customer_id:?int}|null
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function link( int $order_id ): ?array {
		$p   = $this->p;
		$row = $this->db->get_row(
			$this->db->prepare(
				"SELECT o.thread_id,o.requires_review,t.team_id,i.channel,IF(i.verified_at IS NOT NULL AND i.verified_at<=UTC_TIMESTAMP(6),i.customer_id,NULL) AS customer_id FROM `{$p}orders` o INNER JOIN `{$p}threads` t ON t.id=o.thread_id INNER JOIN `{$p}identities` i ON i.id=t.identity_id WHERE o.order_id=%d",
				$order_id
			),
			ARRAY_A
		);
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'tracking_read_failed' );
		}
		if ( null === $row ) {
			return null;
		}
		return array(
			'thread_id'   => (string) $row['thread_id'],
			'team_id'     => (int) $row['team_id'],
			'channel'     => (string) $row['channel'],
			'review'      => '1' === (string) $row['requires_review'],
			'customer_id' => null === $row['customer_id'] ? null : (int) $row['customer_id'],
		);
	}

	/** No elegir a ciegas entre dos pedidos del mismo chat. */
	public function only_order( string $thread, int $team ): int {
		$p = $this->p;
		$rows = $this->db->get_col( $this->db->prepare(
			"SELECT o.order_id FROM `{$p}orders` o INNER JOIN `{$p}threads` t ON t.id=o.thread_id WHERE o.thread_id=%s AND t.team_id=%d AND o.order_id>0 LIMIT 2",
			$thread, $team
		) );
		return '' === $this->db->last_error && is_array( $rows ) && 1 === count( $rows ) ? (int) $rows[0] : 0;
	}

	/**
	 * Hilo de la identidad `account` verificada de un cliente (el más reciente). Es la prueba de titularidad cuando el pedido no
	 * tiene vínculo con un hilo. Una identidad sin verificar, o con verificación futura, no cuenta.
	 *
	 * @param int $customer_id Cliente de WooCommerce.
	 * @return array{thread_id:string,team_id:int,channel:string}|null
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function account( int $customer_id ): ?array {
		if ( $customer_id < 1 ) {
			return null;
		}
		$p   = $this->p;
		$row = $this->db->get_row(
			$this->db->prepare(
				"SELECT t.id AS thread_id,t.team_id,i.channel FROM `{$p}identities` i INNER JOIN `{$p}threads` t ON t.identity_id=i.id WHERE i.customer_id=%d AND i.verified_at IS NOT NULL AND i.verified_at<=UTC_TIMESTAMP(6) ORDER BY t.last_activity_at DESC,t.id DESC LIMIT 1",
				$customer_id
			),
			ARRAY_A
		);
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'tracking_read_failed' );
		}
		return null === $row ? null : array(
			'thread_id' => (string) $row['thread_id'],
			'team_id'   => (int) $row['team_id'],
			'channel'   => (string) $row['channel'],
		);
	}

	/**
	 * Fija la última guía avisada del pedido. Se inserta la fila del pedido; si ya existía, una actualización condicional la
	 * cambia solo si la huella es otra. Un proceso que llega mientras otro escribe espera su confirmación y ve el resultado.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $key Huella hexadecimal de 64 caracteres (`OnTracking::fingerprint`).
	 * @param string $thread_id Hilo que recibe el aviso.
	 * @return string FIRST, CHANGED o SAME.
	 * @throws InvalidArgumentException Si la huella o el hilo no son válidos. Una falla de MySQL sale como RuntimeException.
	 */
	public function claim( int $order_id, string $key, string $thread_id ): string {
		if ( 1 !== preg_match( '/^[0-9a-f]{64}$/D', $key ) || $order_id < 1 || 1 !== preg_match( '/^[A-Za-z0-9-]{36}$/D', $thread_id ) ) {
			throw new InvalidArgumentException( 'invalid_tracking_key' );
		}
		return $this->work->run_or_join(
			function () use ( $key, $order_id, $thread_id ): string {
				$token = self::uuid();
				// Una sola sentencia: la inserción toma el bloqueo exclusivo de la fila existente (no el compartido), así que dos
				// procesos no se interbloquean al actualizarla. La ficha de resultado (`result_ref`) solo cambia si la guía cambia:
				// con ella se distingue una inserción de una fila sin cambios aunque el servidor cuente las filas de otro modo.
				$done = $this->db->query(
					$this->db->prepare(
						"INSERT INTO `{$this->events}` (id,dedupe_key,kind,thread_id,body_digest,result_ref,state,received_at,occurred_at,expires_at) VALUES (%s,UNHEX(%s),%s,%s,UNHEX(%s),%s,'stored',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),DATE_ADD(UTC_TIMESTAMP(6),INTERVAL %d DAY)) ON DUPLICATE KEY UPDATE result_ref=IF(body_digest=VALUES(body_digest),result_ref,VALUES(result_ref)),thread_id=IF(body_digest=VALUES(body_digest),thread_id,VALUES(thread_id)),occurred_at=IF(body_digest=VALUES(body_digest),occurred_at,VALUES(occurred_at)),expires_at=IF(body_digest=VALUES(body_digest),expires_at,VALUES(expires_at)),body_digest=VALUES(body_digest)",
						self::uuid(),
						self::order_key( $order_id ),
						self::KIND,
						$thread_id,
						$key,
						$token,
						self::RETENTION_DAYS
					)
				);
				if ( false === $done ) {
					throw new RuntimeException( 'tracking_write_failed' );
				}
				if ( 2 === (int) $done ) {
					return self::CHANGED;
				}
				$mine = $this->db->get_var( $this->db->prepare( "SELECT result_ref FROM `{$this->events}` WHERE dedupe_key=UNHEX(%s) AND kind=%s FOR UPDATE", self::order_key( $order_id ), self::KIND ) );
				if ( '' !== $this->db->last_error || null === $mine ) {
					throw new RuntimeException( 'tracking_write_failed' );
				}
				return $mine === $token ? self::FIRST : self::SAME;
			}
		);
	}

	/**
	 * Deja la huella terminal de un pedido y una guía: no se avisa ni se reintenta mientras la guía no cambie.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $digest Resumen hexadecimal del código y el enlace guardados.
	 * @param string $reason Motivo corto (`a-z`, hasta 12 letras).
	 * @throws InvalidArgumentException Si el pedido, el resumen o el motivo no son válidos. Una falla de MySQL sale como RuntimeException.
	 */
	public function skip( int $order_id, string $digest, string $reason ): void {
		if ( $order_id < 1 || 1 !== preg_match( '/^[0-9a-f]{64}$/D', $digest ) || 1 !== preg_match( '/^[a-z]{1,12}$/D', $reason ) ) {
			throw new InvalidArgumentException( 'invalid_tracking_skip' );
		}
		$this->work->run_or_join(
			function () use ( $order_id, $digest, $reason ): void {
				$conn = $this->work->connection_id();
				$done = $this->db->query(
					$this->db->prepare(
						"INSERT INTO `{$this->events}` (id,dedupe_key,kind,body_digest,state,received_at,occurred_at,expires_at) SELECT %s,UNHEX(%s),%s,UNHEX(%s),%s,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),DATE_ADD(UTC_TIMESTAMP(6),INTERVAL %d DAY) FROM DUAL WHERE CONNECTION_ID()={$conn}",
						self::uuid(),
						self::skip_key( $order_id, $digest ),
						self::SKIPPED,
						self::order_key( $order_id ),
						'skipped_' . $reason,
						self::RETENTION_DAYS
					)
				);
				if ( false === $done && ! str_contains( $this->db->last_error, 'Duplicate entry' ) ) {
					throw new RuntimeException( 'tracking_write_failed' );
				}
			}
		);
	}

	/**
	 * Pedidos de los últimos días con guía avisable sin avisar. Es solo un filtro barato para el barrido: `OnTracking::handle()`
	 * vuelve a validar todo. Lee la fila de pagos verificados del chat, así que solo ve pedidos vinculados. Recorre las páginas
	 * hasta llenar el límite, sin que los pedidos ya avisados o con huella terminal ocupen sitio, y lee como mucho `max_reads`
	 * pedidos por llamada.
	 *
	 * @param int     $limit Máximo de pedidos.
	 * @param int     $days Antigüedad máxima de la fila, en días.
	 * @param Closure $key_of Recibe la lectura del pedido y devuelve su huella, o null si la guía no es avisable.
	 * @return list<int>
	 * @throws InvalidArgumentException Si el límite o los días no son válidos.
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function pending( int $limit, int $days, Closure $key_of ): array {
		if ( $limit < 1 || $limit > 200 || $days < 1 || $days > 60 ) {
			throw new InvalidArgumentException( 'invalid_sweep_window' );
		}
		$found = array();
		$reads = 0;
		$more  = true;
		for ( $page = 0; $page < self::SWEEP_PAGES && $more && $reads < $this->max_reads; ++$page ) {
			$ids = $this->db->get_col(
				$this->db->prepare(
					"SELECT order_id FROM `{$this->p}orders` WHERE verified_payment_key IS NOT NULL AND requires_review=0 AND updated_at>=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL %d DAY) ORDER BY updated_at DESC,order_id DESC LIMIT %d OFFSET %d",
					$days,
					self::SWEEP_PAGE,
					$page * self::SWEEP_PAGE
				)
			);
			if ( '' !== $this->db->last_error ) {
				throw new RuntimeException( 'tracking_read_failed' );
			}
			foreach ( $ids as $id ) {
				if ( $reads >= $this->max_reads ) {
					break;
				}
				++$reads;
				$order = $this->order( (int) $id );
				$key   = null === $order ? null : $key_of( $order );
				if ( null !== $key && ! $this->settled( (int) $id, $key, hash( 'sha256', $order['code'] . "\n" . $order['link'] ) ) ) {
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

	/**
	 * Deja una nota interna en el pedido. Es secundaria: una falla no deshace el aviso.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $text Nota, sin el código completo de la guía.
	 */
	public function note( int $order_id, string $text ): void {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( is_object( $order ) && method_exists( $order, 'add_order_note' ) ) {
			$order->add_order_note( $text );
		}
	}

	/**
	 * Marca que el pedido tiene un caso de posventa abierto. Idempotente. Las promociones y las solicitudes de reseña se
	 * suspenden mientras la marca exista (`OnTracking::promotions_suspended`). Quien abre y cierra el caso es POS02 y POS04.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $reason Código corto del motivo (`a-z0-9_`).
	 * @return bool True si el pedido existe y quedó marcado.
	 */
	public function open_case( int $order_id, string $reason ): bool {
		$order = $this->writable( $order_id );
		if ( null === $order || 1 !== preg_match( '/^[a-z0-9_]{1,32}$/D', $reason ) ) {
			return false;
		}
		$order->update_meta_data( self::CASE_META, $reason );
		$order->save();
		return true;
	}

	/**
	 * Quita la marca de caso abierto. Idempotente.
	 *
	 * @param int $order_id Pedido.
	 * @return bool True si el pedido existe y quedó sin marca.
	 */
	public function close_case( int $order_id ): bool {
		$order = $this->writable( $order_id );
		if ( null === $order ) {
			return false;
		}
		$order->delete_meta_data( self::CASE_META );
		$order->save();
		return true;
	}

	/**
	 * Marca el pedido con una solicitud de cambio de dirección del chat (`instante|solicitud`, sin la dirección). La lee la pantalla de
	 * Pedidos BSC para avisar a la bodega antes de despachar.
	 *
	 * @param int $order_id Pedido.
	 * @param int $at Instante Unix.
	 * @param int $request_id Solicitud del chat.
	 */
	public function mark_address_change( int $order_id, int $at, int $request_id ): bool {
		$order = $this->writable( $order_id );
		if ( null === $order || $at < 1 || $request_id < 1 ) {
			return false;
		}
		$order->update_meta_data( self::ADDRESS_META, $at . '|' . $request_id );
		$order->save();
		return true;
	}

	/**
	 * Quita la marca de cambio de dirección. Idempotente.
	 *
	 * @param int $order_id Pedido.
	 */
	public function clear_address_change( int $order_id ): bool {
		$order = $this->writable( $order_id );
		if ( null === $order ) {
			return false;
		}
		$order->delete_meta_data( self::ADDRESS_META );
		$order->save();
		return true;
	}

	/**
	 * La marca de cambio de dirección del pedido.
	 *
	 * @param int $order_id Pedido.
	 * @return array{at:int,request:int}|null
	 */
	public function address_change( int $order_id ): ?array {
		$order = $this->writable( $order_id );
		if ( null === $order ) {
			return null;
		}
		$order->read_meta_data( true );
		$value = (string) $order->get_meta( self::ADDRESS_META, true );
		return 1 === preg_match( '/^([1-9][0-9]{0,11})\|([1-9][0-9]{0,11})$/D', $value, $m ) ? array(
			'at'      => (int) $m[1],
			'request' => (int) $m[2],
		) : null;
	}

	/**
	 * Si el pedido tiene un caso abierto.
	 *
	 * @param int $order_id Pedido.
	 */
	public function case_open( int $order_id ): bool {
		$read = $this->order( $order_id );
		return null !== $read && $read['case_open'];
	}

	/**
	 * Pedido de WooCommerce por el CRUD, solo si el entorno lo permite.
	 *
	 * @param int $order_id Pedido.
	 */
	private function writable( int $order_id ): ?object {
		if ( $order_id < 1 || ! function_exists( 'wc_get_order' ) ) {
			return null;
		}
		$order = wc_get_order( $order_id );
		return is_object( $order ) && method_exists( $order, 'update_meta_data' ) ? $order : null;
	}

	/**
	 * Si la guía ya es la última avisada del pedido o tiene huella terminal.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $key Huella hexadecimal de la guía.
	 * @param string $digest Resumen del código y el enlace guardados.
	 * @throws RuntimeException Si falla la lectura.
	 */
	private function settled( int $order_id, string $key, string $digest ): bool {
		$found = $this->db->get_var(
			$this->db->prepare(
				"SELECT 1 FROM `{$this->events}` WHERE (dedupe_key=UNHEX(%s) AND kind=%s AND body_digest=UNHEX(%s)) OR dedupe_key=UNHEX(%s) LIMIT 1",
				self::order_key( $order_id ),
				self::KIND,
				$key,
				self::skip_key( $order_id, $digest )
			)
		);
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'tracking_read_failed' );
		}
		return null !== $found;
	}

	/**
	 * Clave que agrupa las huellas de un mismo pedido sin guardar su número.
	 *
	 * @param int $order_id Pedido.
	 */
	private static function order_key( int $order_id ): string {
		return hash( 'sha256', 'bsc-chat-tracking-order|' . $order_id );
	}

	/**
	 * Clave de la huella terminal de un pedido y una guía.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $digest Resumen del código y el enlace guardados.
	 */
	private static function skip_key( int $order_id, string $digest ): string {
		return hash( 'sha256', 'bsc-chat-tracking-skip|' . $order_id . '|' . $digest );
	}

	/** Identificador de 36 caracteres con el formato de la base. */
	private static function uuid(): string {
		$h = bin2hex( random_bytes( 16 ) );
		return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-4' . substr( $h, 13, 3 ) . '-8' . substr( $h, 17, 3 ) . '-' . substr( $h, 20, 12 );
	}
}
