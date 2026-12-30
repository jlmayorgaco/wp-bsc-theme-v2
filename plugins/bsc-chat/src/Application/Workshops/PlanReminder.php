<?php
/**
 * Recordatorio de asistencia a un taller.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Workshops;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Outreach\PlanReorder;
use BSC\Chat\Application\Outreach\ScheduleFollowup;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ContactFacts;
use BSC\Chat\Ports\FollowupStore;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Ports\WorkshopBookings;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Prepara, unas 24 horas antes, el recordatorio por el chat de un cupo ya confirmado por Talleres. No es una promoción: es el
 * servicio de un pedido pagado. No toca reservas ni programa correos: el correo de 24 horas, la ubicación y el calendario
 * siguen siendo de `plugins/talleres`; esta clase solo los lee.
 *
 * Reglas:
 *  - Apagado por defecto. Solo se agenda con el pago acreditado y la reserva `confirmed` de Talleres. Los productos físicos del
 *    mismo pedido no cuentan ni se nombran (`WorkshopBookings::order` los deja fuera de las líneas): un pedido sin cupos no
 *    agenda nada.
 *  - Un trabajo por línea del pedido. Su identificador lleva el inicio con el que se agendó. Si Talleres cambia la hora, el
 *    trabajo viejo ya no corresponde: se cancela y se agenda otro. Cancelar la reserva, dejarla sin pago, retirar el permiso o
 *    despublicar el taller también lo cancelan.
 *  - La fecha y la sede salen de Talleres al enviar, no de lo guardado al agendar.
 *  - Coordinación con el correo: si Talleres ya mandó el suyo para esa hora, el texto no lo repite (`reminder_mailed`); si no,
 *    lleva todo (`reminder`). El enlace de calendario se agrega solo si Talleres ofrece uno.
 *  - No sale con menos de `MIN_LEAD` horas, ni sin sede publicada, ni con una incidencia abierta.
 *  - Verifica, reserva con un cambio de estado condicional, vuelve a verificar y cierra con el resultado del envío.
 *
 * Libro que conecta el módulo (la ficha no permite crear un puerto ni un adaptador). Todas son funciones del servidor:
 *  - `owner( string $thread ): ?int`, `subject( int $user ): ?array` y `allows( string $channel, string $thread, int $team ): bool`
 *    igual que en {@see NotifySeats}.
 *  - `place( int $workshop_id, string $slot_key ): ?array{title:string,label:string,start:int,venue:string}` lo que Talleres
 *    publica ahora del horario (`bsc_workshops_settings`). Nulo si el taller ya no está publicado o el horario no existe.
 *  - `mailed( int $order_id, int $workshop_id, string $slot_key, int $start ): bool` Talleres ya envió su recordatorio para esa
 *    hora (`reminder_sent` y `reminder_for = start`).
 *  - `calendar( int $workshop_id, string $slot_key, int $start ): string` enlace https para añadir al calendario, o vacío.
 *  - `job_ref( int $order_id, string $key ): ?string` y `save_job_ref( int $order_id, string $key, string $job_id ): bool`.
 *  - `state( string $job_id ): ?string` y `move( string $job_id, ?string $from, ?string $to ): bool` estado condicional del
 *    envío (`reserved`, `sent`); nulo es «sin fila».
 */
final class PlanReminder {
	public const CHANNEL = 'whatsapp';
	/** Motivo de la evidencia de contacto: servicio de un pedido, no comercial. */
	public const FACTS = 'workshop_reminder';
	/** Anticipación del recordatorio, como el correo de Talleres. */
	public const LEAD = 86400;
	/** Con menos tiempo que este ya no sirve de recordatorio. */
	public const MIN_LEAD = 7200;

	private const REQUIRED = array( 'owner', 'subject', 'allows', 'place', 'mailed', 'calendar', 'job_ref', 'save_job_ref', 'state', 'move' );

	/**
	 * Interruptor del módulo.
	 *
	 * @var Closure():mixed
	 */
	private Closure $enabled;

	/**
	 * Tokens de las reservas ganadas por este proceso, por trabajo.
	 *
	 * @var array<string,string>
	 */
	private array $held = array();

