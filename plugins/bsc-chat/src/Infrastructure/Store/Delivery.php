<?php
/**
 * Pregunta de entrega, respuesta y caso de un pedido.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Ports\CarrierGateway;
use BSC\Chat\Ports\DeliveryLedger;
use BSC\Chat\Ports\LateDeliveryLedger;
use BSC\Chat\Ports\ShipmentLedger;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/**
 * Adaptador de `AskAboutDelivery`, `RecordDeliveryReply` y `OpenIssue`.
 *
 * Lee el pedido y la titularidad con `Tracking` (la misma lectura de POS01, sin duplicarla) y escribe solo en filas de
 * `bsc_chat_events` de clase `order.delivery` (una por pedido) y `order.delivery.case` (una por pedido y motivo), y en las marcas
 * y notas propias del pedido. La marca de caso abierto es la de `Tracking::open_case()`: la misma que consulta
 * `OnTracking::promotions_suspended()`. VT15 (`LateDeliveryLedger`) añade `order.delivery.late`, una fila por pedido y guía con la
 * alerta interna de retraso. No lee correo, no toca el estado del pedido, no envía correo y no llama a ninguna red.
 * Ningún procesador de eventos toma estas filas (`state` es `asked`, `received`, `issue`, `open`, `requested`, `issued`, `picked_up`,
 * `in_transit` o `delivered`).
 *
 * ENV01 (`ShipmentLedger`): una fila `order.shipment` por pedido que solo avanza y fija la huella de la guía, y una fila
 * `order.shipment.review` por pedido y motivo. `ship_facts()` lee la dirección y el teléfono solo para decir si están completos y
 * armar el envío de la transportadora; nunca los devuelve a la evidencia ni a las notas.
 */
final class Delivery implements DeliveryLedger, LateDeliveryLedger, ShipmentLedger {
	/** Clase de la fila del ciclo de pregunta. */
	public const KIND = 'order.delivery';
	/** Clase de la fila de cada caso. */
	public const CASE_KIND = 'order.delivery.case';
	/** Marca del pedido con el origen de la confirmación de recepción. */
	public const ORIGIN_META = '_bsc_chat_delivery_origin';
	/** Clase de la fila del despacho (ENV01), una por pedido. */
	public const SHIP_KIND = 'order.shipment';
	/** Clase de la fila de cada motivo de revisión del despacho. */
	public const SHIP_REVIEW_KIND = 'order.shipment.review';
	/** Clase de la fila de la alerta interna de retraso, una por pedido y guía (VT15). */
	public const LATE_KIND = 'order.delivery.late';

