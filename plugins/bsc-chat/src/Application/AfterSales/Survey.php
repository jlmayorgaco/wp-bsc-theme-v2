<?php
/**
 * Encuesta breve de satisfacción al cerrar una conversación.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\AfterSales;

use BSC\Chat\Application\Analytics\ScriptExperiment;
use BSC\Chat\Application\Inbox\WindowStatus;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Rating;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Ports\UnitOfWork;
use Closure;
use DomainException;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * Amplía la calificación de CX08 (`RequestRating`) con las reglas de BI16. No escribe a nadie por sí misma: decide, reserva y
 * deja el envío al cierre `enqueue`, que lo registra en la misma transacción que la reserva.
 *
 * Reglas:
 * - Apagada por defecto: el cierre `enabled` se lee en cada llamada y, si no devuelve true, no se lee ni se escribe nada.
 * - Solo tras una conversación cerrada (`Resolved`). Si se reabrió y sigue abierta, no se pregunta.
 * - Nunca mientras una asesora atiende a la persona, en este hilo o en otro (`human_active`).
 * - Ni con reclamo abierto, baja, permiso del canal retirado o ventana cerrada: el canal debe admitir texto libre en este momento.
 *   Una encuesta no justifica una plantilla pagada ni abrir una ventana.
 * - Una sola vez por conversación: la reserva usa el identificador del hilo, que se conserva al reabrir. Cerrar de nuevo no repite.
 * - El texto es la pregunta aprobada de `rating.md`: una sola pregunta, sin incentivos.
 * - Solo cuenta la primera respuesta, y solo si se preguntó.
 * - `summary()` agrega sin datos personales: por canal o versión, con muestra mínima y celdas pequeñas suprimidas.
 *
 * Cierres:
 * - `enabled(): bool` interruptor del módulo.
 * - `facts( Conversation $t ): array{channel:string,account:string,sender:string,last_inbound:?DateTimeImmutable,permission:bool,opted_out:bool,open_complaint:bool,human_active:bool}`.
 * - `reserve( Conversation $t, DateTimeImmutable $at ): bool` reserva condicional; false si el hilo ya tuvo encuesta.
 * - `enqueue( Conversation $t, string $text ): void` registra el mensaje y su trabajo de envío.
 * - `record( Conversation $t, Rating $r, DateTimeImmutable $at ): string` `recorded`, `duplicate` o `not_asked`.
 */
final class Survey {
	public const ASKED = 'asked';

	/** Respuestas mínimas para mostrar un grupo. */
	public const MIN_SAMPLE = 20;
	/** Conteo mínimo de una celda de distribución visible. */
	public const MIN_CELL = 5;

	private const LABEL = '/^[a-z0-9_.-]{1,32}$/D';

	/**
	 * Reúne puertos y cierres.
	 *
	 * @param UnitOfWork   $work Transacción compartida.
	 * @param WindowStatus $window Ventana del canal.
	 * @param Clock        $clock Reloj UTC.
	 * @param Closure      $enabled Interruptor.
	 * @param Closure      $facts Hechos del hilo.
	 * @param Closure      $reserve Reserva de la única encuesta del hilo.
	 * @param Closure      $enqueue Registro del envío.
	 * @param Closure      $record Registro de la primera respuesta.
	 */
	public function __construct(
		private readonly UnitOfWork $work,
		private readonly WindowStatus $window,
		private readonly Clock $clock,
		private readonly Closure $enabled,
		private readonly Closure $facts,
		private readonly Closure $reserve,
		private readonly Closure $enqueue,
		private readonly Closure $record
	) {}

	/**
	 * Pregunta aprobada. Exige una sola pregunta y ningún ofrecimiento a cambio.
	 *
	 * @param ReplyComposer $copy Textos aprobados.
	 * @throws DomainException Si el texto no cumple.
	 */
	public static function question( ReplyComposer $copy ): string {
		$text = trim( $copy->render( 'rating' ) );
		if ( '' === $text || 1 !== substr_count( $text, '?' ) || mb_strlen( $text, 'UTF-8' ) > 300 || 1 === preg_match( '/descuento|cup[oó]n|regalo|premio|puntos|gratis/iu', $text ) ) {
			throw new DomainException( 'invalid_survey_text' );
		}
		return $text;
	}

	/**
	 * Decide y, si procede, reserva y registra la encuesta del hilo.
	 *
	 * @param Conversation  $thread Hilo leído por el servidor.
	 * @param ReplyComposer $copy Textos aprobados.
	 * @return string `asked` o el motivo por el que no se pregunta.
	 */
	public function ask( Conversation $thread, ReplyComposer $copy ): string {
		if ( true !== ( $this->enabled )() ) {
			return 'off';
		}
		return $this->work->run_or_join(
			function () use ( $thread, $copy ): string {
				$reason = $this->blocked( $thread );
				if ( null !== $reason ) {
					return $reason;
				}
				$text = self::question( $copy );
				if ( true !== ( $this->reserve )( $thread, $this->clock->now() ) ) {
					return 'already_asked';
				}
				// Si el registro falla, la transacción revierte también la reserva.
				( $this->enqueue )( $thread, $text );
				return self::ASKED;
			}
		);
	}