	/**
	 * Inyecta las dependencias.
	 *
	 * @param array<string,Closure> $ledger Libro de la persona, el taller y el envío (contrato en el docblock de la clase).
	 * @param WorkshopBookings      $bookings Pedido y reservas de Talleres.
	 * @param FollowupStore         $store Agenda.
	 * @param ScheduleFollowup      $agenda Agenda de seguimientos.
	 * @param ContactFacts          $facts Permiso, baja e incidencia, leídos por el servidor.
	 * @param ReplyComposer         $copy Textos de `messages/es_CO/workshop.md`.
	 * @param Clock                 $clock Reloj UTC.
	 * @param callable              $enabled `fn(): bool` interruptor del módulo, apagado por defecto.
	 * @throws InvalidArgumentException Si el libro está incompleto.
	 */
	public function __construct(
		private readonly array $ledger,
		private readonly WorkshopBookings $bookings,
		private readonly FollowupStore $store,
		private readonly ScheduleFollowup $agenda,
		private readonly ContactFacts $facts,
		private readonly ReplyComposer $copy,
		private readonly Clock $clock,
		callable $enabled
	) {
		foreach ( self::REQUIRED as $name ) {
			if ( ! ( $ledger[ $name ] ?? null ) instanceof Closure ) {
				throw new InvalidArgumentException( 'incomplete_ledger' );
			}
		}
		$this->enabled = Closure::fromCallable( $enabled );
	}

	/**
	 * Clave de una línea del pedido.
	 *
	 * @param int    $workshop_id Taller.
	 * @param string $slot_key Horario.
	 */
	public static function line_key( int $workshop_id, string $slot_key ): string {
		return $workshop_id . ':' . $slot_key;
	}

	/**
	 * Identificador estable del trabajo: cambia si cambia la hora.
	 *
	 * @param string $thread Hilo.
	 * @param int    $order_id Pedido.
	 * @param string $key Clave de la línea.
	 * @param int    $start Inicio publicado.
	 */
	public static function job_id( string $thread, int $order_id, string $key, int $start ): string {
		return PlanReorder::job_id( $thread, 'workshop-reminder', $order_id . '|' . $key . '|' . $start );
	}

