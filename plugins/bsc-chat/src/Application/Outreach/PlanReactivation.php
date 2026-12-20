<?php
/**
 * Reactivación por inactividad.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ContactFacts;
use BSC\Chat\Ports\FollowupStore;
use BSC\Chat\Ports\ReplyComposer;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

/**
 * Escribir a quien lleva meses sin comprar **no es lo mismo** que avisarle de que podría necesitar reponer algo: aquí no hay
 * fecha estimada ni producto, y el texto no sugiere que se le haya acabado nada ({@see PlanReorder}). Esta clase decide solo
 * cuándo corresponde ese mensaje de inactividad, con las reglas del correo de inactividad del tema (`bsc_inactive_email_months`,
 * meses de calendario desde la última compra pagada) y sin emitir ningún cupón: el cupón de reactivación lo emite el correo.
 *
 * Reglas:
 *  - Hay inactividad solo si pasaron los meses configurados desde la última compra pagada **y** no más de
 *    {@see self::MAX_MONTHS}; una persona con un aplazamiento vigente («todavía me queda») no está inactiva.
 *  - Una compra nueva por cualquier canal, la baja o una incidencia abierta **cancelan** el borrador; sin autorización efectiva
 *    no hay borrador. Si el correo de inactividad ya salió por esa compra, el chat no repite.
 *  - Antes de salir se relee todo y se reserva el contacto (`inactive:<persona>:<semana>`, la misma reserva que usa el correo),
 *    con el tope de 7 días móviles entre canales y motivos, y se relee una vez más con la reserva en la mano. Ante cualquier
 *    duda no sale nada; un fallo de lectura es `error`, nunca una baja.
 *
 * Usa el mismo libro que {@see PlanReorder} (`owner`, `subject`, `history`, `prefs`, `email_sent`, `job_ref`, `save_job_ref`)
 * y tres funciones más:
 *  - `inactive_months(): int` meses de inactividad del tema.
 *  - `reactivated_for( int $user ): int` compra (instante UTC) para la que el chat ya escribió, o cero.
 *  - `mark_reactivated( int $user, int $purchase_at ): bool` deja esa marca.
 */
final class PlanReactivation {
	/** Pasados estos meses sin comprar ya no se escribe: es una lista fría, no inactividad reciente. */
	public const MAX_MONTHS = 24;

	/** Funciones del libro que exige esta clase. */
	private const REQUIRED = array( 'owner', 'subject', 'history', 'prefs', 'email_sent', 'inactive_months', 'reactivated_for', 'mark_reactivated', 'job_ref', 'save_job_ref' );

	/**
	 * Interruptor del módulo.
	 *
	 * @var Closure():mixed
	 */
	private Closure $enabled;

