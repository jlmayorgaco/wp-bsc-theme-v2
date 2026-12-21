<?php
/**
 * Preparación del despacho y conciliación de la guía.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\AfterSales;

use BSC\Chat\Application\Sales\OnTracking;
use BSC\Chat\Ports\CarrierGateway;
use BSC\Chat\Ports\ShipmentLedger;
use Closure;
use Throwable;

/**
 * Une el pedido apto con la solicitud de guía y concilia la guía con lo que el servidor sabe. La IA no interviene: transportadora,
 * guía y estado salen del pedido de WooCommerce o de la transportadora, nunca de un texto.
 *
 * Reglas:
 * - Apagado por defecto: sin la bandera no lee ni escribe nada.
 * - Solo se prepara un pedido con envío, con pago confirmado (cobro verificado, o contraentrega aprobada por NEG04/PAGO02) y con la
 *   dirección completa. Un pedido sin pago espera sin ruido; con dirección incompleta pasa a revisión humana. Un caso abierto, una
 *   revisión de envío sin liberar o un cambio de dirección pendiente bloquean todo, sin escribir.
 * - La solicitud de guía y su nota son únicas por pedido: dos procesos a la vez producen una sola.
 * - Sin contrato de transportadora confirmado (`$contract`) y un adaptador real (`live()`), el modo es manual: la guía la ingresa una
 *   persona en Pedidos BSC y aquí solo se concilia. Con contrato, se emite con una clave idempotente por pedido. Un resultado
 *   incierto o bloqueado pasa a revisión y no se reintenta a ciegas.
 * - La guía queda fijada la primera vez. Otra distinta (cambio manual, guía de la transportadora que no coincide, evento de otra
 *   guía) abre un caso y pasa a revisión: el caso suspende el aviso, así que la clienta no recibe un segundo mensaje por la corrección.
 * - Los estados solo avanzan. Un evento anterior o igual al guardado no cambia nada. `delivered` de la transportadora queda en el
 *   libro de despacho y nunca confirma la entrega: eso lo hace la clienta (POS02).
 * - Este servicio nunca escribe a la clienta. El aviso de la guía lo sigue dando `OnTracking`, que respeta canal, ventana,
 *   plantillas aprobadas y bajas; aquí solo se evita que salga cuando hay una revisión abierta.
 */
final class PrepareShipment {
	public const OFF        = 'off';
	public const INVALID    = 'invalid';
	public const IGNORED    = 'ignored';
	public const EXCLUDED   = 'excluded';
	public const BLOCKED    = 'blocked';
	public const NOT_READY  = 'not_ready';
	public const REVIEW     = 'review';
	public const REQUESTED  = 'requested';
	public const DUPLICATE  = 'duplicate';
	public const ISSUED     = 'issued';
	public const RETRY      = 'retry';
	public const UNCHANGED  = 'unchanged';
	public const ADVANCED   = 'advanced';
	public const STALE      = 'stale';
	public const NO_GUIDE   = 'no_guide';

	/** Motivos de revisión. */
	public const R_ADDRESS   = 'address_incomplete';
	public const R_PAYMENT   = 'payment_unconfirmed';
	public const R_CHANGED   = 'guide_changed';
	public const R_MISMATCH  = 'guide_mismatch';
	public const R_UNCERTAIN = 'carrier_uncertain';
	public const R_REJECTED  = 'carrier_rejected';
	public const R_CONTRACT  = 'carrier_data';

	/** Estados de pedido en que no hay nada que despachar. */
	private const INACTIVE = array( 'pending', 'failed', 'cancelled', 'refunded', 'trash', 'draft', 'auto-draft', 'checkout-draft', 'completed' );
	/** Días que mira hacia atrás el barrido. */
	private const SWEEP_DAYS = 30;

	/**
	 * Reúne el libro, la transportadora y las barreras.
	 *
	 * @param ShipmentLedger $ledger Libro del despacho (`Infrastructure\Store\Delivery`).
	 * @param CarrierGateway $carrier Transportadora (en ensayo, `CarrierSandbox`).
	 * @param Closure        $enabled Interruptor del módulo. Apagado por defecto, se lee en cada llamada.
	 * @param Closure        $contract Verdadero solo con un contrato de transportadora confirmado por Operaciones.
	 */
	public function __construct(
		private readonly ShipmentLedger $ledger,
		private readonly CarrierGateway $carrier,
		private readonly Closure $enabled,
		private readonly Closure $contract
	) {}

