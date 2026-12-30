<?php
/**
 * Lista de espera de un taller: aviso cuando cabe el grupo.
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
use BSC\Chat\Ports\Workshops;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Guarda a quién espera un taller, para cuántas personas y en qué horario, y prepara un borrador **solo cuando cabe el grupo
 * completo**. Nunca aparta cupo ni decide uno: la autoridad sigue en `plugins/talleres`, y el aviso lo dice («no apartamos
 * cupo, puede llenarse antes»). Con una plaza libre y un grupo de dos no se agenda nada.
 *
 * Reglas:
 *  - Apagado por defecto. Sin la bandera no lee ni escribe.
 *  - Cada lectura de cupos pide a Talleres los horarios donde cabe el grupo entero (`Workshops::offers`). La preferencia de
 *    horario (`slot_key`) es opcional: vacía vale cualquier horario del taller.
 *  - La preferencia (taller, horario, personas) vive en el metadato protegido del trabajo (`wish`), no en el texto del chat, y
 *    lo que se agenda solo lleva identificadores. El texto se compone al enviar con el horario y los cupos de ese instante.
 *  - Cancelación, cambio de hora, cupos que se vuelven a llenar, baja, compra del grupo o incidencia invalidan la salida
 *    anterior: se cancela el trabajo y, si fue por cupos o por la hora, la espera queda activa con otra generación para volver a
 *    avisar si el cupo reaparece.
 *  - Antes de salir se relee todo, se reserva con un cambio de estado condicional y se relee con la reserva en la mano. Dos
 *    intentos a la vez producen un solo envío.
 *  - Una plaza liberada se ofrece por orden de llegada y una sola vez: `seats_changed` descuenta del cupo libre las plazas ya
 *    prometidas a esperas anteriores. Un grupo nunca se ofrece parcial.
 *  - Un aviso por espera: tras `sent` la espera termina. Quien quiera volver a esperar lo pide otra vez.
 *
 * Libro que conecta el módulo (la ficha no permite crear un puerto ni un adaptador). Todas son funciones del servidor:
 *  - `owner( string $thread ): ?int` cuenta dueña del hilo verificado.
 *  - `subject( int $user ): ?array{person:string,email:string,user_id:int,aliases:list<string>}` persona para la evidencia.
 *  - `wish( array $scope, string $id ): ?array` y `save_wish( array $scope, array $wish ): bool` metadato protegido del trabajo.
 *  - `move( array $scope, string $id, string $from, string $to ): bool` cambio condicional del estado de la espera: verdadero
 *    solo si esta llamada lo cambió (una escritura `UPDATE ... WHERE state = from`).
 *  - `waiting( array $scope, int $workshop_id ): list<string>` esperas activas de un taller.
 *  - `promised( array $scope, int $workshop_id ): list<string>` (opcional) esperas agendadas o reservadas, para no ofrecer dos veces
 *    la misma plaza libre. Sin él, solo cuenta lo planeado en la pasada actual.
 *  - `person_wishes( array $scope, int $user, int $workshop_id ): list<string>` (opcional) esperas de esa persona en ese taller, para
 *    no abrir ni avisar dos veces por persona y taller.
 *  - `title( int $workshop_id ): ?string` nombre publicado del taller.
 *  - `allows( string $channel, string $thread, int $team ): bool|string` ventana del canal y hilo sin asesora; verdadero si se
 *    puede escribir, `template` si solo sirve la plantilla aprobada (WhatsApp fuera de ventana) o el motivo (`window_closed`...).
 */
final class NotifySeats {
	public const CHANNEL = 'whatsapp';
	/** Canales donde se anota una espera. */
	public const CHANNELS = array( 'whatsapp', 'instagram', 'web' );
	/** Canales con agenda de seguimientos (Meta). Web no la tiene: su aviso no pasa por la agenda y depende de la sesión viva. */
	public const AGENDA = array( 'whatsapp', 'instagram' );
	/** Motivo de la evidencia de contacto (`ContactFacts::facts`): espera de taller, comercial. */
	public const FACTS = 'workshop_wait';
	/** Motivo del trabajo de agenda: un aviso de servicio que la clienta pidió (no es una promoción). */
	public const PURPOSE = 'seat_notice';
	/** Personas máximas de un grupo. */
	public const MAX_SEATS = 10;
	/** Días que dura una espera. */
	public const WISH_DAYS = 45;