	/**
	 * Inyecta las dependencias.
	 *
	 * @param array<string,Closure> $ledger Libro de la persona y del hilo (contrato en el docblock de la clase).
	 * @param Clock                 $clock Reloj UTC.
	 * @param FollowupStore         $store Agenda (para cancelar un trabajo propio).
	 * @param ScheduleFollowup      $agenda Agenda de seguimientos.
	 * @param ReserveContact        $reserve Reserva de contacto entre canales.
	 * @param ContactFacts          $facts Permiso, baja, compra e incidencia, leídos por el servidor.
	 * @param ReplyComposer         $copy Textos de `messages/es_CO/reactivation.md`.
	 * @param callable              $enabled `fn(): bool` interruptor del módulo, apagado por defecto.
	 * @throws InvalidArgumentException Si el libro está incompleto.
	 */
	public function __construct(
		private readonly array $ledger,
		private readonly Clock $clock,
		private readonly FollowupStore $store,
		private readonly ScheduleFollowup $agenda,
		private readonly ReserveContact $reserve,
		private readonly ContactFacts $facts,
		private readonly ReplyComposer $copy,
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
	 * Agenda o cancela el borrador de reactivación del hilo. Idempotente: se puede llamar tras cualquier cambio.
	 *
	 * Resultado: `status` `scheduled`, `exists`, `cancelled`, `blocked`, `none`, `skip`, `off` o `error`; `reason`; `job_id` y
	 * `due_at` si hay trabajo.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param int                                        $user Cuenta.
	 * @param string                                     $thread Hilo.
	 * @return array<string,mixed>
	 */
	public function plan( array $scope, int $user, string $thread ): array {
		if ( ! $this->on() ) {
			return PlanReorder::result( 'off', 'off' );
		}
		$guard = $this->guard( $user, $thread );
		if ( null !== $guard ) {
			return $guard;
		}
		try {
			$now     = $this->clock->now()->getTimestamp();
			$subject = $this->subject( $user );
			$last    = $this->last( $user );
			if ( null === $subject || null === $last ) {
				return PlanReorder::result( 'none', 'no_history' );
			}
			$stop = PlanReorder::judge( $this->facts, 'inactive', $subject, PlanReorder::CHANNEL, $last );
			if ( null !== $stop ) {
				$this->cancel_slot( $scope, $user, $stop['cancel'] );
				return PlanReorder::result( $stop['status'], $stop['reason'] );
			}
			$due = $this->eligible( $user, $last, $now );
			if ( is_string( $due ) ) {
				$had = $this->cancel_slot( $scope, $user, 'commerce_changed' );
				return PlanReorder::result( $had ? 'cancelled' : 'none', $due );
			}
			$job_id = PlanReorder::job_id( $thread, 'inactive', $last['order_id'] . ':' . $last['at'] );
			$old    = $this->ledger['job_ref']( $user, 'inactive' );
			if ( is_string( $old ) && $old !== $job_id ) {
				PlanReorder::cancel_job( $this->store, $scope, $old, 'commerce_changed' ); // Compró de nuevo: el borrador anterior ya no corresponde.
			}
			$job = array(
				'id'        => $job_id,
				'thread_id' => $thread,
				'purpose'   => 'replenish',
				'due_at'    => gmdate( 'Y-m-d\TH:i:s\Z', $due ),
			);
			try {
				$saved = $this->agenda->handle( $scope, $job, 'inactive:' . substr( hash( 'sha256', $thread . '|inactive|' . $last['order_id'] . ':' . $last['at'] ), 0, 48 ) );
				if ( 'cancelled' === ( $saved['status'] ?? null ) ) {
					return PlanReorder::result( 'cancelled', 'cancelled_earlier', array( 'job_id' => $job_id ) );
				}
				$status = 'scheduled';
			} catch ( OperationRejected $rejected ) {
				if ( 'conflict' !== $rejected->reason ) {
					return PlanReorder::result( 'error', 'invalid_request' );
				}
				$status = 'exists';
			}
			if ( $old !== $job_id && true !== $this->ledger['save_job_ref']( $user, 'inactive', $job_id ) ) {
				return PlanReorder::result( 'error', 'save_failed' );
			}
			return PlanReorder::result(
				$status,
				'draft',
				array(
					'job_id' => $job_id,
					'due_at' => $job['due_at'],
				)
			);
		} catch ( Throwable ) {
			return PlanReorder::result( 'error', 'unavailable' );
		}
	}

	/**
	 * Última comprobación antes de salir. Relee todo y, si procede, reserva el contacto y compone el texto.
	 *
	 * Con `status` `send`, quien llama debe enviar `text` y después informar con {@see self::finished()} pasando este mismo
	 * resultado. Cualquier otro estado no reservó nada.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param int                                        $user Cuenta.
	 * @param string                                     $thread Hilo.
	 * @return array<string,mixed>
	 */
	public function before_send( array $scope, int $user, string $thread ): array {
		if ( ! $this->on() ) {
			return PlanReorder::result( 'off', 'off' );
		}
		$guard = $this->guard( $user, $thread );
		if ( null !== $guard ) {
			return $guard;
		}
		if ( PlanReorder::CHANNEL !== $scope['channel'] ) {
			return PlanReorder::result( 'blocked', 'channel_blocked' );
		}
		try {
			$now     = $this->clock->now()->getTimestamp();
			$subject = $this->subject( $user );
			$last    = $this->last( $user );
			$job_id  = $this->ledger['job_ref']( $user, 'inactive' );
			if ( null === $subject || null === $last || ! is_string( $job_id ) ) {
				return PlanReorder::result( 'none', 'not_scheduled' );
			}
			$job = $this->store->find( $scope, $job_id );
			if ( null === $job || ! in_array( $job['status'] ?? null, array( 'scheduled', 'held', 'blocked' ), true ) ) {
				return PlanReorder::result( 'none', 'not_scheduled' );
			}
			$stop = PlanReorder::judge( $this->facts, 'inactive', $subject, PlanReorder::CHANNEL, $last );
			if ( null !== $stop ) {
				PlanReorder::cancel_job( $this->store, $scope, $job_id, $stop['cancel'] );
				return PlanReorder::result( $stop['status'], $stop['reason'], array( 'job_id' => $job_id ) );
			}
			$due = $this->eligible( $user, $last, $now );
			if ( is_string( $due ) || PlanReorder::job_id( $thread, 'inactive', $last['order_id'] . ':' . $last['at'] ) !== $job_id ) {
				PlanReorder::cancel_job( $this->store, $scope, $job_id, 'commerce_changed' );
				return PlanReorder::result( 'cancelled', is_string( $due ) ? $due : 'superseded', array( 'job_id' => $job_id ) );
			}
			$agenda = $this->agenda->due( $scope, $job_id );
			if ( 'held' !== $agenda['status'] || 'allowed' !== $agenda['reason'] ) {
				return PlanReorder::from_agenda( $agenda, $job_id );
			}
			$ref     = 'inactive:' . $subject['person'] . ':' . PlanReorder::period( $now );
			$outcome = $this->reserve->reserve( $ref, PlanReorder::CHANNEL, $this->subject_of( $subject, $last ) );
			if ( ReserveContact::RESERVED !== $outcome ) {
				$why = PlanReorder::from_reserve( $outcome );
				if ( null !== $why['cancel'] ) {
					PlanReorder::cancel_job( $this->store, $scope, $job_id, $why['cancel'] );
				}
				return PlanReorder::result( $why['status'], $why['reason'], array( 'job_id' => $job_id ) );
			}
			try {
				// Con la reserva en la mano: una compra, un aplazamiento o un correo que llegó en medio gana la carrera.
				$again = $this->last( $user );
				$when  = $this->clock->now()->getTimestamp();
				if ( null === $again || $again !== $last || is_string( $this->eligible( $user, $again, $when ) ) ) {
					$this->reserve->finish( $ref, PlanReorder::CHANNEL, 'aborted' );
					return PlanReorder::result( 'cancelled', 'superseded', array( 'job_id' => $job_id ) );
				}
				$text = PlanReorder::sections( $this->copy->render( 'reactivation' ), array( 'notice' ) )['notice'];
			} catch ( Throwable ) {
				$this->reserve->finish( $ref, PlanReorder::CHANNEL, 'aborted' );
				return PlanReorder::result( 'error', 'unavailable', array( 'job_id' => $job_id ) );
			}
			return PlanReorder::result(
				'send',
				'allowed',
				array(
					'job_id'  => $job_id,
					'text'    => $text,
					'ref'     => $ref,
					'channel' => PlanReorder::CHANNEL,
					'user'    => $user,
					'last_at' => $last['at'],
				)
			);
		} catch ( OperationRejected $rejected ) {
			return 'not_due' === $rejected->reason
				? PlanReorder::result( 'not_due', 'not_due' )
				: PlanReorder::result( 'none', 'not_scheduled' );
		} catch ( Throwable ) {
			return PlanReorder::result( 'error', 'unavailable' );
		}
	}

	/**
	 * Cierra la reserva con el resultado del envío.
	 *
	 * `sent` y `ambiguous` dejan la marca de que ya se escribió por esa compra (si pudo salir, no se repite); `failed` y
	 * `aborted` devuelven la reserva y no marcan nada. Un proceso ajeno no puede cerrarla (`not_held`).
	 *
	 * @param array<string,mixed> $sent Resultado de `before_send` con `status` `send`.
	 * @param string              $outcome `sent`, `failed`, `aborted` o `ambiguous`.
	 * @return string `sent`, `released`, `reconcile` o `not_held`.
	 */
	public function finished( array $sent, string $outcome ): string {
		if ( 'send' !== ( $sent['status'] ?? null ) || ! is_string( $sent['ref'] ?? null ) || ! is_string( $sent['channel'] ?? null )
			|| ! is_int( $sent['user'] ?? null ) || ! is_int( $sent['last_at'] ?? null ) ) {
			return 'not_held';
		}
		$result = $this->reserve->finish( $sent['ref'], $sent['channel'], $outcome );
		if ( in_array( $outcome, array( 'sent', 'ambiguous' ), true ) && in_array( $result, array( 'sent', 'reconcile' ), true ) ) {
			try {
				$this->ledger['mark_reactivated']( $sent['user'], $sent['last_at'] );
			} catch ( Throwable ) {
				unset( $sent ); // La reserva ya quedó cerrada: lo peor que pasa es un mensaje repetido la semana siguiente.
			}
		}
		return $result;
	}

	/**
	 * Instante de salida (UTC) si la persona está inactiva ahora, o el motivo por el que no.
	 *
	 * @param int                        $user Cuenta.
	 * @param array{order_id:int,at:int} $last Última compra pagada.
	 * @param int                        $now Instante UTC.
	 * @throws InvalidArgumentException Si el libro devuelve algo fuera de contrato.
	 * @return int|string Instante de salida, o `not_inactive`, `too_old`, `deferral_active`, `already_reactivated`, `already_emailed`.
	 */
	private function eligible( int $user, array $last, int $now ): int|string {
		$months = $this->ledger['inactive_months']();
		if ( ! is_int( $months ) ) {
			throw new InvalidArgumentException( 'bad_months' );
		}
		$due = self::due_at( $last['at'], max( 1, min( self::MAX_MONTHS, $months ) ) );
		if ( $due > $now + PlanReorder::HORIZON_DAYS * 86400 ) {
			return 'not_inactive';
		}
		if ( $now >= self::due_at( $last['at'], self::MAX_MONTHS ) ) {
			return 'too_old';
		}
		$prefs = $this->ledger['prefs']( $user );
		if ( ! is_array( $prefs ) ) {
			throw new InvalidArgumentException( 'bad_prefs' );
		}
		foreach ( $prefs as $pref ) {
			if ( ! is_array( $pref ) || ! is_int( $pref['defer_until'] ?? null ) ) {
				throw new InvalidArgumentException( 'bad_prefs' );
			}
			if ( $pref['defer_until'] > $now ) {
				return 'deferral_active'; // «Todavía me queda»: no es inactividad.
			}
		}
		if ( $this->ledger['reactivated_for']( $user ) === $last['at'] ) {
			return 'already_reactivated';
		}
		if ( true === $this->ledger['email_sent']( $last['order_id'], 'inactive' ) ) {
			return 'already_emailed';
		}
		return $due;
	}

	/**
	 * Instante de salida: la hora del día en que se cumplen los meses de calendario desde la compra, con el tope de fin de mes.
	 *
	 * @param int $purchase_at Última compra, UTC.
	 * @param int $months Meses de calendario.
	 */
	public static function due_at( int $purchase_at, int $months ): int {
		$zone   = new DateTimeZone( PlanReorder::ZONE );
		$bought = ( new DateTimeImmutable( '@' . $purchase_at ) )->setTimezone( $zone );
		$target = $bought->modify( 'first day of this month' )->modify( '+' . max( 1, $months ) . ' months' );
		$day    = min( (int) $bought->format( 'j' ), (int) $target->format( 't' ) );
		return $target->setDate( (int) $target->format( 'Y' ), (int) $target->format( 'n' ), $day )->setTime( PlanReorder::SEND_HOUR, 0 )->getTimestamp();
	}

	/**
	 * Sujeto para la evidencia y la reserva.
	 *
	 * @param array<string,mixed>        $subject Persona.
	 * @param array{order_id:int,at:int} $last Última compra pagada.
	 * @return array<string,mixed>
	 */
	private function subject_of( array $subject, array $last ): array {
		return array(
			'email'           => $subject['email'],
			'user_id'         => $subject['user_id'],
			'origin_at'       => $last['at'],
			'origin_order_id' => $last['order_id'],
			'aliases'         => $subject['aliases'],
		);
	}

	/**
	 * Cuenta y dueño del hilo. Un hilo ajeno o sin verificar no recibe nada, ni siquiera un motivo.
	 *
	 * @param int    $user Cuenta.
	 * @param string $thread Hilo.
	 * @return array<string,mixed>|null Resultado de rechazo, o nulo si todo cuadra.
	 */
	private function guard( int $user, string $thread ): ?array {
		if ( $user < 1 || 1 !== preg_match( '/^[A-Za-z0-9-]{1,36}$/D', $thread ) ) {
			return PlanReorder::result( 'skip', 'invalid' );
		}
		try {
			$owner = $this->ledger['owner']( $thread );
		} catch ( Throwable ) {
			return PlanReorder::result( 'error', 'read_failed' );
		}
		return ( is_int( $owner ) && $owner === $user ) ? null : PlanReorder::result( 'skip', 'identity' );
	}

	/**
	 * Persona del libro, validada.
	 *
	 * @param int $user Cuenta.
	 * @return array{email:string,user_id:int,person:string,aliases:list<string>}|null
	 * @throws InvalidArgumentException Si el libro devuelve algo fuera de contrato.
	 */
	private function subject( int $user ): ?array {
		$row = $this->ledger['subject']( $user );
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
	 * Última compra pagada, validada. Nulo si no hay ninguna.
	 *
	 * @param int $user Cuenta.
	 * @return array{order_id:int,at:int}|null
	 * @throws InvalidArgumentException Si el libro devuelve algo fuera de contrato.
	 */
	private function last( int $user ): ?array {
		$rows = $this->ledger['history']( $user );
		if ( ! is_array( $rows ) ) {
			throw new InvalidArgumentException( 'bad_history' );
		}
		$best = null;
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! is_int( $row['order_id'] ?? null ) || $row['order_id'] < 1 || ! is_int( $row['at'] ?? null ) || $row['at'] < 1 ) {
				throw new InvalidArgumentException( 'bad_history' );
			}
			if ( null === $best || array( $row['at'], $row['order_id'] ) > array( $best['at'], $best['order_id'] ) ) {
				$best = array(
					'order_id' => $row['order_id'],
					'at'       => $row['at'],
				);
			}
		}
		return $best;
	}

	/**
	 * Cancela el trabajo abierto de la casilla `inactive`.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param int                                        $user Cuenta.
	 * @param string|null                                $reason Causa; nulo si el estado no cancela.
	 * @return bool Verdadero si había uno abierto.
	 */
	private function cancel_slot( array $scope, int $user, ?string $reason ): bool {
		if ( null === $reason ) {
			return false;
		}
		$ref = $this->ledger['job_ref']( $user, 'inactive' );
		return is_string( $ref ) && PlanReorder::cancel_job( $this->store, $scope, $ref, $reason );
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
