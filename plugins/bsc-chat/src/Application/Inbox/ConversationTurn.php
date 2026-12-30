<?php
/**
 * Ordena una ráfaga de mensajes de la clienta en un solo turno.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Inbox;

use BSC\Chat\Domain\Assistant\AssistantPolicy;
use DateTimeImmutable;

/**
 * Reglas puras de la ráfaga (MSG02). No lee ni escribe: reciben líneas y un reloj inyectado.
 *
 * Tres órdenes distintos. La posición estable en el hilo (`sequence_no`) es lo que ve la asesora y no se toca. El identificador del
 * proveedor solo sirve para no contar dos veces el mismo hecho. El orden de proceso (`arrival`) desempata cuando dos mensajes dicen
 * la misma hora. El turno se redacta con el orden en que la clienta los escribió (`occurred_at`), no con el de llegada.
 */
final class ConversationTurn {
	/** Segundos de silencio antes de contestar. Cada mensaje nuevo reinicia la espera. */
	public const WAIT = 3;
	/** Tope en segundos desde el primer mensaje sin contestar: una clienta que escribe sin parar igual recibe respuesta. */
	public const CAP = 15;
	/** Un mensaje que llega fuera de orden dentro de esta ventana (segundos) todavía cuenta para el turno. */
	public const LATE = 120;
	/** Máximo de líneas y de caracteres que entran en un turno. */
	public const MAX_LINES = 12;
	public const MAX_CHARS = 1900;

	/**
	 * Momento en que el turno puede contestar.
	 *
	 * @param DateTimeImmutable      $now   Reloj inyectado.
	 * @param DateTimeImmutable|null $first Hora de recepción del mensaje sin contestar más antiguo.
	 * @param int                    $wait  Silencio exigido.
	 * @param int                    $cap   Tope desde el primer mensaje.
	 */
	public static function due( DateTimeImmutable $now, ?DateTimeImmutable $first, int $wait = self::WAIT, int $cap = self::CAP ): DateTimeImmutable {
		$wait = max( 0, min( 60, $wait ) );
		$cap  = max( $wait, min( 300, $cap ) );
		$due  = $now->modify( '+' . $wait . ' seconds' );
		if ( null !== $first ) {
			$limit = $first->modify( '+' . $cap . ' seconds' );
			if ( $limit < $due ) {
				$due = $limit;
			}
		}
		return $due < $now ? $now : $due;
	}

	/**
	 * Indica si un mensaje que llegó con una hora anterior a la última entrada todavía pertenece al turno abierto.
	 *
	 * @param DateTimeImmutable|null $last_inbound Última entrada registrada del hilo.
	 * @param DateTimeImmutable      $at           Hora del mensaje.
	 * @param DateTimeImmutable|null $resolved     Resolución del hilo.
	 * @param int                    $window       Ventana en segundos.
	 */
	public static function is_late( ?DateTimeImmutable $last_inbound, DateTimeImmutable $at, ?DateTimeImmutable $resolved, int $window = self::LATE ): bool {
		if ( null !== $resolved && $at <= $resolved ) {
			return false;
		}
		return null === $last_inbound || $last_inbound->getTimestamp() - $at->getTimestamp() <= $window;
	}

	/**
	 * Une las líneas sin responder en un solo texto.
	 *
	 * Cada línea trae `id` (evento), `text`, `at` (hora en que la escribió) y `arrival` (orden de proceso). Una línea con el mismo
	 * `id` cuenta una vez. La baja, aislada o repartida entre líneas, interrumpe el turno: lo que llegó hasta ella queda en `skipped`
	 * y no recibe respuesta. Lo que llegó después forma un turno nuevo.
	 *
	 * @param list<array{id:string,text:string,at:DateTimeImmutable,arrival:int}> $lines Líneas sin responder.
	 * @return array{text:string,ids:list<string>,skipped:list<string>,last:string,interrupted:bool,dropped:int,risky:bool}
	 */
	public static function fold( array $lines ): array {
		$unique = array();
		foreach ( $lines as $line ) {
			$unique[ $line['id'] ] ??= $line;
		}
		$policy = new AssistantPolicy();
		$cut    = -1;
		foreach ( $unique as $line ) {
			if ( null !== $policy->opt_out_scope( $line['text'] ) ) {
				$cut = max( $cut, $line['arrival'] );
			}
		}
		if ( $cut < 0 && null !== $policy->opt_out_scope( implode( "\n", array_map( static fn( array $line ): string => $line['text'], $unique ) ) ) ) {
			$cut = PHP_INT_MAX;
		}
		$skipped = array();
		$ordered = array();
		foreach ( $unique as $line ) {
			if ( $line['arrival'] <= $cut ) {
				$skipped[] = $line['id'];
			} else {
				$ordered[] = $line;
			}
		}
		usort(
			$ordered,
			static fn( array $a, array $b ): int => array( $a['at']->format( 'Y-m-d H:i:s.u' ), $a['arrival'], $a['id'] ) <=> array( $b['at']->format( 'Y-m-d H:i:s.u' ), $b['arrival'], $b['id'] )
		);
		$ids  = array_map( static fn( array $line ): string => $line['id'], $ordered );
		$last = '';
		$top  = -1;
		foreach ( $ordered as $line ) {
			if ( $line['arrival'] > $top ) {
				$top  = $line['arrival'];
				$last = $line['id'];
			}
		}
		// Si no cabe todo, entran las líneas más recientes: la propuesta sigue a la última.
		$kept  = array();
		$chars = 0;
		foreach ( array_reverse( $ordered ) as $line ) {
			$size = mb_strlen( $line['text'], 'UTF-8' ) + 1;
			if ( array() !== $kept && ( count( $kept ) >= self::MAX_LINES || $chars + $size > self::MAX_CHARS ) ) {
				break;
			}
			$kept[] = $line['text'];
			$chars += $size;
		}
		// El riesgo de salud se evalúa sobre todas las líneas cubiertas, también las que no caben en el texto del modelo.
		$risky = null !== AssistantPolicy::health_risk( implode( "\n", array_map( static fn( array $line ): string => $line['text'], $ordered ) ) );
		foreach ( $ordered as $line ) {
			$risky = $risky || null !== AssistantPolicy::health_risk( $line['text'] );
		}
		return array(
			'risky'       => $risky,
			'text'        => implode( "\n", array_reverse( $kept ) ),
			'ids'         => $ids,
			'skipped'     => $skipped,
			'last'        => $last,
			'interrupted' => array() === $ids && array() !== $skipped,
			'dropped'     => count( $ordered ) - count( $kept ),
		);
	}
}
