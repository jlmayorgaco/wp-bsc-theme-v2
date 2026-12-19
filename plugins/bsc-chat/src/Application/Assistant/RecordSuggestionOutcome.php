<?php
/**
 * Registro del desenlace de una sugerencia del asistente.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\AutonomyStore;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\UnitOfWork;

/** Anota si la asesora aceptó, editó o descartó, y revisa si la intención debe bajar. */
final class RecordSuggestionOutcome {
	public const ACCEPTED  = 'accepted';
	public const EDITED    = 'edited';
	public const DISCARDED = 'discarded';

	/**
	 * Recibe los puertos de esta operación.
	 *
	 * @param AutonomyStore  $store Desenlaces.
	 * @param AutonomyPolicy $policy Política que baja el nivel.
	 * @param UnitOfWork     $work Transacción compartida con el aviso al equipo.
	 * @param Clock          $clock Reloj.
	 */
	public function __construct(
		private readonly AutonomyStore $store,
		private readonly AutonomyPolicy $policy,
		private readonly UnitOfWork $work,
		private readonly Clock $clock
	) {}

	/**
	 * Registra el primer desenlace de una sugerencia.
	 *
	 * @param string $suggestion_id Identificador de AutonomyPolicy::suggestion_id().
	 * @param string $outcome accepted, edited o discarded.
	 * @return string recorded, duplicate o demoted.
	 * @throws OperationRejected Si el desenlace o la sugerencia no son válidos.
	 */
	public function record( string $suggestion_id, string $outcome ): string {
		if ( ! in_array( $outcome, array( self::ACCEPTED, self::EDITED, self::DISCARDED ), true ) ) {
			throw new OperationRejected( 'invalid_outcome' );
		}
		if ( 1 !== preg_match( '/^[0-9a-f]{64}$/D', $suggestion_id ) ) {
			throw new OperationRejected( 'unknown_suggestion' );
		}
		return $this->work->run_or_join(
			function () use ( $suggestion_id, $outcome ): string {
				$found = $this->store->decide( $suggestion_id, $outcome, $this->clock->now() );
				if ( null === $found ) {
					throw new OperationRejected( 'unknown_suggestion' );
				}
				if ( ! $found['applied'] ) {
					return 'duplicate';
				}
				return null === $this->policy->review( $found['intent'], $found['channel'] ) ? 'recorded' : 'demoted';
			}
		);
	}
}