	/**
	 * Agenda o cancela el recordatorio de cada línea de taller del pedido. Idempotente: se puede llamar tras cualquier cambio.
	 *
	 * Resultado: `status` `scheduled`, `none`, `skip`, `off` o `error`; `jobs` con una entrada por línea
	 * (`key`, `status`, `reason`, `job_id` y `due_at` si hay trabajo).
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param int                                        $user Cuenta.
	 * @param string                                     $thread Hilo.
	 * @param int                                        $order_id Pedido.
	 * @return array<string,mixed>
	 */
	public function plan( array $scope, int $user, string $thread, int $order_id ): array {
		if ( ! $this->on() ) {
			return PlanReorder::result( 'off', 'off' );
		}
		$guard = $this->guard( $scope, $user, $thread, $order_id );
		if ( null !== $guard ) {
			return $guard;
		}
		try {
			$order = $this->bookings->order( $order_id );
			if ( null === $order || $order['thread_id'] !== $thread || $order['team_id'] !== $scope['team'] ) {
				return PlanReorder::result( null === $order ? 'none' : 'skip', null === $order ? 'no_order' : 'identity' );
			}
			if ( array() === $order['lines'] ) {
				return PlanReorder::result( 'none', 'no_workshop', array( 'jobs' => array() ) );
			}
			$now  = $this->clock->now()->getTimestamp();
			$jobs = array();
			foreach ( $order['lines'] as $line ) {
				$key    = self::line_key( $line['workshop_id'], $line['slot_key'] );
				$old    = $this->ledger['job_ref']( $order_id, $key );
				$place  = $this->ledger['place']( $line['workshop_id'], $line['slot_key'] );
				$reason = $this->ineligible( $order, $line, $place, $now );
				if ( null !== $reason || null === $place ) {
					if ( is_string( $old ) ) {
						PlanReorder::cancel_job( $this->store, $scope, $old, 'commerce_changed' );
					}
					$jobs[] = array(
						'key'    => $key,
						'status' => is_string( $old ) ? 'cancelled' : 'none',
						'reason' => $reason ?? 'workshop_gone',
					);
					continue;
				}
				$job_id = self::job_id( $thread, $order_id, $key, $place['start'] );
				if ( is_string( $old ) && $old !== $job_id ) {
					PlanReorder::cancel_job( $this->store, $scope, $old, 'commerce_changed' ); // Cambió la hora: el trabajo viejo ya no sirve.
				}
				$due = max( $now, $place['start'] - self::LEAD );
				$job = array(
					'id'        => $job_id,
					'thread_id' => $thread,
					'purpose'   => 'payment',
					'due_at'    => gmdate( 'Y-m-d\TH:i:s\Z', $due ),
				);
				try {
					$saved  = $this->agenda->handle( $scope, $job, 'wreminder:' . substr( hash( 'sha256', $job_id . '|' . $job['due_at'] ), 0, 48 ) );
					$status = 'cancelled' === ( $saved['status'] ?? null ) ? 'cancelled' : 'scheduled';
				} catch ( OperationRejected $rejected ) {
					if ( 'conflict' !== $rejected->reason ) {
						$jobs[] = array(
							'key'    => $key,
							'status' => 'error',
							'reason' => 'invalid_request',
						);
						continue;
					}
					$status = 'exists';
				}
				if ( $old !== $job_id && true !== $this->ledger['save_job_ref']( $order_id, $key, $job_id ) ) {
					$jobs[] = array(
						'key'    => $key,
						'status' => 'error',
						'reason' => 'save_failed',
					);
					continue;
				}
				$jobs[] = array(
					'key'    => $key,
					'status' => $status,
					'reason' => 'draft',
					'job_id' => $job_id,
					'due_at' => $job['due_at'],
				);
			}
			$open = array_filter( $jobs, static fn( array $j ): bool => in_array( $j['status'], array( 'scheduled', 'exists' ), true ) );
			return PlanReorder::result( array() === $open ? 'none' : 'scheduled', array() === $open ? 'not_eligible' : 'draft', array( 'jobs' => $jobs ) );
		} catch ( Throwable ) {
			return PlanReorder::result( 'error', 'unavailable' );
		}
	}

	/**
	 * Última comprobación antes de salir. Relee todo y, si procede, reserva y compone el texto.
	 *
	 * Con `status` `send`, quien conecta el módulo entrega `text` y después informa con {@see self::finished()} pasando este
	 * mismo resultado. Cualquier otro estado no reservó nada.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param int                                        $user Cuenta.
	 * @param string                                     $thread Hilo.
	 * @param int                                        $order_id Pedido.
	 * @param string                                     $key Clave de la línea (`line_key`).
	 * @return array<string,mixed>
	 */
	public function before_send( array $scope, int $user, string $thread, int $order_id, string $key ): array {
		$first = $this->evaluate( $scope, $user, $thread, $order_id, $key, false );
		if ( 'send' !== $first['status'] ) {
			return $first;
		}
		$job_id = (string) $first['job_id'];
		try {
			if ( true !== $this->ledger['move']( $job_id, null, 'reserved' ) ) {
				return PlanReorder::result( 'skip', 'sent' === $this->ledger['state']( $job_id ) ? 'already_sent' : 'in_progress', array( 'job_id' => $job_id ) );
			}
		} catch ( Throwable ) {
			return PlanReorder::result( 'error', 'reserve_failed' );
		}
		$token                 = bin2hex( random_bytes( 8 ) );
		$this->held[ $job_id ] = $token;
		$again                 = $this->evaluate( $scope, $user, $thread, $order_id, $key, true );
		if ( 'send' !== $again['status'] ) {
			unset( $this->held[ $job_id ] );
			try {
				$this->ledger['move']( $job_id, 'reserved', null ); // Lo que llegó en medio gana: nada sale y la fila se libera.
			} catch ( Throwable ) {
				unset( $job_id ); // Queda reservada: no sale nada hasta conciliar, nunca un duplicado.
			}
			return $again;
		}
		$again['token'] = $token;
		return $again;
	}