	/**
	 * Motivo por el que no se pregunta ahora, o null.
	 *
	 * @param Conversation $thread Hilo.
	 * @throws UnexpectedValueException Si el adaptador devuelve hechos incompletos.
	 */
	public function blocked( Conversation $thread ): ?string {
		if ( ConversationState::Resolved !== $thread->state ) {
			return 'not_closed';
		}
		$f = ( $this->facts )( $thread );
		foreach ( array( 'permission', 'opted_out', 'open_complaint', 'human_active' ) as $key ) {
			if ( ! is_array( $f ) || ! is_bool( $f[ $key ] ?? null ) ) {
				throw new UnexpectedValueException( 'invalid_survey_facts' );
			}
		}
		return match ( true ) {
			$f['human_active']   => 'human_attending',
			$f['open_complaint'] => 'open_complaint',
			$f['opted_out']      => 'opted_out',
			! $f['permission']   => 'no_permission',
			'text' !== $this->window->for_thread( (string) $f['channel'], (string) $f['account'], (string) $f['sender'], $f['last_inbound'] ?? null, null, false )['can_send'] => 'outside_window',
			default              => null,
		};
	}

	/**
	 * Registra la respuesta de un toque. Solo la primera y solo si se preguntó.
	 *
	 * @param Conversation $thread Hilo.
	 * @param string       $payload Carga del botón (`rating:1` a `rating:5`).
	 * @return string `recorded`, `duplicate`, `not_asked` u `off`.
	 * @throws InvalidArgumentException Si la carga no es válida.
	 * @throws UnexpectedValueException Si el adaptador responde fuera de la lista.
	 */
	public function answer( Conversation $thread, string $payload ): string {
		$rating = Rating::from_payload( $payload );
		if ( true !== ( $this->enabled )() ) {
			return 'off';
		}
		$result = $this->work->run_or_join( fn(): mixed => ( $this->record )( $thread, $rating, $this->clock->now() ) );
		if ( ! in_array( $result, array( 'recorded', 'duplicate', 'not_asked' ), true ) ) {
			throw new UnexpectedValueException( 'invalid_survey_result' );
		}
		return $result;
	}

	/**
	 * Resumen agregado sin datos personales. Cada fila es una respuesta: puntaje y una etiqueta de grupo (canal o versión).
	 *
	 * @param iterable<array{score:int,group:string}> $rows Respuestas.
	 * @param int                                     $min_sample Respuestas mínimas por grupo.
	 * @return array{groups:list<array<string,mixed>>,rejected:int,min_sample:int}
	 * @throws InvalidArgumentException Si la muestra mínima no protege.
	 */
	public static function summary( iterable $rows, int $min_sample = self::MIN_SAMPLE ): array {
		if ( $min_sample < self::MIN_CELL ) {
			throw new InvalidArgumentException( 'invalid_min_sample' );
		}
		$by       = array();
		$rejected = 0;
		foreach ( $rows as $row ) {
			$score = $row['score'] ?? null;
			$group = $row['group'] ?? null;
			if ( ! is_int( $score ) || $score < Rating::MIN || $score > Rating::MAX || ! is_string( $group ) || 1 !== preg_match( self::LABEL, $group ) ) {
				++$rejected;
				continue;
			}
			$by[ $group ][ $score ] = ( $by[ $group ][ $score ] ?? 0 ) + 1;
		}
		ksort( $by, SORT_STRING );
		$groups = array();
		foreach ( $by as $group => $counts ) {
			$n = array_sum( $counts );
			if ( $n < $min_sample ) {
				$groups[] = array(
					'group'  => (string) $group,
					'n'      => null,
					'status' => 'insufficient_sample',
				);
				continue;
			}
			$good  = ( $counts[4] ?? 0 ) + ( $counts[5] ?? 0 );
			$sum   = 0;
			$dist  = array();
			$small = false;
			foreach ( range( Rating::MIN, Rating::MAX ) as $s ) {
				$c          = $counts[ $s ] ?? 0;
				$sum       += $s * $c;
				$dist[ $s ] = $c;
				$small      = $small || ( $c > 0 && $c < self::MIN_CELL );
			}
			// Una celda pequeña se deduce de las demás y del total: se oculta la distribución entera.
			// Igual con la satisfacción: si de un lado quedan pocas personas, la proporción las señala.
			$odd      = ( $good > 0 && $good < self::MIN_CELL ) || ( $n - $good > 0 && $n - $good < self::MIN_CELL );
			$groups[] = array(
				'group'        => (string) $group,
				'n'            => $n,
				'status'       => 'ok',
				'mean_milli'   => (int) round( 1000 * $sum / $n ),
				'csat_milli'   => $odd ? null : (int) round( 1000 * $good / $n ),
				'csat_ci'      => $odd ? null : ScriptExperiment::wilson( $good, $n ),
				'distribution' => $small ? null : $dist,
			);
		}
		return array(
			'groups'     => $groups,
			'rejected'   => $rejected,
			'min_sample' => $min_sample,
		);
	}
}
