<?php
/**
 * Vigilancia del envío: retraso y pregunta de recepción (VT15).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\AfterSales;

use BSC\Chat\Ports\CarrierGateway;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\DeliveryLedger;
use BSC\Chat\Ports\LateDeliveryLedger;
use BSC\Chat\Ports\UnitOfWork;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Mira cada envío del chat y hace a lo sumo dos cosas: avisar al equipo de un retraso y pedir a la clienta que confirme la
 * recepción cuando la transportadora reporta la entrega.
 *
 * Reglas:
 * - Apagado por defecto: sin la bandera no hace ninguna lectura ni escritura.
 * - El plazo es el de `AskAboutDelivery::deadline()`: la guía vigente (la última guardada en el pedido), la marca de cuándo se
 *   guardó y el tiempo estimado que la tienda configuró para esa transportadora. Es una estimación y se trata como tal: sin
 *   alguno de los tres no hay plazo, no hay retraso y no se avisa nada. Nunca se inventa una fecha.
 * - Retraso = plazo vencido sin acuse de entrega (ni la transportadora la reporta ni la clienta la confirmó) y sin caso abierto.
 *   Produce una alerta interna por pedido y guía: la fila se escribe con una escritura condicional en la misma transacción que
 *   el aviso, así que un barrido repetido o dos procesos a la vez dan un solo aviso. Una guía nueva es otro incidente y puede
 *   tener su propia alerta. La alerta es interna: no escribe a la clienta, así que no depende de la ventana del canal.
 * - Entrega reportada por la transportadora (o su simulador): pide la confirmación con `AskAboutDelivery`, que ya garantiza una
 *   sola pregunta por pedido, la titularidad, la ventana y el permiso del canal, y que una asesora atendiendo detiene al bot. El
 *   reporte no confirma nada: la confirmación y los casos («no llegó», «llegó dañado») los registra `RecordDeliveryReply`.
 * - Una falla de la transportadora se trata como «sin dato»: nunca como entrega.
 */
final class DeliveryWatch {
	public const OFF         = 'off';
	public const IGNORED     = 'ignored';
	public const EXCLUDED    = 'excluded';
	public const INACTIVE    = 'inactive';
	public const NO_DEADLINE = 'no_deadline';
	public const NOT_DUE     = 'not_due';
	public const SETTLED     = 'settled';
	public const ALERTED     = 'alerted';
	public const DUPLICATE   = 'duplicate';
	/** Prefijo del resultado cuando la transportadora reporta la entrega: le sigue el de `AskAboutDelivery::handle()`. */
	public const RECEIPT = 'receipt_';

	/** Estados de pedido en que no hay envío que vigilar (los mismos de `AskAboutDelivery`). */
	private const INACTIVE_STATUSES = array( 'pending', 'failed', 'cancelled', 'refunded', 'trash', 'draft', 'auto-draft', 'checkout-draft' );
	/** Antigüedad máxima de la fila que el barrido mira, en días. */
	private const SWEEP_DAYS = 45;

	/**
	 * Reúne el libro, el reloj y las barreras de configuración.
	 *
	 * @param DeliveryLedger&LateDeliveryLedger $ledger Pedido, fila de la pregunta y alertas (`Infrastructure\Store\Delivery`).
	 * @param UnitOfWork                        $work Transacción compartida.
	 * @param Clock                             $clock Reloj (America/Bogota da igual: todo se compara en segundos Unix).
	 * @param Closure                           $enabled Interruptor. Apagado por defecto, se lee en cada llamada.
	 * @param Closure                           $transit_days Recibe la clave de la transportadora y devuelve sus días estimados, o null.
	 * @param Closure                           $carrier Recibe la lectura del pedido y devuelve el estado de la guía según la transportadora (`CarrierGateway::STATE_*`) o null.
	 * @param Closure                           $alert Recibe el pedido, su lectura y el plazo vencido (Unix): avisa al equipo dentro de la transacción. Sin datos de la clienta.
	 * @param Closure                           $ask Recibe el pedido y pide la confirmación (`AskAboutDelivery::handle( $id, true )`); devuelve su resultado.
	 */
	public function __construct(
		private readonly DeliveryLedger&LateDeliveryLedger $ledger,
		private readonly UnitOfWork $work,
		private readonly Clock $clock,
		private readonly Closure $enabled,
		private readonly Closure $transit_days,
		private readonly Closure $carrier,
		private readonly Closure $alert,
		private readonly Closure $ask
	) {}