	/**
	 * Cierra la reserva con el resultado del envío.
	 *
	 * @param array<string,mixed> $result Resultado de `before_send()` con `status` `send`.
	 * @param string              $outcome `sent`, `failed`, `aborted` o `ambiguous`.
	 * @return string `sent`, `released`, `reconcile` o `not_held`.
	 */
	public function finished( array $result, string $outcome ): string {
		$job_id = $result['job_id'] ?? null;
		$token  = $result['token'] ?? null;
		if ( 'send' !== ( $result['status'] ?? null ) || ! is_string( $job_id ) || ! is_string( $token ) || ( $this->held[ $job_id ] ?? null ) !== $token ) {
			return 'not_held';
		}
		unset( $this->held[ $job_id ] );
		try {
			if ( 'sent' === $outcome ) {
				return true === $this->ledger['move']( $job_id, 'reserved', 'sent' ) ? 'sent' : 'not_held';
			}
			if ( 'failed' === $outcome || 'aborted' === $outcome ) {
				return true === $this->ledger['move']( $job_id, 'reserved', null ) ? 'released' : 'not_held';
			}
			return 'reconcile';
		} catch ( Throwable ) {
			return 'reconcile';
		}
	}

	/**
	 * Una sola evaluación.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param int                                        $user Cuenta.
	 * @param string                                     $thread Hilo.
	 * @param int                                        $order_id Pedido.
	 * @param string                                     $key Clave de la línea.
	 * @param bool                                       $mine Si la reserva ya es de este proceso.
	 * @return array<string,mixed>
	 */
	private function evaluate( array $scope, int $user, string $thread, int $order_id, string $key, bool $mine ): array {
		if ( ! $this->on() ) {
			return PlanReorder::result( 'off', 'off' );
		}
		$guard = $this->guard( $scope, $user, $thread, $order_id );
		if ( null !== $guard ) {
			return $guard;
		}
		try {
			return $this->store->transaction( fn(): array => $this->judge_line( $scope, $user, $thread, $order_id, $key, $mine ) );
		} catch ( OperationRejected $rejected ) {
			return 'not_due' === $rejected->reason ? PlanReorder::result( 'not_due', 'not_due' ) : PlanReorder::result( 'none', 'not_scheduled' );
		} catch ( Throwable ) {
			return PlanReorder::result( 'error', 'unavailable' );
		}
	}

