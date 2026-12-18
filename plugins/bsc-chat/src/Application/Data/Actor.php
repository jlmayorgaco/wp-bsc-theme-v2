<?php
/**
 * Actor autorizado por el adaptador de entrada.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Data;

use InvalidArgumentException;

/** Identidad interna con permisos ya comprobados por el adaptador. */
final readonly class Actor {
	/**
	 * Construye un actor para un solo equipo.
	 *
	 * @param int      $id           ID de usuario.
	 * @param int      $team_id      ID del equipo autorizado.
	 * @param string[] $capabilities Capacidades verificadas para este equipo.
	 * @throws InvalidArgumentException Si el ámbito o las capacidades son inválidos.
	 */
	public function __construct(
		public int $id,
		public int $team_id,
		public array $capabilities
	) {
		if ( $id < 1 || $team_id < 1 || ! array_is_list( $capabilities ) ) {
			throw new InvalidArgumentException( 'invalid_actor' );
		}
		foreach ( $capabilities as $capability ) {
			if ( ! is_string( $capability ) || '' === trim( $capability ) ) {
				throw new InvalidArgumentException( 'invalid_capability' );
			}
		}
	}
}
