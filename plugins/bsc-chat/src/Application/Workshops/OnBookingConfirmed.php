<?php
/**
 * Confirmación del cupo de un taller.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Workshops;

use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Ports\UnitOfWork;
use BSC\Chat\Ports\WorkshopBookings;
use Closure;
use DateTimeZone;
use DomainException;
use RuntimeException;
use Throwable;

/**
 * Confirma al chat lo que Talleres ya decidió. Nunca decide un cupo: lee el estado de la reserva de ese pedido y avisa.
 *
 * Reglas:
 * - Apagado por defecto: sin la bandera no lee ni escribe.
 * - Solo confirma cuando el pago está acreditado Y Talleres dejó toda línea del pedido en `confirmed`. Un pedido pagado con
 *   reservas todavía pendientes espera (`SETTLING`); no se promete nada.
 * - Pago acreditado con una línea liberada (`cancelled`) o sin plaza posible (`full`: dos pagos por la última plaza) es un pago tardío: no se confirma ni se promete reembolso. Queda una
 *   nota interna y una marca de revisión para una asesora, una sola vez.
 * - El vencimiento se informa solo si Talleres tiene uno (`hold_until` mayor que cero). Un cupo pendiente sin vencimiento no
 *   inventa uno.
 * - Un aviso por huella: repetir la confirmación, el hook o el barrido no duplica el mensaje. El chat no escribe asientos ni
 *   recordatorios: eso es de Talleres, y su sincronización ya es idempotente.
 * - Los productos físicos del mismo pedido no cuentan ni se mencionan.
 */
final class OnBookingConfirmed {
	public const OFF       = 'off';
	public const IGNORED   = 'ignored';
	public const NONE      = 'none';
	public const PENDING   = 'pending';
	public const SETTLING  = 'settling';
	public const EXPIRED   = 'expired';
	public const RELEASED  = 'released';
	public const CONFIRMED = 'confirmed';
	public const LATE      = 'late';
	public const SENT      = 'sent';
	public const SUGGESTED = 'suggested';
	public const DUPLICATE = 'duplicate';
	public const ADVISOR   = 'advisor';

	/** Veces que se relee el hilo si otra persona lo cambia entre la lectura y el mensaje. */
	private const ATTEMPTS = 3;

	/**
	 * Reúne los puertos y las barreras de configuración.
	 *
	 * @param WorkshopBookings  $bookings Pedido y reservas de Talleres.
	 * @param ConversationStore $threads Historial.
	 * @param UnitOfWork        $work Transacción compartida.
	 * @param ReplyComposer     $copy Textos aprobados (`workshop-booking.md`).
	 * @param Clock             $clock Reloj UTC.
	 * @param Closure           $enqueue Entrega duradera del mensaje del bot: recibe el hilo ya actualizado.
	 * @param Closure           $enabled Interruptor del módulo. Apagado por defecto, se lee en cada llamada.
	 */
	public function __construct(
		private readonly WorkshopBookings $bookings,
		private readonly ConversationStore $threads,
		private readonly UnitOfWork $work,
		private readonly ReplyComposer $copy,
		private readonly Clock $clock,
		private readonly Closure $enqueue,
		private readonly Closure $enabled
	) {}

	/**
	 * Estado de la reserva de un pedido y su vencimiento, solo si existe. Lectura pura.
	 *
	 * @param int $order_id Pedido.
	 * @return array{state:string,expires_at:?int}
	 */
	public function state( int $order_id ): array {
		$order = $this->bookings->order( $order_id );
		return null === $order ? array(
			'state'      => self::NONE,
			'expires_at' => null,
		) : $this->classify( $order );
	}

	/**
	 * Texto para la clienta según el estado de la reserva, sin enviarlo. Null si ese estado no tiene aviso.
	 *
	 * @param int $order_id Pedido.
	 * @throws DomainException Si falta la sección de la plantilla.
	 */
	public function describe( int $order_id ): ?string {
		$order = $this->bookings->order( $order_id );
		if ( null === $order ) {
			return null;
		}
		$known = $this->classify( $order );
		return $this->text( $order, $known );
	}

