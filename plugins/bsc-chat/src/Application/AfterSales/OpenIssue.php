<?php
/**
 * Caso de novedad de entrega.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\AfterSales;

use BSC\Chat\Application\Data\Change;
use BSC\Chat\Application\Inbox\Transfer;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Ports\AuditStore;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\DeliveryLedger;
use BSC\Chat\Ports\UnitOfWork;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use RuntimeException;
use Throwable;

/**
 * Abre un caso de novedad de entrega: «Por revisar» con el pedido vinculado, el motivo, el responsable y las promociones en pausa.
 *
 * Reglas:
 * - Apagado por defecto. Con la bandera apagada no escribe nada; un caso ya abierto sigue suspendiendo las promociones porque
 *   `OnTracking::promotions_suspended()` lee la marca del pedido, no esta bandera.
 * - Un caso por pedido y motivo: la fila se escribe con una escritura condicional en la misma transacción que el hilo y la nota.
 *   Un reporte repetido o dos procesos producen un solo caso.
 * - La pausa de promociones es la marca de caso abierto del pedido (`DeliveryLedger::mark_case`), la que ya consulta POS01. Este
 *   código no tiene otra lista ni otra regla.
 * - El caso mueve el hilo a «Por revisar» con el motivo `delivery_issue` (`Transfer::request_from_turn`; si estaba resuelto lo
 *   reabre antes). Con una asesora atendiendo, el responsable es ella y el estado no cambia. La nota interna lleva el pedido
 *   (vínculo privado), el motivo, el responsable, el origen y el estado real de la entrega («confirmada por la clienta el …» o «sin confirmar»).
 * - Un cambio de dirección solo se registra como solicitud: exige la validación de bodega y este código nunca toca la dirección
 *   del pedido. Quien crea la solicitud desde la clienta es `OrderTool` (NEG03); aquí solo queda la novedad.
 * - Si la transportadora dice «entregado» y la clienta lo niega, el caso sigue abierto y se anota la discrepancia: prevalece la
 *   revisión.
 * - No escribe a la clienta; si hay que contestarle lo hace quien llama (`RecordDeliveryReply`).
 * - VT14: cancelación, garantía, devolución, pago en disputa y cambio de destino con guía son motivos propios. Cada nota lleva el
 *   plazo interno de revisión ({@see self::deadline()}) y, en los motivos de dinero o reposición, la constancia de que no se le
 *   prometió reembolso a la clienta.
 */
final class OpenIssue {
	public const OFF       = 'off';
	public const IGNORED   = 'ignored';
	public const INVALID   = 'invalid';
	public const UNOWNED   = 'unowned';
	public const OPENED    = 'opened';
	public const DUPLICATE = 'duplicate';

	/** Motivos cerrados y su rótulo interno. */
	public const NOT_ARRIVED = 'not_arrived';
	public const MISSING     = 'missing_item';
	public const DAMAGED     = 'damaged';
	public const INCIDENT    = 'incident';
	public const MISMATCH    = 'carrier_mismatch';
	public const ADDRESS     = 'address_change';

	/** Motivos de VT14: posventa y cambio de destino que ya no se puede aplicar desde el chat. */
	public const CANCELLATION  = 'cancellation';
	public const WARRANTY      = 'warranty';
	public const RETURN_ITEM   = 'return_request';
	public const DISPUTE       = 'payment_dispute';
	public const ADDRESS_GUIDE = 'address_after_guide';

	/** Orígenes admitidos. */
	public const ORIGIN_CUSTOMER = 'customer_chat';
	public const ORIGIN_ADVISOR  = 'advisor';
	public const ORIGIN_SYSTEM   = 'system';

	/** Motivo de espera del hilo en «Por revisar». */
	public const WAIT_REASON = 'delivery_issue';

	private const LABELS = array(
		self::NOT_ARRIVED => 'No llegó',
		self::MISSING     => 'Producto faltante',
		self::DAMAGED     => 'Producto dañado',
		self::INCIDENT    => 'Novedad de entrega',
		self::MISMATCH    => 'La clienta y la transportadora no coinciden',
		self::ADDRESS     => 'Solicitud de cambio de dirección',
		self::CANCELLATION  => 'Solicitud de cancelación',
		self::WARRANTY      => 'Garantía',
		self::RETURN_ITEM   => 'Solicitud de devolución',
		self::DISPUTE       => 'Pago en disputa',
		self::ADDRESS_GUIDE => 'Cambio de destino con guía ya generada',
	);

