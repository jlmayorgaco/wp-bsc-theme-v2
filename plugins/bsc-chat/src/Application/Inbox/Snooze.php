<?php
/**
 * Posponer un chat hasta una hora o hasta que la clienta escriba.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Inbox;

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Data\CommandInput;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\Clock;
use Closure;

/**
 * Un chat pospuesto sale de la lista y vuelve a la hora indicada o antes, si llega un mensaje.
 *
 * No toca el estado de la conversación ni su historial: solo marca cuándo debe ocultarse. La
 * lista consulta hidden() y quita esos hilos; el flujo de entrada llama on_message() y un
 * trabajo periódico llama wake_due(). Las horas son segundos Unix UTC.
 */
final readonly class Snooze {
	/** Antelación mínima, en segundos: evita posposiciones que ya vencieron al guardarse. */
	public const MIN_SECONDS = 60;

	/** Plazo máximo, en segundos (30 días). */
	public const MAX_SECONDS = 2592000;

	/**
	 * Recibe el reloj y los cierres del almacén.
	 *
	 * @param Clock   $clock Reloj UTC.
	 * @param Closure $allows Política de acceso al hilo, igual que en AddNote.
	 * @param Closure $scope Hilo del equipo: devuelve su responsable o null si no existe en el equipo.
	 * @param Closure $store Guarda la posposición. Reemplaza una anterior del mismo hilo, también la ya despertada: la clave es `thread_id`, así que el almacén usa
	 *                       `INSERT INTO {prefix}bsc_chat_snoozes (thread_id,team_id,until_at,actor_id,created_at,woken_at,wake_reason) VALUES (%s,%d,%d,%d,%d,NULL,NULL)
	 *                       ON DUPLICATE KEY UPDATE team_id=VALUES(team_id), until_at=VALUES(until_at), actor_id=VALUES(actor_id), created_at=VALUES(created_at), woken_at=NULL, wake_reason=NULL`.
	 * @param Closure $release Cierra la posposición activa de forma condicional; devuelve si la cerró. Con motivo `time` recibe el `until` leído y solo cierra
	 *                         si sigue siendo ese y ya venció (`... WHERE thread_id=%s AND team_id=%d AND woken_at IS NULL AND until_at=%d AND until_at<=%d`): una
	 *                         posposición nueva hecha entre la lectura y el cierre no se toca.
	 * @param Closure $hidden Hilos del equipo que siguen pospuestos a la hora dada.
	 * @param Closure $due Hilos del equipo cuya hora ya llegó y siguen activos.
	 * @phpstan-param Closure(int,string,int,int,string,?int):bool $allows Persona, capacidad, cuenta, equipo, canal y responsable.
	 * @phpstan-param Closure(string,int):?array{owner:?int} $scope Hilo y equipo.
	 * @phpstan-param Closure(string,int,int,int,int):void $store Hilo, equipo, hora de regreso, persona y ahora.
	 * @phpstan-param Closure(string,int,string,int,?int):bool $release Hilo, equipo, motivo (`time`, `message` o `manual`), ahora y `until` leído (solo con `time`).
	 * @phpstan-param Closure(int,int):list<string> $hidden Equipo y ahora.
	 * @phpstan-param Closure(int,int,int):array<string,int> $due Equipo, ahora y máximo; hilo => hora de regreso leída.
	 */
	public function __construct(
		private Clock $clock,
		private Closure $allows,
		private Closure $scope,
		private Closure $store,
		private Closure $release,
		private Closure $hidden,
		private Closure $due
	) {}

	/**
	 * Pospone un chat hasta una hora.
	 *
	 * @param Actor  $actor Persona autenticada.
	 * @param string $thread Hilo.
	 * @param int    $until Hora de regreso, en segundos Unix.
	 * @param int    $account Cuenta verificada por el servidor.
	 * @param string $channel Canal verificado por el servidor.
	 * @return array{thread:string,until:int}
	 * @throws OperationRejected Si la hora o el hilo no son válidos, o si falta permiso.
	 */
	public function snooze( Actor $actor, string $thread, int $until, int $account, string $channel ): array {
		$now = $this->now();
		if ( $until < $now + self::MIN_SECONDS || $until > $now + self::MAX_SECONDS ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$this->authorize( $actor, $thread, $account, $channel );
		( $this->store )( $thread, $actor->team_id, $until, $actor->id, $now );
		return array(
			'thread' => $thread,
			'until'  => $until,
		);
	}

	/**
	 * Quita la posposición antes de la hora.
	 *
	 * @param Actor  $actor Persona autenticada.
	 * @param string $thread Hilo.
	 * @param int    $account Cuenta verificada por el servidor.
	 * @param string $channel Canal verificado por el servidor.
	 * @return bool Verdadero si había una posposición activa.
	 * @throws OperationRejected Si el hilo no es válido o falta permiso.
	 */
	public function resume( Actor $actor, string $thread, int $account, string $channel ): bool {
		$this->authorize( $actor, $thread, $account, $channel );
		return ( $this->release )( $thread, $actor->team_id, 'manual', $this->now(), null );
	}

	/**
	 * Devuelve el chat porque la clienta escribió. Lo llama el flujo de entrada, sin persona.
	 *
	 * @param string $thread Hilo.
	 * @param int    $team Equipo del hilo.
	 * @return bool Verdadero si estaba pospuesto.
	 */
	public function on_message( string $thread, int $team ): bool {
		if ( ! CommandInput::uuid( $thread ) || $team < 1 ) {
			return false;
		}
		return ( $this->release )( $thread, $team, 'message', $this->now(), null );
	}

	/**
	 * Cierra las posposiciones cuya hora llegó y devuelve los hilos.
	 *
	 * @param int $team Equipo.
	 * @param int $limit Máximo por pasada.
	 * @return list<string>
	 */
	public function wake_due( int $team, int $limit = 100 ): array {
		$now   = $this->now();
		$woken = array();
		foreach ( ( $this->due )( $team, $now, max( 1, min( 500, $limit ) ) ) as $thread => $until ) {
			// Se cierra con el `until` leído: si la asesora volvió a posponer entre tanto, no coincide y no se toca.
			if ( ( $this->release )( (string) $thread, $team, 'time', $now, $until ) ) {
				$woken[] = (string) $thread;
			}
		}
		return $woken;
	}

	/**
	 * Hilos que la lista debe ocultar ahora.
	 *
	 * @param int $team Equipo autorizado.
	 * @return list<string>
	 */
	public function hidden( int $team ): array {
		return array_values( ( $this->hidden )( $team, $this->now() ) );
	}

	/**
	 * Comprueba hilo, equipo y permiso.
	 *
	 * @param Actor  $actor Persona.
	 * @param string $thread Hilo.
	 * @param int    $account Cuenta.
	 * @param string $channel Canal.
	 * @throws OperationRejected Si no es válido.
	 */
	private function authorize( Actor $actor, string $thread, int $account, string $channel ): void {
		if ( ! CommandInput::uuid( $thread ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$found = ( $this->scope )( $thread, $actor->team_id );
		if ( null === $found ) {
			throw new OperationRejected( 'thread_not_found' );
		}
		if ( ! ( $this->allows )( $actor->id, 'bsc_chat_reply', $account, $actor->team_id, $channel, $found['owner'] ) ) {
			throw new OperationRejected( 'forbidden' );
		}
	}

	/** Hora actual en segundos Unix. */
	private function now(): int {
		return $this->clock->now()->getTimestamp();
	}
}