	/**
	 * Procesa un evento del pedido (pago verificado, cambio de estado, vencimiento o barrido). Se puede repetir sin efecto.
	 *
	 * @param int $order_id Pedido.
	 * @return string Una de las constantes de resultado.
	 * @throws RuntimeException Si falla la lectura o la escritura. Nada queda a medias y el siguiente evento lo reintenta.
	 */
	public function handle( int $order_id ): string {
		if ( ! ( $this->enabled )() || $order_id < 1 ) {
			return self::OFF;
		}
		$order = $this->bookings->order( $order_id );
		if ( null === $order || array() === $order['lines'] || '' === $order['thread_id'] || $order['team_id'] < 1 ) {
			return self::IGNORED;
		}
		$known = $this->classify( $order );
		switch ( $known['state'] ) {
			case self::CONFIRMED:
				return $this->deliver( $order_id, $order, $this->key( 'confirmed', $order_id, $order ), $this->sections( $order, $known )['confirmed'] );
			case self::EXPIRED:
				return $this->deliver( $order_id, $order, $this->key( 'expired', $order_id, $order ), $this->sections( $order, $known )['expired'] );
			case self::LATE:
				return $this->escalate( $order_id, $order, $known );
			default:
				return $known['state'];
		}
	}

	/**
	 * Talleres cuyas plazas quedaron libres por este pedido, una sola vez por pedido y líneas.
	 *
	 * Solo cuenta un pedido sin pago cuyas reservas Talleres liberó (vencimiento o cancelación). Un pago tardío no libera nada
	 * aquí: lo decide una asesora. Quien recibe la lista avisa a la lista de espera y, si no puede, llama a
	 * {@see self::forget_release()} para que el siguiente evento lo reintente.
	 *
	 * @param int $order_id Pedido.
	 * @return list<int> Talleres con plazas liberadas; vacío si no procede o ya se informó.
	 * @throws RuntimeException Si falla la lectura o la marca.
	 */
	public function released( int $order_id ): array {
		if ( ! ( $this->enabled )() || $order_id < 1 ) {
			return array();
		}
		$order = $this->bookings->order( $order_id );
		if ( null === $order || ! in_array( $this->classify( $order )['state'], array( self::EXPIRED, self::RELEASED ), true ) ) {
			return array();
		}
		$freed = array();
		foreach ( $order['lines'] as $line ) {
			if ( WorkshopBookings::CANCELLED === $line['state'] ) {
				$freed[ $line['workshop_id'] ] = $line['workshop_id'];
			}
		}
		if ( array() === $freed || ! $this->bookings->claim_notice( $order_id, $this->key( 'released', $order_id, $order ) ) ) {
			return array();
		}
		return array_values( $freed );
	}

	/**
	 * Devuelve la marca de {@see self::released()} cuando el aviso a la lista de espera no pudo prepararse.
	 *
	 * @param int $order_id Pedido.
	 * @throws RuntimeException Si falla la lectura o la marca.
	 */
	public function forget_release( int $order_id ): void {
		$order = $this->bookings->order( $order_id );
		if ( null !== $order ) {
			$this->bookings->release_notice( $order_id, $this->key( 'released', $order_id, $order ) );
		}
	}

	/**
	 * Una solicitud de cesión sigue la política vigente de Talleres: la ejecuta una asesora, no el chat. No cambia nada.
	 *
	 * @param int $order_id Pedido con el cupo confirmado.
	 * @return array{status:string,policy:string} ADVISOR si hay un cupo confirmado que no ha comenzado; NONE en cualquier otro caso.
	 */
	public function transfer_request( int $order_id ): array {
		$order  = $this->bookings->order( $order_id );
		$policy = $this->bookings->policy();
		if ( null === $order || '' === $policy || self::CONFIRMED !== $this->classify( $order )['state'] ) {
			return array(
				'status' => self::NONE,
				'policy' => $policy,
			);
		}
		$now = $this->clock->now()->getTimestamp();
		foreach ( $order['lines'] as $line ) {
			if ( 0 === $line['start'] || $line['start'] > $now ) {
				return array(
					'status' => self::ADVISOR,
					'policy' => $policy,
				);
			}
		}
		return array(
			'status' => self::NONE,
			'policy' => $policy,
		);
	}