	/**
	 * Prepara el despacho de un pedido. Repetible: un segundo intento no repite la solicitud, la nota ni la emisión.
	 *
	 * @param int $order_id Pedido.
	 * @return string Una de las constantes de la clase.
	 */
	public function prepare( int $order_id ): string {
		if ( true !== ( $this->enabled )() ) {
			return self::OFF;
		}
		if ( $order_id < 1 ) {
			return self::INVALID;
		}
		$facts = $this->ledger->ship_facts( $order_id );
		if ( null === $facts ) {
			return self::IGNORED;
		}
		if ( 'ship' !== $facts['kind'] || in_array( $facts['status'], self::INACTIVE, true ) ) {
			return self::EXCLUDED;
		}
		if ( $facts['case_open'] || $facts['address_blocked'] ) {
			return self::BLOCKED;
		}
		if ( ! $this->paid( $facts ) ) {
			return self::NOT_READY;
		}
		$owner  = $this->ledger->owner( $order_id, $facts );
		$thread = null === $owner ? null : $owner['thread_id'];
		if ( ! $facts['address_ok'] ) {
			return $this->escalate( $order_id, self::R_ADDRESS, $thread );
		}
		$request = $this->ledger->ship_request( $order_id, $thread );
		if ( ShipmentLedger::CREATED === $request ) {
			$this->ledger->note( $order_id, 'Despacho preparado: pago y dirección confirmados. Falta la guía.' );
		}
		$row = $this->ledger->ship_row( $order_id );
		if ( null === $row || 'requested' !== $row['state'] || '' !== $row['key'] ) {
			return ShipmentLedger::CREATED === $request ? self::REQUESTED : self::DUPLICATE;
		}
		if ( true !== ( $this->contract )() || true !== $this->carrier->live() ) {
			return ShipmentLedger::CREATED === $request ? self::REQUESTED : self::DUPLICATE;
		}
		return $this->issue( $order_id, $facts, $thread );
	}

	/**
	 * Concilia la guía guardada en el pedido con el libro. Se llama antes del aviso de la guía.
	 *
	 * @param int $order_id Pedido.
	 * @return string UNCHANGED, ADVANCED, REVIEW, NO_GUIDE, BLOCKED u otro estado de salida.
	 */
	public function reconcile( int $order_id ): string {
		if ( true !== ( $this->enabled )() ) {
			return self::OFF;
		}
		if ( $order_id < 1 ) {
			return self::INVALID;
		}
		$facts = $this->ledger->ship_facts( $order_id );
		if ( null === $facts ) {
			return self::IGNORED;
		}
		if ( 'ship' !== $facts['kind'] || in_array( $facts['status'], self::INACTIVE, true ) ) {
			return self::EXCLUDED;
		}
		$code    = OnTracking::code( $facts['code'] );
		$carrier = OnTracking::carrier( $facts['link'] );
		if ( '' === $code || null === $carrier ) {
			return self::NO_GUIDE;
		}
		$key   = OnTracking::fingerprint( $order_id, $carrier['key'], $code );
		$owner = $this->ledger->owner( $order_id, $facts );
		$thread = null === $owner ? null : $owner['thread_id'];
		$row   = $this->ledger->ship_row( $order_id );
		if ( null !== $row && '' !== $row['key'] && $row['key'] !== $key ) {
			return $this->escalate( $order_id, self::R_CHANGED, $thread );
		}
		if ( $facts['case_open'] ) {
			return self::BLOCKED;
		}
		if ( ! $this->paid( $facts ) ) {
			return $this->escalate( $order_id, self::R_PAYMENT, $thread );
		}
		if ( ! $facts['address_ok'] ) {
			return $this->escalate( $order_id, self::R_ADDRESS, $thread );
		}
		if ( $facts['address_blocked'] ) {
			return self::BLOCKED;
		}
		$this->ledger->ship_request( $order_id, $thread );
		$done = $this->ledger->ship_advance( $order_id, 'issued', $key );
		return match ( $done ) {
			ShipmentLedger::ADVANCED  => self::ADVANCED,
			ShipmentLedger::DIFFERENT => $this->escalate( $order_id, self::R_CHANGED, $thread ),
			default                   => self::UNCHANGED,
		};
	}