	/**
	 * Plazo de revisión por motivo, en horas desde que se abre el caso. Un motivo sin plazo propio usa {@see self::DEFAULT_HOURS}.
	 * Son plazos internos para el equipo: nunca se dicen a la clienta.
	 */
	private const DEADLINE_HOURS = array(
		self::ADDRESS_GUIDE => 4,
		self::DISPUTE       => 8,
		self::CANCELLATION  => 8,
		self::DAMAGED       => 24,
		self::WARRANTY      => 48,
		self::RETURN_ITEM   => 48,
	);

	/** Plazo de los demás motivos, en horas. */
	private const DEFAULT_HOURS = 24;

	/** Motivos en los que el equipo decide si hay reembolso, cambio o reposición: la nota recuerda que no se prometió nada. */
	private const NO_PROMISE = array( self::DAMAGED, self::CANCELLATION, self::WARRANTY, self::RETURN_ITEM, self::DISPUTE );

	private const ORIGINS = array(
		self::ORIGIN_CUSTOMER => 'clienta por el chat',
		self::ORIGIN_ADVISOR  => 'asesora',
		self::ORIGIN_SYSTEM   => 'sistema',
	);

	/** Veces que se relee el hilo si otra persona lo cambia entre la lectura y el mensaje. */
	private const ATTEMPTS = 3;

	/**
	 * Reúne el libro de entregas, el traspaso y las barreras de configuración.
	 *
	 * @param DeliveryLedger    $ledger Pedido, titularidad, caso y marca de pausa.
	 * @param Transfer          $transfer Traspaso a «Por revisar» (IN02).
	 * @param ConversationStore $threads Historial.
	 * @param UnitOfWork        $work Transacción compartida.
	 * @param AuditStore        $audit Auditoría de referencias.
	 * @param Clock             $clock Reloj.
	 * @param Closure           $enabled Interruptor del módulo. Apagado por defecto, se lee en cada llamada.
	 * @param Closure           $order_link Recibe el pedido y devuelve el vínculo privado de administración, o vacío.
	 */
	public function __construct(
		private readonly DeliveryLedger $ledger,
		private readonly Transfer $transfer,
		private readonly ConversationStore $threads,
		private readonly UnitOfWork $work,
		private readonly AuditStore $audit,
		private readonly Clock $clock,
		private readonly Closure $enabled,
		private readonly Closure $order_link
	) {}

	/**
	 * Motivos válidos.
	 *
	 * @return list<string>
	 */
	public static function reasons(): array {
		return array_keys( self::LABELS );
	}

	/**
	 * Plazo interno de revisión de un caso abierto ahora (VT14). Un motivo desconocido usa el plazo general.
	 *
	 * @param string            $reason Motivo.
	 * @param DateTimeImmutable $opened Instante en que se abre.
	 */
	public static function deadline( string $reason, DateTimeImmutable $opened ): DateTimeImmutable {
		return $opened->modify( '+' . ( self::DEADLINE_HOURS[ $reason ] ?? self::DEFAULT_HOURS ) . ' hours' );
	}

	/**
	 * Registra la solicitud de cambio de dirección que creó otro flujo. Nunca aplica el cambio: bodega debe validarlo.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $origin Origen.
	 * @param int    $actor_id Asesora, si la hay.
	 * @return string Resultado de `open()`.
	 */
	public function request_address( int $order_id, string $origin, int $actor_id = 0 ): string {
		return $this->open( $order_id, self::ADDRESS, $origin, $actor_id );
	}

	/**
	 * Abre el caso en su propia transacción. Se puede repetir sin efecto.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $reason Motivo (`reasons()`).
	 * @param string $origin Origen (`ORIGIN_*`).
	 * @param int    $actor_id Asesora que lo registra, o cero.
	 * @param string $thread_id Si se indica, debe ser el hilo con titularidad del pedido.
	 * @param bool   $discrepancy Si la transportadora dice «entregado» y la clienta lo niega.
	 * @return string OFF, IGNORED, INVALID, UNOWNED, OPENED o DUPLICATE.
	 * @throws RuntimeException Si falla una lectura o escritura: nada queda a medias.
	 * @throws DomainException Si el hilo no cede tras los intentos.
	 */
	public function open( int $order_id, string $reason, string $origin, int $actor_id = 0, string $thread_id = '', bool $discrepancy = false ): string {
		if ( ! ( $this->enabled )() ) {
			return self::OFF;
		}
		if ( $order_id < 1 || $actor_id < 0 || ! isset( self::LABELS[ $reason ], self::ORIGINS[ $origin ] ) ) {
			return self::INVALID;
		}
		$failure = null;
		for ( $try = 0; $try < self::ATTEMPTS; ++$try ) {
			$order = $this->ledger->order( $order_id );
			if ( ! is_array( $order ) ) {
				return self::IGNORED;
			}
			$owner = $this->ledger->owner( $order_id, $order );
			if ( null === $owner || ( '' !== $thread_id && $thread_id !== $owner['thread_id'] ) ) {
				return self::UNOWNED;
			}
			try {
				$done = $this->work->run( fn(): array => $this->join( $order_id, $order, $owner, $reason, $origin, $actor_id, $discrepancy ) );
				return $done['outcome'];
			} catch ( DomainException $error ) {
				// Otra persona cambió el hilo: la transacción se revirtió completa, también la fila. Se relee y se repite.
				$failure = $error;
			}
		}
		throw $failure instanceof DomainException ? $failure : new RuntimeException( 'delivery_issue_failed' );
	}