	/**
	 * Lee el pedido, Talleres y la evidencia y decide.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param int                                        $user Cuenta.
	 * @param string                                     $thread Hilo.
	 * @param int                                        $order_id Pedido.
	 * @param string                                     $key Clave de la línea.
	 * @param bool                                       $mine Si la reserva ya es de este proceso.
	 * @return array<string,mixed>
	 * @throws OperationRejected Si la agenda no deja pasar el envío por no vencido o desaparecido.
	 */
	private function judge_line( array $scope, int $user, string $thread, int $order_id, string $key, bool $mine ): array {
		$job_id = $this->ledger['job_ref']( $order_id, $key );
		if ( ! is_string( $job_id ) ) {
			return PlanReorder::result( 'none', 'not_scheduled' );
		}
		$job = $this->store->find( $scope, $job_id );
		if ( null === $job || ! in_array( $job['status'] ?? null, array( 'scheduled', 'held', 'blocked' ), true ) ) {
			return PlanReorder::result( 'none', 'not_scheduled' );
		}
		$state = $this->ledger['state']( $job_id );
		if ( null !== $state && ! ( $mine && 'reserved' === $state ) ) {
			return PlanReorder::result( 'skip', 'sent' === $state ? 'already_sent' : 'in_progress', array( 'job_id' => $job_id ) );
		}
		$order = $this->bookings->order( $order_id );
		if ( null === $order || $order['thread_id'] !== $thread || $order['team_id'] !== $scope['team'] ) {
			return PlanReorder::result( 'skip', 'identity', array( 'job_id' => $job_id ) );
		}
		$found = null;
		foreach ( $order['lines'] as $line ) {
			if ( self::line_key( $line['workshop_id'], $line['slot_key'] ) === $key ) {
				$found = $line;
			}
		}
		$now   = $this->clock->now()->getTimestamp();
		$place = null === $found ? null : $this->ledger['place']( $found['workshop_id'], $found['slot_key'] );
		$why   = null === $found ? 'booking_gone' : $this->ineligible( $order, $found, $place, $now );
		if ( null !== $why || null === $found || null === $place ) {
			PlanReorder::cancel_job( $this->store, $scope, $job_id, 'commerce_changed' );
			return PlanReorder::result( 'cancelled', $why ?? 'workshop_gone', array( 'job_id' => $job_id ) );
		}
		if ( self::job_id( $thread, $order_id, $key, $place['start'] ) !== $job_id ) {
			// Talleres cambió la hora: la salida anterior ya no corresponde. Se agenda otra con lo vigente.
			PlanReorder::cancel_job( $this->store, $scope, $job_id, 'commerce_changed' );
			$next = $mine ? null : $this->plan( $scope, $user, $thread, $order_id );
			return PlanReorder::result( 'cancelled', 'rescheduled', array( 'job_id' => $job_id ) + ( null === $next ? array() : array( 'replanned' => $next['status'] ) ) );
		}
		$venue = NotifySeats::plain( $place['venue'] );
		if ( '' === $venue ) {
			return PlanReorder::result( 'blocked', 'no_venue', array( 'job_id' => $job_id ) );
		}
		$stop = $this->judge( $user );
		if ( null !== $stop ) {
			if ( null !== $stop['cancel'] ) {
				PlanReorder::cancel_job( $this->store, $scope, $job_id, $stop['cancel'] );
			}
			return PlanReorder::result( $stop['status'], $stop['reason'], array( 'job_id' => $job_id ) );
		}
		if ( self::CHANNEL !== $scope['channel'] || true !== $this->ledger['allows']( self::CHANNEL, $thread, $scope['team'] ) ) {
			return PlanReorder::result( 'blocked', 'channel_closed', array( 'job_id' => $job_id ) );
		}
		if ( ! $mine ) {
			$agenda = $this->agenda->due( $scope, $job_id );
			if ( 'held' !== $agenda['status'] || 'allowed' !== $agenda['reason'] ) {
				return PlanReorder::from_agenda( $agenda, $job_id );
			}
		}
		try {
			$mailed = true === $this->ledger['mailed']( $order_id, $found['workshop_id'], $found['slot_key'], $place['start'] );
			$url    = $this->ledger['calendar']( $found['workshop_id'], $found['slot_key'], $place['start'] );
			$url    = is_string( $url ) && 1 === preg_match( '#^https://[^\s<>{}]{1,300}$#D', $url ) ? $url : '';
			$text   = PlanReorder::sections(
				$this->copy->render(
					'workshop',
					array(
						'workshop' => NotifySeats::plain( '' !== $place['title'] ? $place['title'] : 'tu taller' ),
						'slot'     => NotifySeats::plain( '' !== $place['label'] ? $place['label'] : 'tu horario' ),
						'seats'    => 1 === $found['seats'] ? '1 persona' : $found['seats'] . ' personas',
						'venue'    => $venue,
						'url'      => $url,
					)
				),
				array( 'reminder', 'reminder_mailed', 'calendar' )
			);
			$body   = $mailed ? $text['reminder_mailed'] : $text['reminder'];
			if ( '' !== $url ) {
				$body .= "\n" . $text['calendar'];
			}
		} catch ( Throwable ) {
			return PlanReorder::result( 'error', 'copy_failed', array( 'job_id' => $job_id ) );
		}
		return PlanReorder::result(
			'send',
			'allowed',
			array(
				'job_id'    => $job_id,
				'text'      => $body,
				'order_id'  => $order_id,
				'key'       => $key,
				'thread_id' => $thread,
				'team_id'   => $scope['team'],
				'channel'   => self::CHANNEL,
				'start'     => $place['start'],
				'mailed'    => $mailed,
			)
		);
	}

