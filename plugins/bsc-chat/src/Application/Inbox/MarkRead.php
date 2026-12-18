<?php
/**
 * Marca de lectura individual.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Inbox;

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Domain\Inbox\Conversation;
use Closure;
use DomainException;
use InvalidArgumentException;

/** Avanza la lectura sin alterar la propiedad del hilo. */
final class MarkRead {
	/**
	 * Recibe el proyector de bandeja y las funciones de lectura y escritura monotónica.
	 *
	 * @param InboxQueries $queries Proyecciones de bandeja.
	 * @param Closure      $get Lee Conversation por equipo e hilo.
	 * @param Closure      $save Guarda el máximo de secuencia por equipo, hilo y actor de forma atómica.
	 */
	public function __construct( private InboxQueries $queries, private Closure $get, private Closure $save ) {}

	/**
	 * Registra hasta qué posición leyó la asesora.
	 *
	 * @param Actor  $actor Actor autorizado.
	 * @param string $id ID del hilo.
	 * @param int    $sequence Última posición observada.
	 * @return array<string,mixed> Hilo actualizado.
	 * @throws DomainException Si el actor o el hilo no están autorizados.
	 * @throws InvalidArgumentException Si la posición no existe.
	 */
	public function handle( Actor $actor, string $id, int $sequence ): array {
		if ( ! in_array( 'bsc_chat_read', $actor->capabilities, true ) ) {
			throw new DomainException( 'forbidden' );
		}
		$thread = ( $this->get )( $actor->team_id, $id );
		if ( ! $thread instanceof Conversation || $thread->team_id !== $actor->team_id || $thread->id !== $id ) {
			throw new DomainException( 'thread_not_found' );
		}
		if ( $sequence < 1 || $sequence > $thread->sequence_no ) {
			throw new InvalidArgumentException( 'invalid_sequence' );
		}
		( $this->save )( $actor->team_id, $id, $actor->id, $sequence );
		return $this->queries->get( $actor, $id );
	}
}