	/**
	 * Abre el caso dentro de la transacción de quien llama (`RecordDeliveryReply`). No reintenta: una carrera con el hilo sale como
	 * `DomainException` y quien llama revierte y repite todo.
	 *
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $order Lectura del pedido.
	 * @param array<string,mixed> $owner Hilo con titularidad.
	 * @param string              $reason Motivo.
	 * @param string              $origin Origen.
	 * @param int                 $actor_id Asesora, o cero.
	 * @param bool                $discrepancy Si hay discrepancia con la transportadora.
	 * @return array{outcome:string,thread:?Conversation} `thread` es el hilo tras escribir, o null si fue un duplicado.
	 * @throws DomainException Si el hilo cambió o ya no existe.
	 */
	public function join( int $order_id, array $order, array $owner, string $reason, string $origin, int $actor_id, bool $discrepancy ): array {
		$thread_id = (string) $owner['thread_id'];
		$team      = (int) $owner['team_id'];
		$read      = $this->threads->get( $thread_id, $team );
		if ( null === $read ) {
			throw new DomainException( 'stale_thread' );
		}
		$responsible = ConversationState::Human === $read->state ? (int) $read->owner_id : 0;
		if ( DeliveryLedger::SAME === $this->ledger->claim_case( $order_id, $reason, $thread_id, $responsible ) ) {
			// Repara la pausa por si quien abrió el caso cayó antes de marcar el pedido.
			$this->ledger->mark_case( $order_id, $reason );
			return array(
				'outcome' => self::DUPLICATE,
				'thread'  => null,
			);
		}
		// La marca va primero: si algo falla después, las promociones quedan en pausa (el lado seguro) y el reintento completa el caso.
		$this->ledger->mark_case( $order_id, $reason );
		$this->ledger->answer( $order_id, DeliveryLedger::ISSUE, $actor_id );
		$read = $this->waiting( $read );
		$next = $this->threads->append( $thread_id, $team, new Message( $read->sequence_no + 1, 'system', 'event', $this->note_text( $order_id, $order, $reason, $origin, $discrepancy, $read, $actor_id ), Delivery::Internal ), $read->version );
		$this->audit->append( new Change( $team, 'delivery_issue', $next->version, $this->clock->now(), $thread_id, null, $actor_id > 0 ? $actor_id : null, $reason ) );
		try {
			$this->ledger->note( $order_id, sprintf( 'Chat: novedad de entrega (%1$s). Responsable: %2$s. Entrega: %3$s.', self::LABELS[ $reason ], self::responsible( $reason, $read ), $this->delivery_text( $order_id ) ) );
		} catch ( Throwable $error ) {
			unset( $error );
		}
		return array(
			'outcome' => self::OPENED,
			'thread'  => $next,
		);
	}

	/**
	 * Estado real de la entrega para las notas: la confirmación con su origen y fecha, o «sin confirmar».
	 *
	 * @param int $order_id Pedido.
	 */
	private function delivery_text( int $order_id ): string {
		$done = $this->ledger->confirmation( $order_id );
		if ( null === $done ) {
			return 'sin confirmar';
		}
		return 'confirmada por ' . ( self::ORIGIN_CUSTOMER === $done['origin'] ? 'la clienta' : 'una asesora' ) . ' el ' . $done['at'];
	}