	/**
	 * Clasifica el pedido con lo que dice Talleres.
	 *
	 * @param array<string,mixed> $order Lectura del pedido.
	 * @return array{state:string,expires_at:?int}
	 */
	private function classify( array $order ): array {
		$none = array(
			'state'      => self::NONE,
			'expires_at' => null,
		);
		if ( array() === $order['lines'] ) {
			return $none;
		}
		$states = array_column( $order['lines'], 'state' );
		$now    = $this->clock->now()->getTimestamp();
		if ( $order['paid'] ) {
			// Pago acreditado sin plaza: la liberada por Talleres o la que ya no cabe (otro pago se quedó con la última).
			if ( in_array( WorkshopBookings::CANCELLED, $states, true ) || in_array( WorkshopBookings::FULL, $states, true ) ) {
				return array(
					'state'      => self::LATE,
					'expires_at' => null,
				);
			}
			return array(
				'state'      => array( WorkshopBookings::CONFIRMED ) === array_values( array_unique( $states ) ) ? self::CONFIRMED : self::SETTLING,
				'expires_at' => null,
			);
		}
		$pending = array_filter( $order['lines'], static fn( array $line ): bool => WorkshopBookings::PENDING === $line['state'] );
		if ( array() === $pending ) {
			// Sin cupo vigente y sin pago: solo es un vencimiento si el pedido sigue pendiente o falló; un pedido cancelado se liberó.
			$timed_out = in_array( $order['status'], array( 'pending', 'failed' ), true ) && in_array( WorkshopBookings::CANCELLED, $states, true );
			return array(
				'state'      => $timed_out ? self::EXPIRED : self::RELEASED,
				'expires_at' => null,
			);
		}
		$holds = array_column( $pending, 'hold_until' );
		if ( ! in_array( 0, $holds, true ) && min( $holds ) <= $now ) {
			return array(
				'state'      => self::EXPIRED,
				'expires_at' => null,
			);
		}
		return array(
			'state'      => self::PENDING,
			'expires_at' => in_array( 0, $holds, true ) ? null : min( $holds ),
		);
	}

	/**
	 * Texto de cada estado con aviso.
	 *
	 * @param array<string,mixed> $order Lectura del pedido.
	 * @param array<string,mixed> $known Clasificación.
	 * @return array<string,string>
	 * @throws DomainException Si falta una sección de la plantilla.
	 */
	private function sections( array $order, array $known ): array {
		$split = array();
		foreach ( $order['lines'] as $line ) {
			foreach ( $this->parts( $this->render_line( $order, $line, $known['expires_at'] ) ) as $name => $part ) {
				$split[ $name ][] = $part;
			}
		}
		$joined = array();
		foreach ( array( 'pending', 'pending_until', 'confirmed', 'expired', 'late', 'suggestion' ) as $name ) {
			if ( empty( $split[ $name ] ) ) {
				throw new DomainException( 'missing_section' );
			}
			// Un taller por línea, cada una con su horario y sus personas. El rótulo interno es uno solo.
			$joined[ $name ] = 'suggestion' === $name ? $split[ $name ][0] : implode( "\n", $split[ $name ] );
		}
		return $joined;
	}

	/**
	 * Texto de la clienta para el estado actual.
	 *
	 * @param array<string,mixed> $order Lectura del pedido.
	 * @param array<string,mixed> $known Clasificación.
	 */
	private function text( array $order, array $known ): ?string {
		$name = match ( $known['state'] ) {
			self::CONFIRMED => 'confirmed',
			self::EXPIRED   => 'expired',
			self::PENDING   => null === $known['expires_at'] ? 'pending' : 'pending_until',
			default         => null,
		};
		return null === $name ? null : $this->sections( $order, $known )[ $name ];
	}

	/**
	 * Compone la plantilla de una línea.
	 *
	 * @param array<string,mixed> $order Lectura del pedido.
	 * @param array<string,mixed> $line Línea de taller.
	 * @param int|null            $expires Vencimiento real, si existe.
	 */
	private function render_line( array $order, array $line, ?int $expires ): string {
		return $this->copy->render(
			'workshop-booking',
			array(
				'workshop' => self::plain( '' !== $line['title'] ? $line['title'] : 'tu taller' ),
				'slot'     => self::plain( '' !== $line['label'] ? $line['label'] : 'tu horario' ),
				'seats'    => 1 === $line['seats'] ? '1 persona' : $line['seats'] . ' personas',
				'order'    => '#' . ( '' !== $order['number'] ? self::plain( $order['number'] ) : '' ),
				'expires'  => null === $expires ? '' : $this->when( $expires ),
			)
		);
	}