	/**
	 * Motivo por el que una línea no merece recordatorio, o nulo si sí.
	 *
	 * @param array<string,mixed>      $order Lectura del pedido.
	 * @param array<string,mixed>      $line Línea de taller.
	 * @param array<string,mixed>|null $place Lo que Talleres publica ahora.
	 * @param int                      $now Instante UTC.
	 */
	private function ineligible( array $order, array $line, ?array $place, int $now ): ?string {
		if ( true !== $order['paid'] ) {
			return 'unpaid';
		}
		if ( WorkshopBookings::CONFIRMED !== $line['state'] ) {
			return 'booking_changed';
		}
		if ( null === $place ) {
			return 'workshop_gone';
		}
		if ( $place['start'] < 1 ) {
			return 'no_date'; // Sin hora publicada no hay un «mañana» que recordar.
		}
		return $place['start'] - $now < self::MIN_LEAD ? 'too_late' : null;
	}

	/**
	 * Permiso de servicio, baja e incidencia. La compra posterior no importa: otra compra no cancela una clase pagada.
	 *
	 * @param int $user Cuenta.
	 * @return array{status:string,reason:string,cancel:?string}|null Nulo si el contacto puede seguir.
	 */
	private function judge( int $user ): ?array {
		try {
			$subject = $this->ledger['subject']( $user );
			if ( ! is_array( $subject ) || ! is_string( $subject['person'] ?? null ) || 1 !== preg_match( '/^[0-9a-f]{64}$/D', $subject['person'] )
				|| ! is_string( $subject['email'] ?? null ) || ! is_array( $subject['aliases'] ?? null ) ) {
				return array(
					'status' => 'error',
					'reason' => 'no_subject',
					'cancel' => null,
				);
			}
			$read = $this->facts->facts(
				self::FACTS,
				$subject['person'],
				self::CHANNEL,
				array(
					'email'           => $subject['email'],
					'user_id'         => $user,
					'origin_at'       => $this->clock->now()->getTimestamp(),
					'origin_order_id' => 0,
					'aliases'         => array_values( $subject['aliases'] ),
				)
			);
		} catch ( Throwable ) {
			return array(
				'status' => 'error',
				'reason' => 'evidence_incomplete',
				'cancel' => null,
			);
		}
		foreach ( array( 'authorized', 'withdrawn', 'issue_open' ) as $name ) {
			if ( ! isset( $read[ $name ] ) || ! is_bool( $read[ $name ] ) ) {
				return array(
					'status' => 'error',
					'reason' => 'evidence_incomplete',
					'cancel' => null,
				);
			}
		}
		return match ( true ) {
			true === $read['withdrawn']  => array(
				'status' => 'cancelled',
				'reason' => 'withdrawn',
				'cancel' => 'permission_missing',
			),
			true === $read['issue_open'] => array(
				'status' => 'blocked',
				'reason' => 'issue_open',
				'cancel' => null,
			),
			true !== $read['authorized'] => array(
				'status' => 'blocked',
				'reason' => 'no_authorization',
				'cancel' => null,
			),
			default                      => null,
		};
	}

	/**
	 * Cuenta y dueño del hilo. Un hilo ajeno o sin verificar no recibe nada, ni siquiera un motivo.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param int                                        $user Cuenta.
	 * @param string                                     $thread Hilo.
	 * @param int                                        $order_id Pedido.
	 * @return array<string,mixed>|null Resultado de rechazo, o nulo si todo cuadra.
	 */
	private function guard( array $scope, int $user, string $thread, int $order_id ): ?array {
		if ( $user < 1 || $order_id < 1 || 1 !== preg_match( '/^[A-Za-z0-9-]{1,36}$/D', $thread ) || self::CHANNEL !== $scope['channel'] ) {
			return PlanReorder::result( 'skip', 'invalid' );
		}
		try {
			$owner = $this->ledger['owner']( $thread );
		} catch ( Throwable ) {
			return PlanReorder::result( 'error', 'read_failed' );
		}
		return ( is_int( $owner ) && $owner === $user ) ? null : PlanReorder::result( 'skip', 'identity' );
	}

	/** Si el módulo está encendido. Ante un error de lectura se asume apagado. */
	private function on(): bool {
		try {
			return true === ( $this->enabled )();
		} catch ( Throwable ) {
			return false;
		}
	}
}