	/**
	 * Registra un evento de la transportadora (consulta o aviso). Solo avanza; un evento viejo o repetido no cambia nada.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $carrier_key Transportadora que emite el evento.
	 * @param string $code Guía del evento.
	 * @param string $state Estado de `CarrierGateway::STATE_*`.
	 * @return string ADVANCED, UNCHANGED, STALE, REVIEW, INVALID, IGNORED u OFF.
	 */
	public function observe( int $order_id, string $carrier_key, string $code, string $state ): string {
		if ( true !== ( $this->enabled )() ) {
			return self::OFF;
		}
		$norm = OnTracking::code( $code );
		if ( $order_id < 1 || '' === $norm || 1 !== preg_match( '/^[a-z0-9-]{1,32}$/D', $carrier_key ) || ! in_array( $state, ShipmentLedger::FLOW, true ) || 'requested' === $state ) {
			return self::INVALID;
		}
		$facts = $this->ledger->ship_facts( $order_id );
		$row   = null === $facts ? null : $this->ledger->ship_row( $order_id );
		if ( null === $facts || null === $row ) {
			return self::IGNORED;
		}
		$owner  = $this->ledger->owner( $order_id, $facts );
		$thread = null === $owner ? null : $owner['thread_id'];
		$key    = OnTracking::fingerprint( $order_id, $carrier_key, $norm );
		if ( '' !== $row['key'] && $row['key'] !== $key ) {
			return $this->escalate( $order_id, self::R_MISMATCH, $thread );
		}
		if ( '' === $row['key'] ) {
			// Sin guía fijada, un evento no la inventa: se revisa contra el pedido.
			return $this->escalate( $order_id, self::R_MISMATCH, $thread );
		}
		return match ( $this->ledger->ship_advance( $order_id, $state, $key ) ) {
			ShipmentLedger::ADVANCED  => self::ADVANCED,
			ShipmentLedger::STALE     => self::STALE,
			ShipmentLedger::DIFFERENT => $this->escalate( $order_id, self::R_MISMATCH, $thread ),
			ShipmentLedger::ABSENT    => self::IGNORED,
			default                   => self::UNCHANGED,
		};
	}

	/**
	 * Barrido acotado: prepara pedidos aptos y concilia los despachos abiertos. Cada pedido va aislado: un fallo no detiene el resto.
	 *
	 * @param int $limit Máximo de pedidos por pasada (1 a 200).
	 * @return array<string,int> Cuenta por resultado.
	 */
	public function sweep( int $limit = 50 ): array {
		$count = array();
		if ( true !== ( $this->enabled )() ) {
			return $count;
		}
		$limit = max( 1, min( 200, $limit ) );
		$ids   = $this->ledger->ship_candidates( $limit, self::SWEEP_DAYS, fn( array $facts ): bool => 'ship' === $facts['kind'] && ! in_array( $facts['status'], self::INACTIVE, true ) && $this->paid( $facts ) );
		foreach ( $ids as $id ) {
			$result           = $this->safely( fn(): string => $this->prepare( $id ) );
			$count[ $result ] = ( $count[ $result ] ?? 0 ) + 1;
		}
		foreach ( $this->ledger->ship_open( $limit ) as $id ) {
			$result           = $this->safely( fn(): string => $this->reconcile( $id ) );
			$count[ $result ] = ( $count[ $result ] ?? 0 ) + 1;
			if ( true === ( $this->contract )() && true === $this->carrier->live() ) {
				$this->poll( $id );
			}
		}
		return $count;
	}

	/**
	 * Pago confirmado: cobro verificado, o contraentrega aprobada. Un cobro en revisión o un inventario en revisión no cuentan.
	 *
	 * @param array<string,mixed> $facts Hechos del pedido.
	 */
	private function paid( array $facts ): bool {
		if ( true === $facts['payment_review'] || true === $facts['stock_review'] ) {
			return false;
		}
		return 'cod' === $facts['method'] ? 'confirmed' === $facts['cod_state'] : true === $facts['paid'];
	}