	/**
	 * Parte la plantilla por secciones `@@`.
	 *
	 * @param string $text Texto compuesto.
	 * @return array<string,string>
	 */
	private function parts( string $text ): array {
		$parts = preg_split( '/^@@[ \t]+([a-z_]+)[ \t]*\r?$/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out   = array();
		for ( $i = 1, $n = is_array( $parts ) ? count( $parts ) : 0; $i + 1 < $n; $i += 2 ) {
			$out[ $parts[ $i ] ] = trim( $parts[ $i + 1 ] );
		}
		return $out;
	}

	/**
	 * Hora de vencimiento en Colombia.
	 *
	 * @param int $at Instante Unix.
	 */
	private function when( int $at ): string {
		$local = $this->clock->now()->setTimestamp( $at )->setTimezone( new DateTimeZone( 'America/Bogota' ) );
		return $local->format( 'j/n' ) . ', ' . $local->format( 'g:i' ) . ( 'am' === $local->format( 'a' ) ? ' a. m.' : ' p. m.' );
	}

	/**
	 * Quita lo que una plantilla de texto plano no admite.
	 *
	 * @param string $value Dato publicado por Talleres.
	 */
	private static function plain( string $value ): string {
		$clean = preg_replace( '/[<>\x00-\x1F\x7F]+/u', ' ', $value );
		return mb_substr( trim( is_string( $clean ) ? $clean : '' ), 0, 120 );
	}

	/**
	 * Huella estable del aviso: el pedido, el motivo y las líneas con sus personas.
	 *
	 * @param string              $kind Tipo de aviso.
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $order Lectura del pedido.
	 */
	private function key( string $kind, int $order_id, array $order ): string {
		$lines = array_map( static fn( array $line ): string => $line['workshop_id'] . ':' . $line['slot_key'] . ':' . $line['seats'], $order['lines'] );
		sort( $lines );
		return hash( 'sha256', 'bsc-chat-workshop|' . $kind . '|' . $order_id . '|' . implode( ',', $lines ) );
	}

	/**
	 * Envía el aviso una sola vez.
	 *
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $order Lectura del pedido.
	 * @param string              $key Huella.
	 * @param string              $text Texto para la clienta.
	 * @throws RuntimeException Si el hilo desaparece o no se llega a escribir.
	 * @throws Throwable Si falla la persistencia: la marca se devuelve antes.
	 */
	private function deliver( int $order_id, array $order, string $key, string $text ): string {
		$read = $this->threads->get( $order['thread_id'], $order['team_id'] );
		if ( null === $read ) {
			return self::IGNORED;
		}
		if ( ! $this->bookings->claim_notice( $order_id, $key ) ) {
			return self::DUPLICATE;
		}
		$label   = $this->sections( $order, $this->classify( $order ) )['suggestion'];
		$failure = null;
		try {
			for ( $try = 0; $try < self::ATTEMPTS; ++$try ) {
				$read = $this->threads->get( $order['thread_id'], $order['team_id'] );
				if ( null === $read ) {
					throw new RuntimeException( 'workshop_thread_missing' );
				}
				try {
					return $this->work->run(
						function () use ( $read, $order, $text, $label ): string {
							if ( ConversationState::Human === $read->state ) {
								$this->threads->append( $order['thread_id'], $order['team_id'], new Message( $read->sequence_no + 1, 'system', 'event', $label . ' ' . $text, Delivery::Internal ), $read->version );
								return self::SUGGESTED;
							}
							$next = $this->threads->append( $order['thread_id'], $order['team_id'], new Message( $read->sequence_no + 1, 'bot', 'text', $text, Delivery::Pending ), $read->version );
							( $this->enqueue )( $next );
							return self::SENT;
						}
					);
				} catch ( DomainException $error ) {
					$failure = $error;
				}
			}
			throw $failure instanceof DomainException ? $failure : new RuntimeException( 'workshop_notice_failed' );
		} catch ( Throwable $error ) {
			$this->bookings->release_notice( $order_id, $key );
			throw $error;
		}
	}

	/**
	 * Pago tardío: deja una nota interna y la marca de revisión, y no confirma.
	 *
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $order Lectura del pedido.
	 * @param array<string,mixed> $known Clasificación.
	 * @throws DomainException Si el hilo no cede tras los intentos o falta una sección.
	 * @throws Throwable Si falla la persistencia: la marca se devuelve antes.
	 */
	private function escalate( int $order_id, array $order, array $known ): string {
		$key = $this->key( 'late', $order_id, $order );
		if ( ! $this->bookings->claim_notice( $order_id, $key ) ) {
			return self::DUPLICATE;
		}
		try {
			$all  = $this->sections( $order, $known );
			$text = $all['suggestion'] . ' ' . $all['late'];
			for ( $try = 0; $try < self::ATTEMPTS; ++$try ) {
				$read = $this->threads->get( $order['thread_id'], $order['team_id'] );
				if ( null === $read ) {
					break;
				}
				try {
					$this->work->run(
						function () use ( $read, $order, $text ): void {
							$this->threads->append( $order['thread_id'], $order['team_id'], new Message( $read->sequence_no + 1, 'system', 'event', $text, Delivery::Internal ), $read->version );
						}
					);
					break;
				} catch ( DomainException $error ) {
					if ( self::ATTEMPTS - 1 === $try ) {
						throw $error;
					}
				}
			}
			$this->bookings->review( $order_id, 'late_payment' );
			return self::LATE;
		} catch ( Throwable $error ) {
			$this->bookings->release_notice( $order_id, $key );
			throw $error;
		}
	}
}