	/**
	 * Revisa un pedido. Se puede repetir sin efecto: es lo que hace un evento de la transportadora repetido.
	 *
	 * @param int $order_id Pedido.
	 * @return string OFF, IGNORED, EXCLUDED, INACTIVE, NO_DEADLINE, NOT_DUE, SETTLED, ALERTED, DUPLICATE o RECEIPT seguido del resultado de la pregunta.
	 * @throws RuntimeException Si falla una lectura o escritura: nada queda a medias y el siguiente barrido lo reintenta.
	 */
	public function handle( int $order_id ): string {
		if ( ! ( $this->enabled )() || $order_id < 1 ) {
			return self::OFF;
		}
		$order = $this->ledger->order( $order_id );
		if ( ! is_array( $order ) ) {
			return self::IGNORED;
		}
		$order += array( 'id' => $order_id );
		if ( 'ship' !== $order['kind'] ) {
			return self::EXCLUDED;
		}
		if ( in_array( $order['status'], self::INACTIVE_STATUSES, true ) ) {
			return self::INACTIVE;
		}
		$key = AskAboutDelivery::guide_key( $order );
		if ( null === $key ) {
			return self::NO_DEADLINE;
		}
		if ( $order['delivery_confirmed'] || $order['case_open'] ) {
			return self::SETTLED;
		}
		if ( CarrierGateway::STATE_DELIVERED === $this->carrier_state( $order ) ) {
			return self::RECEIPT . (string) ( $this->ask )( $order_id );
		}
		$due = AskAboutDelivery::deadline( $order, $this->transit_days );
		if ( null === $due ) {
			return self::NO_DEADLINE;
		}
		if ( $due > $this->clock->now()->getTimestamp() ) {
			return self::NOT_DUE;
		}
		if ( $this->ledger->late_seen( $order_id, $key ) ) {
			return self::DUPLICATE;
		}
		return $this->work->run(
			function () use ( $order_id, $order, $key, $due ): string {
				if ( DeliveryLedger::FIRST !== $this->ledger->flag_late( $order_id, $key ) ) {
					return self::DUPLICATE;
				}
				( $this->alert )( $order_id, $order, $due );
				return self::ALERTED;
			}
		);
	}

	/**
	 * Barrido del cron: revisa los pedidos que todavía pueden dar un aviso o una pregunta. Cada pedido se aísla: la falla de uno no
	 * detiene a los demás y se cuenta como `failed`.
	 *
	 * @param int $limit Máximo de pedidos por barrido (1 a 200).
	 * @return array<string,int> Cantidad por resultado de `handle()`, más `failed`.
	 * @throws InvalidArgumentException Si el límite no es válido.
	 */
	public function sweep( int $limit = 50 ): array {
		if ( $limit < 1 || $limit > 200 ) {
			throw new InvalidArgumentException( 'invalid_sweep_limit' );
		}
		if ( ! ( $this->enabled )() ) {
			return array();
		}
		$now    = $this->clock->now()->getTimestamp();
		$counts = array();
		$ids    = $this->ledger->late_candidates(
			$limit,
			self::SWEEP_DAYS,
			function ( array $order ) use ( $now ): bool {
				$key = AskAboutDelivery::guide_key( $order );
				if ( null === $key || $order['case_open'] || $order['delivery_confirmed'] || in_array( $order['status'], self::INACTIVE_STATUSES, true ) ) {
					return false;
				}
				// Sin pregunta todavía, la transportadora puede haber entregado; con pregunta, solo queda un retraso sin avisar.
				if ( null === $this->ledger->row( (int) $order['id'] ) ) {
					return true;
				}
				$due = AskAboutDelivery::deadline( $order, $this->transit_days );
				return null !== $due && $due <= $now && ! $this->ledger->late_seen( (int) $order['id'], $key );
			}
		);
		foreach ( $ids as $order_id ) {
			try {
				$result = $this->handle( (int) $order_id );
			} catch ( Throwable $error ) {
				$result = 'failed';
			}
			$counts[ $result ] = ( $counts[ $result ] ?? 0 ) + 1;
		}
		return $counts;
	}

	/**
	 * Estado de la guía según la transportadora. Una falla o un valor desconocido es «sin dato».
	 *
	 * @param array<string,mixed> $order Lectura del pedido.
	 */
	private function carrier_state( array $order ): ?string {
		try {
			$state = ( $this->carrier )( $order );
		} catch ( Throwable $error ) {
			return null;
		}
		$known = array( CarrierGateway::STATE_ISSUED, CarrierGateway::STATE_PICKED_UP, CarrierGateway::STATE_IN_TRANSIT, CarrierGateway::STATE_DELIVERED, CarrierGateway::STATE_CANCELLED );
		return is_string( $state ) && in_array( $state, $known, true ) ? $state : null;
	}
}