	/** Estados de la espera. */
	public const WAITING  = 'waiting';
	public const PLANNED  = 'planned';
	public const RESERVED = 'reserved';
	public const SENT     = 'sent';
	public const CLOSED   = 'closed';

	private const REQUIRED = array( 'owner', 'subject', 'wish', 'save_wish', 'move', 'waiting', 'title', 'allows' );

	/**
	 * Interruptor del módulo.
	 *
	 * @var Closure():mixed
	 */
	private Closure $enabled;

	/**
	 * Tokens de las reservas ganadas por este proceso, por espera.
	 *
	 * @var array<string,string>
	 */
	private array $held = array();

	/**
	 * Inyecta las dependencias.
	 *
	 * @param array<string,Closure> $ledger Libro de la persona, la espera y el hilo (contrato en el docblock de la clase).
	 * @param Workshops             $workshops Cupos vigentes de Talleres, sin apartarlos.
	 * @param FollowupStore         $store Agenda.
	 * @param ScheduleFollowup      $agenda Agenda de seguimientos.
	 * @param ContactFacts          $facts Permiso, baja, compra e incidencia, leídos por el servidor.
	 * @param ReplyComposer         $copy Textos de `messages/es_CO/workshop.md`.
	 * @param Clock                 $clock Reloj UTC.
	 * @param callable              $enabled `fn(): bool` interruptor del módulo, apagado por defecto.
	 * @throws InvalidArgumentException Si el libro está incompleto.
	 */
	public function __construct(
		private readonly array $ledger,
		private readonly Workshops $workshops,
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
	 * Identificador estable de la espera.
	 *
	 * @param string $thread Hilo.
	 * @param int    $workshop_id Taller.
	 * @param string $slot_key Horario preferido o vacío.
	 * @param int    $seats Personas.
	 */
	public static function wish_id( string $thread, int $workshop_id, string $slot_key, int $seats ): string {
		return PlanReorder::job_id( $thread, 'seats', $workshop_id . '|' . $slot_key . '|' . $seats );
	}

	/**
	 * Apunta a la clienta en la lista de espera de un taller.
	 *
	 * Resultado: `status` `waiting`, `exists`, `available` (ya cabe el grupo: no hay espera, trae `offers`), `blocked`,
	 * `cancelled`, `skip`, `off` o `error`.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param int                                        $user Cuenta.
	 * @param string                                     $thread Hilo.
	 * @param int                                        $workshop_id Taller.
	 * @param int                                        $seats Personas del grupo.
	 * @param string                                     $slot_key Horario preferido; vacío vale cualquiera.
	 * @return array<string,mixed>
	 */
	public function join( array $scope, int $user, string $thread, int $workshop_id, int $seats, string $slot_key = '' ): array {
		if ( ! $this->on() ) {
			return PlanReorder::result( 'off', 'off' );
		}
		if ( $user < 1 || $workshop_id < 1 || $seats < 1 || $seats > self::MAX_SEATS || 1 !== preg_match( '/^[A-Za-z0-9-]{1,36}$/D', $thread )
			|| ( '' !== $slot_key && 1 !== preg_match( '/^[A-Za-z0-9_-]{1,36}$/D', $slot_key ) ) || ! in_array( $scope['channel'], self::CHANNELS, true ) ) {
			return PlanReorder::result( 'skip', 'invalid' );
		}
		try {
			if ( $this->ledger['owner']( $thread ) !== $user ) {
				return PlanReorder::result( 'skip', 'identity' );
			}
			$now     = $this->clock->now()->getTimestamp();
			$subject = $this->subject( $user, $thread );
			if ( null === $subject ) {
				return PlanReorder::result( 'error', 'no_subject' );
			}
			$stop = PlanReorder::judge(
				$this->facts,
				self::FACTS,
				$subject,
				$scope['channel'],
				array(
					'order_id' => 0,
					'at'       => $now,
				)
			);
			if ( null !== $stop ) {
				return PlanReorder::result( $stop['status'], $stop['reason'] );
			}
			$wish = array(
				'id'         => self::wish_id( $thread, $workshop_id, $slot_key, $seats ),
				'thread'     => $thread,
				'user'       => $user,
				'workshop'   => $workshop_id,
				'slot_key'   => $slot_key,
				'seats'      => $seats,
				'created_at' => $now,
				'expires_at' => $now + self::WISH_DAYS * 86400,
				'status'     => self::WAITING,
				'gen'        => 0,
				'job_id'     => null,
				'planned'    => null,
				'reason'     => '',
			);
			return $this->store->transaction(
				function () use ( $scope, $wish, $now ): array {
					$offers = $this->fits( $wish );
					if ( null !== $offers ) {
						return PlanReorder::result( 'available', 'fits_now', array( 'offers' => $offers ) );
					}
					$twin = $this->twin( $scope, $wish );
					if ( null !== $twin ) {
						return PlanReorder::result( 'exists', self::SENT === $twin['status'] ? 'already_notified' : 'already_waiting', array( 'wish_id' => $twin['id'] ) );
					}
					$old = $this->ledger['wish']( $scope, $wish['id'] );
					if ( is_array( $old ) ) {
						if ( in_array( $old['status'], array( self::WAITING, self::PLANNED, self::RESERVED ), true ) && $old['expires_at'] > $now ) {
							return PlanReorder::result( 'exists', 'already_waiting', array( 'wish_id' => $wish['id'] ) );
						}
						$wish['gen'] = (int) $old['gen'] + 1; // Una espera terminada se reabre con otra generación.
					}
					return true === $this->ledger['save_wish']( $scope, $wish )
						? PlanReorder::result( 'waiting', 'listed', array( 'wish_id' => $wish['id'] ) )
						: PlanReorder::result( 'error', 'save_failed' );
				}
			);
		} catch ( Throwable ) {
			return PlanReorder::result( 'error', 'unavailable' );
		}
	}

	/**
	 * Un cupo cambió en un taller: agenda el borrador de cada espera a la que ya le cabe el grupo.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param int                                        $workshop_id Taller.
	 * @return list<string> Esperas con borrador agendado.
	 */
	public function seats_changed( array $scope, int $workshop_id ): array {
		if ( ! $this->on() || $workshop_id < 1 ) {
			return array();
		}
		$planned = array();
		try {
			// Por orden de llegada, y cada plaza libre se ofrece una vez: lo ya apartado para un aviso en curso o planeado en esta pasada
			// no vuelve a contar como libre para la siguiente persona.
			$used  = $this->claimed( $scope, $workshop_id );
			$queue = array();
			foreach ( $this->ledger['waiting']( $scope, $workshop_id ) as $id ) {
				$wish = is_string( $id ) ? $this->ledger['wish']( $scope, $id ) : null;
				if ( is_array( $wish ) && self::WAITING === $wish['status'] ) {
					$queue[] = $wish;
				}
			}
			usort( $queue, static fn( array $a, array $b ): int => array( $a['created_at'], $a['id'] ) <=> array( $b['created_at'], $b['id'] ) );
			foreach ( $queue as $wish ) {
				$job = $this->plan( $scope, $wish['id'], $used );
				if ( null !== $job ) {
					$planned[] = $wish['id'];
				}
			}
		} catch ( Throwable ) {
			return $planned;
		}
		return $planned;
	}

	/**
	 * Otra espera de la misma persona en el mismo taller que sigue abierta o ya avisó. Solo si el libro sabe listarlas.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param array<string,mixed>                        $wish Espera.
	 * @return array<string,mixed>|null
	 */
	private function twin( array $scope, array $wish ): ?array {
		if ( ! ( $this->ledger['person_wishes'] ?? null ) instanceof Closure ) {
			return null;
		}
		foreach ( $this->ledger['person_wishes']( $scope, $wish['user'], $wish['workshop'] ) as $other ) {
			$other = is_string( $other ) ? $this->ledger['wish']( $scope, $other ) : null;
			if ( is_array( $other ) && $other['id'] !== $wish['id'] && in_array( $other['status'], array( self::WAITING, self::PLANNED, self::RESERVED, self::SENT ), true ) ) {
				return $other;
			}
		}
		return null;
	}

	/**
	 * Plazas ya prometidas por esperas agendadas o reservadas de un taller, por horario. Solo si el libro sabe listarlas.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param int                                        $workshop_id Taller.
	 * @return array<string,int>
	 */
	private function claimed( array $scope, int $workshop_id ): array {
		$used = array();
		if ( ! ( $this->ledger['promised'] ?? null ) instanceof Closure ) {
			return $used;
		}
		foreach ( $this->ledger['promised']( $scope, $workshop_id ) as $id ) {
			$wish = is_string( $id ) ? $this->ledger['wish']( $scope, $id ) : null;
			if ( is_array( $wish ) && is_array( $wish['planned'] ) && in_array( $wish['status'], array( self::PLANNED, self::RESERVED ), true ) ) {
				$key          = $wish['workshop'] . '|' . $wish['planned']['slot_key'];
				$used[ $key ] = ( $used[ $key ] ?? 0 ) + $wish['seats'];
			}
		}
		return $used;
	}

	/**
	 * Agenda el borrador de una espera si ahora cabe el grupo. Idempotente.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param string                                     $id Espera.
	 * @return array<string,mixed>|null Trabajo de agenda, o nulo si no procede.
	 */
	public function inventory_changed( array $scope, string $id ): ?array {
		$used = array();
		return $this->plan( $scope, $id, $used );
	}

	/**
	 * Agenda el borrador de una espera descontando las plazas ya prometidas.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param string                                     $id Espera.
	 * @param array<string,int>                          $used Plazas ya prometidas, por `taller|horario`. Se actualiza al agendar.
	 * @return array<string,mixed>|null
	 */
	private function plan( array $scope, string $id, array &$used ): ?array {
		if ( ! $this->on() ) {
			return null;
		}
		try {
			return $this->store->transaction(
				function () use ( $scope, $id, &$used ): ?array {
					$wish = $this->ledger['wish']( $scope, $id );
					if ( ! is_array( $wish ) || self::WAITING !== $wish['status'] ) {
						return null;
					}
					if ( $wish['expires_at'] <= $this->clock->now()->getTimestamp() ) {
						$this->close_wish( $scope, $wish, 'expired' );
						return null;
					}
					$offer = $this->best( $wish, $used );
					if ( null === $offer ) {
						return null;
					}
					$job_id = PlanReorder::job_id( $wish['thread'], 'seats-job', $wish['id'] . '|' . $wish['gen'] );
					try {
						$job = ! in_array( $scope['channel'], self::AGENDA, true ) ? array( 'id' => $job_id, 'status' => 'scheduled' ) : $this->agenda->handle(
							$scope,
							array(
								'id'        => $job_id,
								'thread_id' => $wish['thread'],
								'purpose'   => self::PURPOSE,
								'due_at'    => gmdate( 'Y-m-d\TH:i:s\Z', $this->clock->now()->getTimestamp() ),
							),
							'seats:' . substr( hash( 'sha256', $wish['id'] . '|' . $wish['gen'] ), 0, 48 )
						);
					} catch ( OperationRejected ) {
						return null;
					}
					$wish['status']  = self::PLANNED;
					$wish['job_id']  = $job_id;
					$wish['planned'] = array(
						'slot_key' => $offer['slot_key'],
						'start'    => $offer['start'],
					);
					if ( true !== $this->ledger['save_wish']( $scope, $wish ) ) {
						return null;
					}
					$key          = $wish['workshop'] . '|' . $offer['slot_key'];
					$used[ $key ] = ( $used[ $key ] ?? 0 ) + $wish['seats'];
					return $job;
				}
			);
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * Última comprobación antes de salir. Relee todo y, si procede, reserva y compone el texto.
	 *
	 * Con `status` `send`, quien conecta el módulo entrega `text` y después informa con {@see self::finished()} pasando este
	 * mismo resultado. Cualquier otro estado no reservó nada.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param string                                     $id Espera.
	 * @return array<string,mixed>
	 */
	public function before_send( array $scope, string $id ): array {
		$first = $this->evaluate( $scope, $id, false );
		if ( 'send' !== $first['status'] ) {
			return $first;
		}
		try {
			if ( true !== $this->ledger['move']( $scope, $id, self::PLANNED, self::RESERVED ) ) {
				return PlanReorder::result( 'skip', 'in_progress' );
			}
		} catch ( Throwable ) {
			return PlanReorder::result( 'error', 'reserve_failed' );
		}
		$token             = bin2hex( random_bytes( 8 ) );
		$this->held[ $id ] = $token;
		$again             = $this->evaluate( $scope, $id, true );
		if ( 'send' !== $again['status'] ) {
			unset( $this->held[ $id ] );
			if ( ! in_array( $again['status'], array( 'cancelled' ), true ) ) {
				$this->put_back( $scope, $id ); // Nada cambió: la espera sigue agendada y se reintenta.
			}
			return $again;
		}
		$again['token'] = $token;
		return $again;
	}

	/**
	 * Cierra la reserva con el resultado del envío.
	 *
	 * `sent` termina la espera; `failed` y `aborted` la dejan agendada; `ambiguous` la deja reservada (nadie reenvía hasta que
	 * una persona concilie).
	 *
	 * @param array<string,mixed> $result Resultado de `before_send()` con `status` `send`.
	 * @param string              $outcome `sent`, `failed`, `aborted` o `ambiguous`.
	 * @return string `sent`, `released`, `reconcile` o `not_held`.
	 */
	public function finished( array $result, string $outcome ): string {
		$id    = $result['wish_id'] ?? null;
		$token = $result['token'] ?? null;
		if ( 'send' !== ( $result['status'] ?? null ) || ! is_string( $id ) || ! is_string( $token ) || ( $this->held[ $id ] ?? null ) !== $token || ! is_array( $result['scope'] ?? null ) ) {
			return 'not_held';
		}
		unset( $this->held[ $id ] );
		try {
			if ( 'sent' === $outcome ) {
				return true === $this->ledger['move']( $result['scope'], $id, self::RESERVED, self::SENT ) ? 'sent' : 'not_held';
			}
			if ( 'failed' === $outcome || 'aborted' === $outcome ) {
				return true === $this->ledger['move']( $result['scope'], $id, self::RESERVED, self::PLANNED ) ? 'released' : 'not_held';
			}
			return 'reconcile';
		} catch ( Throwable ) {
			return 'reconcile';
		}
	}

	/**
	 * Termina la espera: la clienta ya no quiere o ya reservó por otro camino.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param string                                     $id Espera.
	 * @param string                                     $reason `withdrawal`, `purchase` o `expired`.
	 * @throws InvalidArgumentException Si el motivo no es uno de los permitidos.
	 */
	public function close( array $scope, string $id, string $reason ): void {
		if ( ! in_array( $reason, array( 'withdrawal', 'purchase', 'expired' ), true ) ) {
			throw new InvalidArgumentException( 'invalid_reason' );
		}
		$this->store->transaction(
			function () use ( $scope, $id, $reason ): void {
				$wish = $this->ledger['wish']( $scope, $id );
				if ( is_array( $wish ) && in_array( $wish['status'], array( self::WAITING, self::PLANNED, self::RESERVED ), true ) ) {
					$this->close_wish( $scope, $wish, $reason );
				}
			}
		);
	}

	/**
	 * Una sola evaluación.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $id Espera.
	 * @param bool                                       $mine Si la reserva ya es de este proceso.
	 * @return array<string,mixed>
	 */
	private function evaluate( array $scope, string $id, bool $mine ): array {
		if ( ! $this->on() ) {
			return PlanReorder::result( 'off', 'off' );
		}
		try {
			return $this->store->transaction( fn(): array => $this->judge_wish( $scope, $id, $mine ) );
		} catch ( OperationRejected $rejected ) {
			return 'not_due' === $rejected->reason ? PlanReorder::result( 'not_due', 'not_due' ) : PlanReorder::result( 'none', 'not_scheduled' );
		} catch ( Throwable ) {
			return PlanReorder::result( 'error', 'unavailable' );
		}
	}

	/**
	 * Lee la espera, la evidencia y los cupos y decide.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $id Espera.
	 * @param bool                                       $mine Si la reserva ya es de este proceso.
	 * @return array<string,mixed>
	 * @throws OperationRejected Si la agenda no deja pasar el envío por no vencido o desaparecido.
	 */
	private function judge_wish( array $scope, string $id, bool $mine ): array {
		$wish = $this->ledger['wish']( $scope, $id );
		if ( ! is_array( $wish ) ) {
			return PlanReorder::result( 'none', 'not_scheduled' );
		}
		$expected = $mine ? self::RESERVED : self::PLANNED;
		if ( self::RESERVED === $wish['status'] && ! $mine ) {
			return PlanReorder::result( 'skip', 'in_progress' );
		}
		if ( $expected !== $wish['status'] ) {
			return PlanReorder::result( 'skip', self::SENT === $wish['status'] ? 'already_sent' : ( self::CLOSED === $wish['status'] ? 'closed' : 'not_scheduled' ) );
		}
		if ( ! is_string( $wish['job_id'] ) || 1 !== preg_match( '/^[0-9a-f-]{36}$/D', $wish['job_id'] ) ) {
			return PlanReorder::result( 'none', 'not_scheduled' );
		}
		$job_id = $wish['job_id'];
		if ( $wish['expires_at'] <= $this->clock->now()->getTimestamp() ) {
			PlanReorder::cancel_job( $this->store, $scope, $job_id, 'commerce_changed' );
			$this->close_wish( $scope, $wish, 'expired' );
			return PlanReorder::result( 'cancelled', 'expired', array( 'job_id' => $job_id ) );
		}
		if ( $this->ledger['owner']( $wish['thread'] ) !== $wish['user'] ) {
			return PlanReorder::result( 'skip', 'identity' );
		}
		if ( ! in_array( $scope['channel'], self::CHANNELS, true ) ) {
			return PlanReorder::result( 'blocked', 'channel_blocked' );
		}
		$subject = $this->subject( $wish['user'], $wish['thread'] );
		if ( null === $subject ) {
			return PlanReorder::result( 'error', 'no_subject' );
		}
		$stop = PlanReorder::judge(
			$this->facts,
			self::FACTS,
			$subject,
			$scope['channel'],
			array(
				'order_id' => 0,
				'at'       => $wish['created_at'],
			)
		);
		if ( null !== $stop ) {
			if ( null !== $stop['cancel'] ) {
				PlanReorder::cancel_job( $this->store, $scope, $job_id, $stop['cancel'] );
				$this->close_wish( $scope, $wish, 'permission_missing' === $stop['cancel'] ? 'withdrawal' : $stop['reason'] );
			}
			return PlanReorder::result( $stop['status'], $stop['reason'], array( 'job_id' => $job_id ) );
		}
		$twin = $this->twin( $scope, $wish );
		if ( null !== $twin && self::SENT === $twin['status'] ) {
			// Nunca más de un aviso por persona y taller.
			PlanReorder::cancel_job( $this->store, $scope, $job_id, 'commerce_changed' );
			$this->close_wish( $scope, $wish, 'duplicate' );
			return PlanReorder::result( 'skip', 'already_notified', array( 'job_id' => $job_id ) );
		}
		$offer = $this->best( $wish );
		if ( null === $offer ) {
			PlanReorder::cancel_job( $this->store, $scope, $job_id, 'commerce_changed' );
			$this->reopen( $scope, $wish );
			return PlanReorder::result( 'cancelled', 'no_seats', array( 'job_id' => $job_id ) );
		}
		if ( ! is_array( $wish['planned'] ) || $wish['planned']['slot_key'] !== $offer['slot_key'] || $wish['planned']['start'] !== $offer['start'] ) {
			// Cambió la hora o el horario con cupo: la salida anterior ya no corresponde. Se agenda otra con lo vigente.
			PlanReorder::cancel_job( $this->store, $scope, $job_id, 'commerce_changed' );
			$this->reopen( $scope, $wish );
			$next = $mine ? null : $this->inventory_changed( $scope, $id );
			return PlanReorder::result( 'cancelled', 'rescheduled', array( 'job_id' => $job_id ) + ( null === $next ? array() : array( 'next_job_id' => $next['id'] ) ) );
		}
		$open = $this->ledger['allows']( $scope['channel'], $wish['thread'], $scope['team'] );
		$via  = 'template' === $open ? 'template' : 'text';
		if ( true !== $open && 'template' !== $open ) {
			// El libro puede explicar por qué no se puede escribir (`window_closed`, `template_not_approved`...); sin motivo, `channel_closed`.
			return PlanReorder::result( 'blocked', is_string( $open ) && 1 === preg_match( '/^[a-z_]{3,40}$/D', $open ) ? $open : 'channel_closed', array( 'job_id' => $job_id ) );
		}
		if ( ! $mine && in_array( $scope['channel'], self::AGENDA, true ) ) {
			$agenda = $this->agenda->due( $scope, $job_id );
			if ( 'held' !== $agenda['status'] || 'allowed' !== $agenda['reason'] ) {
				return PlanReorder::from_agenda( $agenda, $job_id );
			}
		}
		try {
			$title = $this->ledger['title']( $wish['workshop'] );
			$text  = PlanReorder::sections(
				$this->copy->render(
					'workshop',
					array(
						'workshop' => self::plain( is_string( $title ) && '' !== trim( $title ) ? $title : 'el taller' ),
						'slot'     => self::plain( $offer['label'] ),
						'seats'    => 1 === $wish['seats'] ? '1 persona' : $wish['seats'] . ' personas',
						'venue'    => '',
						'url'      => '',
					)
				),
				array( 'seats' )
			)['seats'];
		} catch ( Throwable ) {
			return PlanReorder::result( 'error', 'copy_failed', array( 'job_id' => $job_id ) );
		}
		return PlanReorder::result(
			'send',
			'allowed',
			array(
				'job_id'    => $job_id,
				'wish_id'   => $id,
				'scope'     => $scope,
				'text'      => $text,
				'via'       => $via,
				'variables' => array(
					'workshop' => self::plain( is_string( $title ) && '' !== trim( $title ) ? $title : 'el taller' ),
					'slot'     => self::plain( $offer['label'] ),
				),
				'thread_id' => $wish['thread'],
				'team_id'   => $scope['team'],
				'channel'   => $scope['channel'],
				'workshop'  => $wish['workshop'],
				'slot_key'  => $offer['slot_key'],
				'seats'     => $wish['seats'],
			)
		);
	}

	/**
	 * Horarios del taller donde cabe el grupo entero, con lo que Talleres dice ahora.
	 *
	 * @param array<string,mixed> $wish Espera.
	 * @param array<string,int>   $used Plazas ya prometidas a otras esperas, por `taller|horario`.
	 * @return list<array{workshop_id:int,slot_key:string,label:string,start:int,available:int,seats:int}>|null Nulo si no cabe.
	 */
	private function fits( array $wish, array $used = array() ): ?array {
		$found = array();
		foreach ( $this->workshops->offers( $wish['seats'] ) as $offer ) {
			if ( $offer['workshop_id'] !== $wish['workshop'] || ( '' !== $wish['slot_key'] && $offer['slot_key'] !== $wish['slot_key'] ) || $offer['available'] - ( $used[ $wish['workshop'] . '|' . $offer['slot_key'] ] ?? 0 ) < $wish['seats'] ) {
				continue;
			}
			$found[] = array(
				'workshop_id' => $offer['workshop_id'],
				'slot_key'    => $offer['slot_key'],
				'label'       => $offer['label'],
				'start'       => $offer['start'],
				'available'   => $offer['available'],
				'seats'       => $offer['seats'],
			);
		}
		return array() === $found ? null : $found;
	}

	/**
	 * El horario más próximo con cupo para el grupo.
	 *
	 * @param array<string,mixed> $wish Espera.
	 * @param array<string,int>   $used Plazas ya prometidas a otras esperas, por `taller|horario`.
	 * @return array{workshop_id:int,slot_key:string,label:string,start:int,available:int,seats:int}|null
	 */
	private function best( array $wish, array $used = array() ): ?array {
		$offers = $this->fits( $wish, $used );
		if ( null === $offers ) {
			return null;
		}
		usort(
			$offers,
			static fn( array $a, array $b ): int => array( 0 === $a['start'] ? PHP_INT_MAX : $a['start'], $a['slot_key'] ) <=> array( 0 === $b['start'] ? PHP_INT_MAX : $b['start'], $b['slot_key'] )
		);
		return $offers[0];
	}

	/**
	 * Vuelve a esperar con otra generación: el cupo que había ya no sirve, pero puede reaparecer.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param array<string,mixed>                        $wish Espera.
	 */
	private function reopen( array $scope, array $wish ): void {
		$wish['status']  = self::WAITING;
		$wish['job_id']  = null;
		$wish['planned'] = null;
		$wish['gen']     = (int) $wish['gen'] + 1;
		$this->ledger['save_wish']( $scope, $wish );
	}

	/**
	 * Termina la espera y cancela su trabajo si lo hay.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param array<string,mixed>                        $wish Espera.
	 * @param string                                     $reason Causa.
	 */
	private function close_wish( array $scope, array $wish, string $reason ): void {
		if ( is_string( $wish['job_id'] ) ) {
			PlanReorder::cancel_job( $this->store, $scope, $wish['job_id'], 'purchase' === $reason ? 'commerce_changed' : ( 'withdrawal' === $reason ? 'permission_missing' : 'commerce_changed' ) );
		}
		$wish['status'] = self::CLOSED;
		$wish['reason'] = $reason;
		$this->ledger['save_wish']( $scope, $wish );
	}

	/**
	 * Devuelve la reserva a «agendada» cuando la relectura no dejó salir pero tampoco invalidó nada.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $id Espera.
	 */
	private function put_back( array $scope, string $id ): void {
		try {
			$this->ledger['move']( $scope, $id, self::RESERVED, self::PLANNED );
		} catch ( Throwable ) {
			unset( $id ); // Queda reservada: no sale nada hasta conciliar, nunca un duplicado.
		}
	}

	/**
	 * Persona del libro, validada.
	 *
	 * @param int    $user Cuenta.
	 * @param string $thread Hilo de la espera: el libro lo usa para leer permiso y canal.
	 * @return array{email:string,user_id:int,person:string,aliases:list<string>}|null
	 * @throws InvalidArgumentException Si el libro devuelve algo fuera de contrato.
	 */
	private function subject( int $user, string $thread ): ?array {
		$row = $this->ledger['subject']( $user, $thread );
		if ( null === $row ) {
			return null;
		}
		if ( ! is_array( $row ) || ! is_string( $row['person'] ?? null ) || 1 !== preg_match( '/^[0-9a-f]{64}$/D', $row['person'] )
			|| ! is_string( $row['email'] ?? null ) || ! is_array( $row['aliases'] ?? null ) ) {
			throw new InvalidArgumentException( 'bad_subject' );
		}
		return array(
			'email'   => $row['email'],
			'user_id' => $user,
			'person'  => $row['person'],
			'aliases' => array_values( $row['aliases'] ),
		);
	}

	/**
	 * Quita lo que una plantilla de texto plano no admite.
	 *
	 * @param string $value Dato publicado por Talleres.
	 */
	public static function plain( string $value ): string {
		$clean = preg_replace( '/[<>{}\x00-\x1F\x7F]+/u', ' ', $value );
		return mb_substr( trim( is_string( $clean ) ? $clean : '' ), 0, 120 );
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