	/**
	 * Pasa a una asesora una respuesta que no se entendió: el hilo queda en «Por revisar» con una nota, sin abrir un caso, sin
	 * pausar promociones y sin tocar la entrega. Con una asesora atendiendo o el hilo ya en espera no hace nada.
	 *
	 * @param string $thread_id Hilo con titularidad.
	 * @param int    $team_id Equipo.
	 * @return string OFF, OPENED (pasó a «Por revisar») o DUPLICATE (ya lo atendía alguien).
	 * @throws RuntimeException Si falla una escritura.
	 * @throws DomainException Si el hilo no cede tras los intentos.
	 */
	public function hand_off( string $thread_id, int $team_id ): string {
		if ( ! ( $this->enabled )() ) {
			return self::OFF;
		}
		$failure = null;
		for ( $try = 0; $try < self::ATTEMPTS; ++$try ) {
			try {
				return $this->work->run(
					function () use ( $thread_id, $team_id ): string {
						$read = $this->threads->get( $thread_id, $team_id );
						if ( null === $read ) {
							throw new DomainException( 'stale_thread' );
						}
						if ( ! in_array( $read->state, array( ConversationState::Bot, ConversationState::Resolved ), true ) ) {
							return self::DUPLICATE;
						}
						$read = $this->waiting( $read );
						$this->threads->append( $thread_id, $team_id, new Message( $read->sequence_no + 1, 'system', 'event', 'Novedad de entrega · respuesta sin entender a la pregunta de entrega. Revisar el chat. La entrega sigue sin confirmar y no se abrió un caso.', Delivery::Internal ), $read->version );
						return self::OPENED;
					}
				);
			} catch ( DomainException $error ) {
				$failure = $error;
			}
		}
		throw $failure instanceof DomainException ? $failure : new RuntimeException( 'delivery_issue_failed' );
	}

	/**
	 * Pasa el hilo a «Por revisar» si está con el bot o resuelto. Con una asesora o ya en espera no cambia.
	 *
	 * @param Conversation $read Hilo leído.
	 */
	private function waiting( Conversation $read ): Conversation {
		if ( ConversationState::Resolved === $read->state ) {
			$reopened = $read->reopen();
			$this->threads->save( $reopened, $read->version );
			$read = $reopened;
		}
		if ( ConversationState::Bot === $read->state ) {
			return $this->transfer->request_from_turn( $read, self::WAIT_REASON );
		}
		return $read;
	}

	/**
	 * Responsable visible: la asesora si ya hay una, bodega para el cambio de dirección o el equipo («Por revisar»).
	 *
	 * @param string       $reason Motivo.
	 * @param Conversation $read Hilo.
	 */
	private static function responsible( string $reason, Conversation $read ): string {
		$who = ConversationState::Human === $read->state ? 'asesora #' . (int) $read->owner_id : 'equipo (Por revisar)';
		return self::ADDRESS === $reason ? 'bodega valida y ' . $who . ' atiende' : $who;
	}

	/**
	 * Nota privada del caso. Lleva el vínculo al pedido; la clienta nunca la ve.
	 *
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $order Lectura del pedido.
	 * @param string              $reason Motivo.
	 * @param string              $origin Origen.
	 * @param bool                $discrepancy Si hay discrepancia con la transportadora.
	 * @param Conversation        $read Hilo ya movido a «Por revisar», si correspondía.
	 * @param int                 $actor_id Asesora que lo registra, o cero.
	 */
	private function note_text( int $order_id, array $order, string $reason, string $origin, bool $discrepancy, Conversation $read, int $actor_id ): string {
		$link  = (string) ( $this->order_link )( $order_id );
		$lines = array(
			sprintf( 'Novedad de entrega · pedido #%s', '' !== (string) $order['number'] ? (string) $order['number'] : (string) $order_id ),
			'Motivo: ' . self::LABELS[ $reason ],
			'Responsable: ' . self::responsible( $reason, $read ),
			'Origen: ' . self::ORIGINS[ $origin ] . ( $actor_id > 0 ? ' #' . $actor_id : '' ),
			'Entrega: ' . $this->delivery_text( $order_id ) . '. Promociones y solicitudes de reseña en pausa mientras el caso siga abierto.',
			'Plazo de revisión: ' . self::deadline( $reason, $this->clock->now() )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i' ) . ' UTC.',
		);
		if ( in_array( $reason, self::NO_PROMISE, true ) ) {
			$lines[] = 'A la clienta no se le prometió reembolso, cambio ni reposición: lo decide el equipo al revisar el caso.';
		}
		if ( self::ADDRESS_GUIDE === $reason ) {
			$lines[] = 'El pedido ya tiene guía: la dirección no se cambió desde el chat. Revisar con la transportadora antes de responder.';
		}
		if ( self::ADDRESS === $reason ) {
			$lines[] = 'La dirección del pedido no se cambió. Bodega debe validarla antes de aplicar cualquier cambio.';
		}
		if ( $discrepancy ) {
			$lines[] = 'La transportadora y la clienta no coinciden: prevalece la revisión y el caso sigue abierto.';
		}
		if ( 1 === preg_match( '#^https?://[^\s<>"\']{1,400}$#D', $link ) ) {
			$lines[] = 'Pedido: ' . $link;
		}
		return implode( "\n", $lines );
	}
}