	/** Días que se conserva una fila antes de que la retención del módulo pueda borrarla. */
	private const RETENTION_DAYS = 400;
	/** Filas por página y páginas máximas por llamada. */
	private const PAGE  = 100;
	private const PAGES = 10;
	/** Lecturas de pedido por pasada, por defecto. */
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
	 * Recibe la conexión compartida con las transacciones y el adaptador del pedido de POS01.
	 *
	 * @param wpdb       $db Conexión de WordPress.
	 * @param UnitOfWork $work Transacciones cortas sobre esa conexión.
	 * @param Tracking   $tracking Lectura del pedido, titularidad y marca de caso.
	 * @param int        $max_reads Lecturas de pedido por pasada (1 a 5000).
	 * @throws InvalidArgumentException Si la conexión o el prefijo no son seguros.
	 */
	public function __construct( private readonly wpdb $db, private readonly UnitOfWork $work, private readonly Tracking $tracking, private readonly int $max_reads = self::MAX_READS ) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]{1,45}$/D', $db->prefix ) || $max_reads < 1 || $max_reads > 5000 ) {
			throw new InvalidArgumentException( 'invalid_database' );
		}
		$this->p      = $db->prefix . 'bsc_chat_';
		$this->events = $this->p . 'events';
	}

	/**
	 * Relee el pedido sin escribir.
	 *
	 * @param int $order_id Pedido.
	 */
	public function order( int $order_id ): ?array {
		return $this->tracking->order( $order_id );
	}

	/**
	 * Hilo con titularidad comprobada sobre el pedido, o null.
	 *
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $order Lectura del pedido.
	 * @return array{thread_id:string,team_id:int,channel:string}|null
	 */
	public function owner( int $order_id, array $order ): ?array {
		$link = $this->tracking->link( $order_id );
		if ( is_array( $link ) ) {
			if ( $link['review'] || '' === (string) $order['thread_mark'] || $order['thread_mark'] !== $link['thread_id'] ) {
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
		if ( (int) $order['customer_id'] < 1 ) {
			return null;
		}
		return $this->tracking->account( (int) $order['customer_id'] );
	}

	/**
	 * Fila del ciclo de pregunta.
	 *
	 * @param int  $order_id Pedido.
	 * @param bool $lock Si bloquea la fila.
	 * @return array{state:string,thread_id:string,key:string}|null
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function row( int $order_id, bool $lock = false ): ?array {
		if ( $order_id < 1 ) {
			return null;
		}
		$row = $this->db->get_row(
			$this->db->prepare(
				"SELECT state,thread_id,HEX(body_digest) AS digest FROM `{$this->events}` WHERE dedupe_key=UNHEX(%s) AND kind=%s" . ( $lock ? ' FOR UPDATE' : '' ),
				self::order_key( $order_id ),
				self::KIND
			),
			ARRAY_A
		);
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'delivery_read_failed' );
		}
		return null === $row ? null : array(
			'state'     => (string) $row['state'],
			'thread_id' => (string) $row['thread_id'],
			'key'       => strtolower( (string) $row['digest'] ),
		);
	}

	/**
	 * Pedido con una pregunta de entrega abierta (`asked`) en el hilo, para dirigir un texto libre de la clienta.
	 *
	 * La fila solo guarda la huella del pedido, así que se cruza con los pedidos del hilo (`bsc_chat_orders`). Con más de uno abierto
	 * toma el de la pregunta más reciente.
	 *
	 * @param string $thread_id Hilo.
	 * @return int|null Pedido, o nulo si el hilo no tiene una pregunta abierta.
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function asked_order( string $thread_id ): ?int {
		if ( 1 !== preg_match( '/^[A-Za-z0-9-]{36}$/D', $thread_id ) ) {
			return null;
		}
		$id = $this->db->get_var(
			$this->db->prepare(
				"SELECT o.order_id FROM `{$this->p}orders` o JOIN `{$this->events}` e ON e.dedupe_key=UNHEX(SHA2(CONCAT('bsc-chat-delivery-order|',o.order_id),256)) AND e.kind=%s AND e.state=%s WHERE e.thread_id=%s AND o.thread_id=%s ORDER BY e.occurred_at DESC,o.order_id DESC LIMIT 1",
				self::KIND,
				self::ASKED,
				$thread_id,
				$thread_id
			)
		);
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'delivery_read_failed' );
		}
		return null === $id ? null : (int) $id;
	}

	/**
	 * Escribe la fila `asked`, una sola por pedido.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $key Huella de la guía vigente.
	 * @param string $thread_id Hilo.
	 * @return string FIRST o SAME.
	 * @throws InvalidArgumentException Si los datos no son válidos. Una falla de MySQL sale como RuntimeException.
	 */
	public function ask( int $order_id, string $key, string $thread_id ): string {
		if ( 1 !== preg_match( '/^[0-9a-f]{64}$/D', $key ) || $order_id < 1 || 1 !== preg_match( '/^[A-Za-z0-9-]{36}$/D', $thread_id ) ) {
			throw new InvalidArgumentException( 'invalid_delivery_ask' );
		}
		return $this->once( self::order_key( $order_id ), self::KIND, self::ASKED, $thread_id, $key, 0 );
	}

	/**
	 * Mueve la fila de estado con una actualización condicional.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $state RECEIVED o ISSUE.
	 * @param int    $actor_id Asesora, o cero.
	 * @return string CHANGED, SAME, CONFLICT o MISSING.
	 * @throws InvalidArgumentException Si el estado no es válido. Una falla de MySQL sale como RuntimeException.
	 */
	public function answer( int $order_id, string $state, int $actor_id ): string {
		if ( $order_id < 1 || $actor_id < 0 || ! in_array( $state, array( self::RECEIVED, self::ISSUE ), true ) ) {
			throw new InvalidArgumentException( 'invalid_delivery_answer' );
		}
		return $this->work->run_or_join(
			function () use ( $order_id, $state, $actor_id ): string {
				$from = self::RECEIVED === $state ? "'asked'" : "'asked','received'";
				$done = $this->db->query(
					$this->db->prepare(
						"UPDATE `{$this->events}` SET state=%s,actor_id=" . ( $actor_id > 0 ? '%d' : 'NULL' ) . ",occurred_at=UTC_TIMESTAMP(6) WHERE dedupe_key=UNHEX(%s) AND kind=%s AND state IN ({$from})",
						...( $actor_id > 0 ? array( $state, $actor_id, self::order_key( $order_id ), self::KIND ) : array( $state, self::order_key( $order_id ), self::KIND ) )
					)
				);
				if ( false === $done ) {
					throw new RuntimeException( 'delivery_write_failed' );
				}
				if ( (int) $done > 0 ) {
					return self::CHANGED;
				}
				$row = $this->row( $order_id, true );
				if ( null === $row ) {
					return self::MISSING;
				}
				return $row['state'] === $state ? self::SAME : self::CONFLICT;
			}
		);
	}

	/**
	 * Escribe el caso del pedido y el motivo.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $reason Motivo.
	 * @param string $thread_id Hilo.
	 * @param int    $actor_id Responsable, o cero.
	 * @return string FIRST o SAME.
	 * @throws InvalidArgumentException Si los datos no son válidos. Una falla de MySQL sale como RuntimeException.
	 */
	public function claim_case( int $order_id, string $reason, string $thread_id, int $actor_id ): string {
		if ( $order_id < 1 || $actor_id < 0 || 1 !== preg_match( '/^[a-z][a-z0-9_]{0,31}$/D', $reason ) || 1 !== preg_match( '/^[A-Za-z0-9-]{36}$/D', $thread_id ) ) {
			throw new InvalidArgumentException( 'invalid_delivery_case' );
		}
		return $this->once( hash( 'sha256', 'bsc-chat-delivery-case|' . $order_id . '|' . $reason ), self::CASE_KIND, 'open', $thread_id, self::order_key( $order_id ), $actor_id );
	}

	/**
	 * Marca el pedido con un caso abierto, con la misma marca que `OnTracking::promotions_suspended()`.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $reason Motivo.
	 */
	public function mark_case( int $order_id, string $reason ): bool {
		return $this->tracking->open_case( $order_id, $reason );
	}

	/**
	 * Guarda la confirmación con su origen y fecha, sin pisar una anterior.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $origin Origen.
	 * @param int    $at Marca Unix.
	 */
	public function confirm( int $order_id, string $origin, int $at ): bool {
		$order = $this->writable( $order_id );
		if ( null === $order || $at < 1 || 1 !== preg_match( '/^[a-z_]{1,16}$/D', $origin ) ) {
			return false;
		}
		if ( '' !== (string) $order->get_meta( Tracking::DELIVERY_META, true ) ) {
			return true;
		}
		$order->update_meta_data( Tracking::DELIVERY_META, gmdate( 'Y-m-d\TH:i:s\Z', $at ) );
		$order->update_meta_data( self::ORIGIN_META, $origin );
		$order->save();
		return true;
	}

	/**
	 * Confirmación guardada en el pedido, solo lectura.
	 *
	 * @param int $order_id Pedido.
	 * @return array{at:string,origin:string}|null
	 */
	public function confirmation( int $order_id ): ?array {
		$order = $this->writable( $order_id );
		if ( null === $order ) {
			return null;
		}
		$at = (string) $order->get_meta( Tracking::DELIVERY_META, true );
		return '' === $at ? null : array(
			'at'     => $at,
			'origin' => (string) $order->get_meta( self::ORIGIN_META, true ),
		);
	}

	/**
	 * Nota interna del pedido.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $text Nota.
	 */
	public function note( int $order_id, string $text ): void {
		$this->tracking->note( $order_id, $text );
	}

	/**
	 * Pedidos del chat sin fila de pregunta cuyo plazo ya venció.
	 *
	 * @param int     $limit Máximo de pedidos.
	 * @param int     $days Antigüedad máxima de la fila, en días.
	 * @param Closure $due_of Decide si toca preguntar.
	 * @return list<int>
	 * @throws InvalidArgumentException Si el límite o los días no son válidos.
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function candidates( int $limit, int $days, Closure $due_of ): array {
		if ( $limit < 1 || $limit > 200 || $days < 1 || $days > 60 ) {
			throw new InvalidArgumentException( 'invalid_sweep_window' );
		}
		$found = array();
		$reads = 0;
		$more  = true;
		for ( $page = 0; $page < self::PAGES && $more && $reads < $this->max_reads; ++$page ) {
			$ids = $this->db->get_col(
				$this->db->prepare(
					"SELECT o.order_id FROM `{$this->p}orders` o LEFT JOIN `{$this->events}` e ON e.dedupe_key=UNHEX(SHA2(CONCAT('bsc-chat-delivery-order|',o.order_id),256)) AND e.kind=%s WHERE o.verified_payment_key IS NOT NULL AND o.requires_review=0 AND o.updated_at>=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL %d DAY) AND e.id IS NULL ORDER BY o.updated_at DESC,o.order_id DESC LIMIT %d OFFSET %d",
					self::KIND,
					$days,
					self::PAGE,
					$page * self::PAGE
				)
			);
			if ( '' !== $this->db->last_error ) {
				throw new RuntimeException( 'delivery_read_failed' );
			}
			foreach ( $ids as $id ) {
				if ( $reads >= $this->max_reads ) {
					break;
				}
				++$reads;
				$order = $this->order( (int) $id );
				if ( null !== $order && true === $due_of( $order ) ) {
					$found[] = (int) $id;
					if ( count( $found ) >= $limit ) {
						break;
					}
				}
			}
			$more = count( $found ) < $limit && count( $ids ) >= self::PAGE;
		}
		return $found;
	}

	/**
	 * Si ya hay alerta de retraso para el pedido y esa guía (VT15).
	 *
	 * @param int    $order_id Pedido.
	 * @param string $key Huella de la guía.
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function late_seen( int $order_id, string $key ): bool {
		if ( $order_id < 1 || 1 !== preg_match( '/^[0-9a-f]{64}$/D', $key ) ) {
			return false;
		}
		$found = $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM `{$this->events}` WHERE dedupe_key=UNHEX(%s) AND kind=%s", self::late_key( $order_id, $key ), self::LATE_KIND ) );
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'delivery_read_failed' );
		}
		return (int) $found > 0;
	}

	/**
	 * Escribe la alerta de retraso del pedido y la guía, una sola vez (VT15). La fila no guarda el número del pedido ni la guía:
	 * solo la huella de ambos y, en el resumen, la huella del pedido para agruparla.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $key Huella de la guía.
	 * @return string FIRST o SAME.
	 * @throws InvalidArgumentException Si los datos no son válidos. Una falla de MySQL sale como RuntimeException.
	 */
	public function flag_late( int $order_id, string $key ): string {
		if ( $order_id < 1 || 1 !== preg_match( '/^[0-9a-f]{64}$/D', $key ) ) {
			throw new InvalidArgumentException( 'invalid_delivery_late' );
		}
		return $this->once_row( self::late_key( $order_id, $key ), self::LATE_KIND, 'open', null, self::order_key( $order_id ) ) ? self::FIRST : self::SAME;
	}

	/**
	 * Pedidos del chat sin recepción confirmada ni caso en la fila de la pregunta, para `DeliveryWatch` (VT15).
	 *
	 * @param int     $limit Máximo de pedidos.
	 * @param int     $days Antigüedad máxima de la fila, en días.
	 * @param Closure $due_of Decide si vale revisarlo.
	 * @return list<int>
	 * @throws InvalidArgumentException Si el límite o los días no son válidos.
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function late_candidates( int $limit, int $days, Closure $due_of ): array {
		if ( $limit < 1 || $limit > 200 || $days < 1 || $days > 60 ) {
			throw new InvalidArgumentException( 'invalid_sweep_window' );
		}
		$found = array();
		$reads = 0;
		$more  = true;
		for ( $page = 0; $page < self::PAGES && $more && $reads < $this->max_reads; ++$page ) {
			$ids = $this->db->get_col(
				$this->db->prepare(
					"SELECT o.order_id FROM `{$this->p}orders` o LEFT JOIN `{$this->events}` e ON e.dedupe_key=UNHEX(SHA2(CONCAT('bsc-chat-delivery-order|',o.order_id),256)) AND e.kind=%s AND e.state IN ('received','issue') WHERE o.verified_payment_key IS NOT NULL AND o.requires_review=0 AND o.updated_at>=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL %d DAY) AND e.id IS NULL ORDER BY o.updated_at DESC,o.order_id DESC LIMIT %d OFFSET %d",
					self::KIND,
					$days,
					self::PAGE,
					$page * self::PAGE
				)
			);
			if ( '' !== $this->db->last_error ) {
				throw new RuntimeException( 'delivery_read_failed' );
			}
			foreach ( $ids as $id ) {
				if ( $reads >= $this->max_reads ) {
					break;
				}
				++$reads;
				$order = $this->order( (int) $id );
				if ( null !== $order && true === $due_of( $order ) ) {
					$found[] = (int) $id;
					if ( count( $found ) >= $limit ) {
						break;
					}
				}
			}
			$more = count( $found ) < $limit && count( $ids ) >= self::PAGE;
		}
		return $found;
	}

	/**
	 * Clave de la alerta de retraso de un pedido y una guía.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $key Huella de la guía.
	 */
	private static function late_key( int $order_id, string $key ): string {
		return hash( 'sha256', 'bsc-chat-delivery-late|' . $order_id . '|' . $key );
	}

	/**
	 * Transportadora del despacho (ENV01). Hoy solo existe la de ensayo, que no usa red y nunca es real (`live()` es falso): el despacho
	 * sigue en modo manual hasta que Operaciones confirme un contrato y se añada aquí su adaptador. `Module` no elige adaptador.
	 */
	public static function carrier(): CarrierGateway {
		return new CarrierSandbox();
	}

	/**
	 * Hechos del pedido para decidir el despacho. Solo lectura: nunca devuelve nombre, teléfono ni dirección, solo si están completos.
	 *
	 * @param int $order_id Pedido.
	 */
	public function ship_facts( int $order_id ): ?array {
		$read = $this->tracking->order( $order_id );
		$wc   = null === $read ? null : $this->writable( $order_id );
		if ( null === $read || null === $wc ) {
			return null;
		}
		$wc->read_meta_data( true );
		$text   = static fn( string $method ): string => method_exists( $wc, $method ) ? trim( (string) $wc->$method() ) : '';
		$line   = '' !== $text( 'get_shipping_address_1' ) ? $text( 'get_shipping_address_1' ) : $text( 'get_billing_address_1' );
		$city   = '' !== $text( 'get_shipping_city' ) ? $text( 'get_shipping_city' ) : $text( 'get_billing_city' );
		$region = '' !== $text( 'get_shipping_state' ) ? $text( 'get_shipping_state' ) : $text( 'get_billing_state' );
		$phone  = (string) preg_replace( '/\D+/', '', $text( 'get_billing_phone' ) );
		$phone  = strlen( $phone ) > 10 ? substr( $phone, -10 ) : $phone;
		$name   = '' !== $text( 'get_shipping_first_name' ) ? trim( $text( 'get_shipping_first_name' ) . ' ' . $text( 'get_shipping_last_name' ) ) : trim( $text( 'get_billing_first_name' ) . ' ' . $text( 'get_billing_last_name' ) );
		$hold   = (string) $wc->get_meta( WooCheckout::HOLD, true );
		$total  = (int) round( (float) ( method_exists( $wc, 'get_total' ) ? $wc->get_total() : 0 ) );
		$method = method_exists( $wc, 'get_payment_method' ) ? (string) $wc->get_payment_method() : '';
		return array(
			'id'              => $order_id,
			'status'          => $read['status'],
			'kind'            => $read['kind'],
			'customer_id'     => $read['customer_id'],
			'thread_mark'     => $read['thread_mark'],
			'method'          => $method,
			'paid'            => $read['paid'],
			'cod_state'       => (string) $wc->get_meta( CodConfirmations::META_STATE, true ),
			'payment_review'  => '' !== (string) $wc->get_meta( '_bsc_payment_review_required', true ),
			'stock_review'    => '' !== (string) $wc->get_meta( '_bsc_stock_review_required', true ),
			'address_ok'      => strlen( $line ) >= 5 && '' !== $city && '' !== $region && 10 === strlen( $phone ),
			'address_blocked' => null !== $this->tracking->address_change( $order_id ) || ( '' !== $hold && $hold !== (string) $wc->get_meta( WooCheckout::RELEASE, true ) ),
			'case_open'       => $read['case_open'],
			'code'            => $read['code'],
			'link'            => $read['link'],
			'shipment'        => array(
				'city_code'      => (string) $wc->get_meta( '_bsc_city_code', true ),
				'recipient_name' => $name,
				'phone'          => $phone,
				'address'        => $line,
				'declared_value' => max( 0, $total ),
				'weight_grams'   => max( 100, (int) $wc->get_meta( '_bsc_weight_grams', true ) ),
				'pieces'         => 1,
				'cod_amount'     => 'cod' === $method ? max( 0, $total ) : 0,
			),
		);
	}

	/**
	 * Fila del despacho del pedido.
	 *
	 * @param int $order_id Pedido.
	 * @return array{state:string,key:string}|null
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function ship_row( int $order_id ): ?array {
		if ( $order_id < 1 ) {
			return null;
		}
		$row = $this->db->get_row(
			$this->db->prepare( "SELECT state,LOWER(HEX(body_digest)) AS digest FROM `{$this->events}` WHERE dedupe_key=UNHEX(%s) AND kind=%s", self::ship_key( $order_id ), self::SHIP_KIND ),
			ARRAY_A
		);
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'shipment_read_failed' );
		}
		return null === $row ? null : array(
			'state' => (string) $row['state'],
			'key'   => (string) ( $row['digest'] ?? '' ),
		);
	}

	/**
	 * Crea la solicitud de guía, una por pedido.
	 *
	 * @param int         $order_id Pedido.
	 * @param string|null $thread_id Hilo.
	 * @throws InvalidArgumentException Si los datos no son válidos.
	 */
	public function ship_request( int $order_id, ?string $thread_id ): string {
		if ( $order_id < 1 || ( null !== $thread_id && 1 !== preg_match( '/^[A-Za-z0-9-]{36}$/D', $thread_id ) ) ) {
			throw new InvalidArgumentException( 'invalid_shipment_request' );
		}
		return $this->once_row( self::ship_key( $order_id ), self::SHIP_KIND, 'requested', $thread_id, null ) ? self::CREATED : self::EXISTS;
	}

	/**
	 * Avanza el estado con una escritura condicional. La guía se fija la primera vez y no se reemplaza.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $state Estado de `FLOW`.
	 * @param string $key Huella de la guía.
	 * @throws InvalidArgumentException Si los datos no son válidos.
	 */
	public function ship_advance( int $order_id, string $state, string $key ): string {
		$to = array_search( $state, self::FLOW, true );
		if ( $order_id < 1 || false === $to || 1 !== preg_match( '/^[0-9a-f]{64}$/D', $key ) ) {
			throw new InvalidArgumentException( 'invalid_shipment_advance' );
		}
		return $this->work->run_or_join(
			function () use ( $order_id, $state, $key, $to ): string {
				$lower = "'" . implode( "','", array_slice( self::FLOW, 0, (int) $to ) ) . "'";
				$done  = $this->db->query(
					$this->db->prepare(
						"UPDATE `{$this->events}` SET state=%s,body_digest=UNHEX(%s),occurred_at=UTC_TIMESTAMP(6) WHERE dedupe_key=UNHEX(%s) AND kind=%s AND state IN ({$lower}) AND (body_digest IS NULL OR body_digest=UNHEX(%s))",
						$state,
						$key,
						self::ship_key( $order_id ),
						self::SHIP_KIND,
						$key
					)
				);
				if ( false === $done ) {
					throw new RuntimeException( 'shipment_write_failed' );
				}
				if ( (int) $done > 0 ) {
					return self::ADVANCED;
				}
				$row = $this->db->get_row( $this->db->prepare( "SELECT state,LOWER(HEX(body_digest)) AS digest FROM `{$this->events}` WHERE dedupe_key=UNHEX(%s) AND kind=%s FOR UPDATE", self::ship_key( $order_id ), self::SHIP_KIND ), ARRAY_A );
				if ( '' !== $this->db->last_error ) {
					throw new RuntimeException( 'shipment_read_failed' );
				}
				if ( null === $row ) {
					return self::ABSENT;
				}
				if ( '' !== (string) ( $row['digest'] ?? '' ) && (string) $row['digest'] !== $key ) {
					return self::DIFFERENT;
				}
				$at = array_search( (string) $row['state'], self::FLOW, true );
				return false !== $at && $at === $to ? self::EXISTS : self::STALE;
			}
		);
	}

	/**
	 * Registra un motivo de revisión, una vez por pedido y motivo.
	 *
	 * @param int         $order_id Pedido.
	 * @param string      $reason Motivo.
	 * @param string|null $thread_id Hilo.
	 * @throws InvalidArgumentException Si los datos no son válidos.
	 */
	public function ship_review( int $order_id, string $reason, ?string $thread_id ): string {
		if ( $order_id < 1 || 1 !== preg_match( '/^[a-z][a-z0-9_]{0,31}$/D', $reason ) || ( null !== $thread_id && 1 !== preg_match( '/^[A-Za-z0-9-]{36}$/D', $thread_id ) ) ) {
			throw new InvalidArgumentException( 'invalid_shipment_review' );
		}
		return $this->once_row( hash( 'sha256', 'bsc-chat-ship-review|' . $order_id . '|' . $reason ), self::SHIP_REVIEW_KIND, 'open', $thread_id, self::ship_key( $order_id ) ) ? self::CREATED : self::EXISTS;
	}

	/**
	 * Pedidos del chat sin solicitud de despacho que valen una lectura.
	 *
	 * @param int     $limit Máximo de pedidos.
	 * @param int     $days Antigüedad máxima, en días.
	 * @param Closure $due_of Recibe los hechos del pedido.
	 * @return list<int>
	 * @throws InvalidArgumentException Si la ventana no es válida.
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function ship_candidates( int $limit, int $days, Closure $due_of ): array {
		if ( $limit < 1 || $limit > 200 || $days < 1 || $days > 60 ) {
			throw new InvalidArgumentException( 'invalid_sweep_window' );
		}
		$found = array();
		$reads = 0;
		$more  = true;
		for ( $page = 0; $page < self::PAGES && $more && $reads < $this->max_reads; ++$page ) {
			$ids = $this->db->get_col(
				$this->db->prepare(
					"SELECT o.order_id FROM `{$this->p}orders` o LEFT JOIN `{$this->events}` e ON e.dedupe_key=UNHEX(SHA2(CONCAT('bsc-chat-ship-order|',o.order_id),256)) AND e.kind=%s WHERE o.requires_review=0 AND o.updated_at>=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL %d DAY) AND e.id IS NULL ORDER BY o.updated_at DESC,o.order_id DESC LIMIT %d OFFSET %d",
					self::SHIP_KIND,
					$days,
					self::PAGE,
					$page * self::PAGE
				)
			);
			if ( '' !== $this->db->last_error ) {
				throw new RuntimeException( 'shipment_read_failed' );
			}
			foreach ( $ids as $id ) {
				if ( $reads >= $this->max_reads ) {
					break;
				}
				++$reads;
				$facts = $this->ship_facts( (int) $id );
				if ( null !== $facts && true === $due_of( $facts ) ) {
					$found[] = (int) $id;
					if ( count( $found ) >= $limit ) {
						break;
					}
				}
			}
			$more = count( $found ) < $limit && count( $ids ) >= self::PAGE;
		}
		return $found;
	}

	/**
	 * Pedidos con despacho abierto (sin entregar) de los últimos 30 días.
	 *
	 * @param int $limit Máximo de pedidos (1 a 200).
	 * @return list<int>
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function ship_open( int $limit ): array {
		$ids = $this->db->get_col(
			$this->db->prepare(
				"SELECT o.order_id FROM `{$this->p}orders` o JOIN `{$this->events}` e ON e.dedupe_key=UNHEX(SHA2(CONCAT('bsc-chat-ship-order|',o.order_id),256)) AND e.kind=%s WHERE e.state IN ('requested','issued','picked_up','in_transit') AND e.received_at>=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 30 DAY) ORDER BY e.received_at DESC,o.order_id DESC LIMIT %d",
				self::SHIP_KIND,
				max( 1, min( 200, $limit ) )
			)
		);
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'shipment_read_failed' );
		}
		return array_map( 'intval', $ids );
	}

	/**
	 * Inserta una fila única por clave sin cambiarla si ya existe. Una ficha propia en `result_ref` distingue la inserción propia de
	 * la ajena aunque dos procesos corran a la vez.
	 *
	 * @param string      $dedupe Clave hexadecimal de 64 caracteres.
	 * @param string      $kind Clase de la fila.
	 * @param string      $state Estado inicial.
	 * @param string|null $thread_id Hilo, o null.
	 * @param string|null $digest Resumen hexadecimal de 64 caracteres, o null.
	 * @return bool Verdadero si esta llamada creó la fila.
	 * @throws RuntimeException Si falla la escritura.
	 */
	private function once_row( string $dedupe, string $kind, string $state, ?string $thread_id, ?string $digest ): bool {
		return $this->work->run_or_join(
			function () use ( $dedupe, $kind, $state, $thread_id, $digest ): bool {
				$token = self::uuid();
				$done  = $this->db->query(
					$this->db->prepare(
						'INSERT INTO `' . $this->events . '` (id,dedupe_key,kind,thread_id,body_digest,result_ref,state,received_at,occurred_at,expires_at) VALUES (%s,UNHEX(%s),%s,'
						. ( null === $thread_id ? 'NULL' : '%s' ) . ',' . ( null === $digest ? 'NULL' : 'UNHEX(%s)' )
						. ',%s,%s,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),DATE_ADD(UTC_TIMESTAMP(6),INTERVAL %d DAY)) ON DUPLICATE KEY UPDATE result_ref=result_ref',
						...array_merge( array( self::uuid(), $dedupe, $kind ), null === $thread_id ? array() : array( $thread_id ), null === $digest ? array() : array( $digest ), array( $token, $state, self::RETENTION_DAYS ) )
					)
				);
				if ( false === $done ) {
					throw new RuntimeException( 'shipment_write_failed' );
				}
				$mine = $this->db->get_var( $this->db->prepare( "SELECT result_ref FROM `{$this->events}` WHERE dedupe_key=UNHEX(%s) AND kind=%s FOR UPDATE", $dedupe, $kind ) );
				if ( '' !== $this->db->last_error || null === $mine ) {
					throw new RuntimeException( 'shipment_write_failed' );
				}
				return $mine === $token;
			}
		);
	}

	/**
	 * Clave que agrupa la fila de despacho de un pedido sin guardar su número.
	 *
	 * @param int $order_id Pedido.
	 */
	private static function ship_key( int $order_id ): string {
		return hash( 'sha256', 'bsc-chat-ship-order|' . $order_id );
	}

	/**
	 * Inserta una fila única por clave; si ya existe no la cambia. Una sola sentencia y una ficha propia en `result_ref` distinguen
	 * la inserción de una fila ajena aunque el servidor cuente las filas de otro modo, y no hay interbloqueo entre dos procesos.
	 *
	 * @param string $dedupe Clave hexadecimal de 64 caracteres.
	 * @param string $kind Clase de la fila.
	 * @param string $state Estado inicial.
	 * @param string $thread_id Hilo.
	 * @param string $digest Resumen hexadecimal de 64 caracteres.
	 * @param int    $actor_id Responsable, o cero.
	 * @return string FIRST o SAME.
	 * @throws RuntimeException Si falla la escritura.
	 */
	private function once( string $dedupe, string $kind, string $state, string $thread_id, string $digest, int $actor_id ): string {
		return $this->work->run_or_join(
			function () use ( $dedupe, $kind, $state, $thread_id, $digest, $actor_id ): string {
				$token = self::uuid();
				$done  = $this->db->query(
					$this->db->prepare(
						"INSERT INTO `{$this->events}` (id,dedupe_key,kind,thread_id,actor_id,body_digest,result_ref,state,received_at,occurred_at,expires_at) VALUES (%s,UNHEX(%s),%s,%s," . ( $actor_id > 0 ? '%d' : 'NULL' ) . ',UNHEX(%s),%s,%s,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),DATE_ADD(UTC_TIMESTAMP(6),INTERVAL %d DAY)) ON DUPLICATE KEY UPDATE result_ref=result_ref',
						...( $actor_id > 0
							? array( self::uuid(), $dedupe, $kind, $thread_id, $actor_id, $digest, $token, $state, self::RETENTION_DAYS )
							: array( self::uuid(), $dedupe, $kind, $thread_id, $digest, $token, $state, self::RETENTION_DAYS ) )
					)
				);
				if ( false === $done ) {
					throw new RuntimeException( 'delivery_write_failed' );
				}
				$mine = $this->db->get_var( $this->db->prepare( "SELECT result_ref FROM `{$this->events}` WHERE dedupe_key=UNHEX(%s) AND kind=%s FOR UPDATE", $dedupe, $kind ) );
				if ( '' !== $this->db->last_error || null === $mine ) {
					throw new RuntimeException( 'delivery_write_failed' );
				}
				return $mine === $token ? self::FIRST : self::SAME;
			}
		);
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
		return is_object( $order ) && method_exists( $order, 'update_meta_data' ) && method_exists( $order, 'get_meta' ) ? $order : null;
	}

	/**
	 * Clave que agrupa la fila de entrega de un pedido sin guardar su número.
	 *
	 * @param int $order_id Pedido.
	 */
	private static function order_key( int $order_id ): string {
		return hash( 'sha256', 'bsc-chat-delivery-order|' . $order_id );
	}

	/** Identificador de 36 caracteres con el formato de la base. */
	private static function uuid(): string {
		$h = bin2hex( random_bytes( 16 ) );
		return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-4' . substr( $h, 13, 3 ) . '-8' . substr( $h, 17, 3 ) . '-' . substr( $h, 20, 12 );
	}
}
