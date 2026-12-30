<?php
/**
 * Referencia de cambio visible dentro de un equipo.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Data;

use DateTimeImmutable;
use InvalidArgumentException;

/** Hecho interno previo a la asignación del cursor público por el repositorio. */
final readonly class Change {
	/**
	 * Registra el cambio sin copiar contenido de mensajes.
	 *
	 * @param int               $team_id     Ámbito de visibilidad.
	 * @param string            $entity      Tipo de entidad modificada.
	 * @param int               $version     Versión del recurso al confirmar.
	 * @param DateTimeImmutable $recorded_at Instante de registro.
	 * @param string|null       $thread_id   Conversación afectada, si procede.
	 * @param string|null       $ref_id      Identificador de la entidad.
	 * @param int|null          $actor_id    Usuario que confirmó el cambio.
	 * @param string|null       $reason      Código interno del motivo.
	 * @throws InvalidArgumentException Si el cambio carece de ámbito o versión válida.
	 */
	public function __construct(
		public int $team_id,
		public string $entity,
		public int $version,
		public DateTimeImmutable $recorded_at,
		public ?string $thread_id = null,
		public ?string $ref_id = null,
		public ?int $actor_id = null,
		public ?string $reason = null
	) {
		if ( $team_id < 1 || '' === trim( $entity ) || $version < 1
			|| ( null !== $actor_id && $actor_id < 1 )
			|| ( null !== $thread_id && '' === trim( $thread_id ) )
			|| ( null !== $ref_id && '' === trim( $ref_id ) ) ) {
			throw new InvalidArgumentException( 'invalid_change_scope' );
		}
	}
}