	/**
	 * Emite la guía con la transportadora. Un resultado incierto o bloqueado nunca se reintenta con otra clave.
	 *
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $facts Hechos del pedido.
	 * @param string|null         $thread Hilo del pedido.
	 */
	private function issue( int $order_id, array $facts, ?string $thread ): string {
		$shipment = (array) $facts['shipment'];
		if ( 1 !== preg_match( '/^[0-9]{5}$/D', (string) ( $shipment['city_code'] ?? '' ) ) ) {
			return $this->escalate( $order_id, self::R_CONTRACT, $thread );
		}
		$result = $this->carrier->issue( 'ENV01-' . substr( hash( 'sha256', 'bsc-chat-ship|' . $order_id ), 0, 32 ), array( 'order_id' => $order_id ) + $shipment );
		switch ( $result['status'] ) {
			case CarrierGateway::ISSUED:
			case CarrierGateway::REPLAYED:
				$code = OnTracking::code( $result['guide'] );
				if ( '' === $code ) {
					return $this->escalate( $order_id, self::R_REJECTED, $thread );
				}
				$done = $this->ledger->ship_advance( $order_id, 'issued', OnTracking::fingerprint( $order_id, $this->carrier->key(), $code ) );
				return ShipmentLedger::DIFFERENT === $done ? $this->escalate( $order_id, self::R_CHANGED, $thread ) : self::ISSUED;
			case CarrierGateway::UNAVAILABLE:
				return self::RETRY;
			case CarrierGateway::UNCERTAIN:
			case CarrierGateway::BLOCKED:
				return $this->escalate( $order_id, self::R_UNCERTAIN, $thread );
			default:
				return $this->escalate( $order_id, self::R_REJECTED, $thread );
		}
	}

	/**
	 * Consulta la guía del pedido en la transportadora y registra su estado.
	 *
	 * @param int $order_id Pedido.
	 */
	private function poll( int $order_id ): void {
		$facts = $this->ledger->ship_facts( $order_id );
		$guide = null === $facts ? array() : OnTracking::carrier( $facts['link'] );
		$code  = null === $facts ? '' : OnTracking::code( $facts['code'] );
		if ( null === $guide || array() === $guide || '' === $code || $guide['key'] !== $this->carrier->key() ) {
			return;
		}
		$found = $this->carrier->query( $code );
		if ( CarrierGateway::FOUND === $found['status'] ) {
			$this->safely( fn(): string => $this->observe( $order_id, $this->carrier->key(), $code, $found['state'] ) );
			return;
		}
		if ( CarrierGateway::NOT_FOUND === $found['status'] ) {
			$owner = null === $facts ? null : $this->ledger->owner( $order_id, $facts );
			$this->safely( fn(): string => $this->escalate( $order_id, self::R_MISMATCH, null === $owner ? null : $owner['thread_id'] ) );
		}
	}

	/**
	 * Pasa el pedido a revisión humana: una fila y una nota por motivo, y el caso abierto que suspende el aviso.
	 *
	 * @param int         $order_id Pedido.
	 * @param string      $reason Motivo.
	 * @param string|null $thread Hilo del pedido.
	 */
	private function escalate( int $order_id, string $reason, ?string $thread ): string {
		$first = ShipmentLedger::CREATED === $this->ledger->ship_review( $order_id, $reason, $thread );
		$this->ledger->mark_case( $order_id, 'ship_' . substr( $reason, 0, 24 ) );
		if ( $first ) {
			$this->ledger->note( $order_id, 'Despacho en revisión: ' . $reason . '. No se avisa a la clienta hasta que una persona lo resuelva.' );
		}
		return self::REVIEW;
	}

	/**
	 * Ejecuta un paso del barrido aislando sus fallos.
	 *
	 * @param Closure $step Paso.
	 */
	private function safely( Closure $step ): string {
		try {
			return (string) $step();
		} catch ( Throwable $error ) {
			return 'error';
		}
	}
}
