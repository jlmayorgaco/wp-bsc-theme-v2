<?php
/**
 * Adaptador REST de agenda.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Outreach\CancelFollowup;
use BSC\Chat\Application\Outreach\OutreachQueries;
use BSC\Chat\Application\Outreach\UpdateRules;
use InvalidArgumentException;

/** El ámbito se configura en el servidor y se autoriza en Routes. */
final readonly class FollowupsController {
	/**
	 * Fija el ámbito autorizado de las cuatro operaciones.
	 *
	 * @param OutreachQueries $queries Consultas.
	 * @param CancelFollowup  $cancel Cancelación.
	 * @param UpdateRules     $update Reglas.
	 * @param int             $account Cuenta.
	 * @param int             $team Equipo.
	 * @param string          $channel Canal.
	 * @throws InvalidArgumentException Si el ámbito es inválido.
	 */
	public function __construct(
		private OutreachQueries $queries,
		private CancelFollowup $cancel,
		private UpdateRules $update,
		private int $account,
		private int $team,
		private string $channel
	) {
		if ( $account < 1 || $team < 1 || ! in_array( $channel, array( 'whatsapp', 'instagram' ), true ) ) {
			throw new InvalidArgumentException( 'invalid_followup_scope' );
		}
	}

	/**
	 * Registra las operaciones disponibles.
	 *
	 * @param Routes $routes Registro REST.
	 */
	public function bind( Routes $routes ): void {
		$scope     = array(
			'account' => $this->account,
			'team'    => $this->team,
			'channel' => $this->channel,
		);
		$authorize = static fn(): array => $scope + array( 'assignee' => null );
		$identity  = static fn( array $result ): array => $result;
		$query     = static fn( array $input ): array => $input;
		$routes->bind(
			'Followups_list',
			$authorize,
			fn( int $actor, array $params, array $body, array $input ): array => $this->queries->jobs( $scope, $input ),
			$identity,
			$query
		);
		$routes->bind(
			'Followups_cancel',
			$authorize,
			fn( int $actor, array $params, array $body ): array => $this->cancel->handle( $scope, $params['job_id'], $body['version'] ),
			OutreachQueries::public_job( ... ),
			$query
		);
		$routes->bind(
			'Followups_rules',
			$authorize,
			fn(): array => $this->queries->rules( $scope ),
			$identity,
			$query
		);
		$routes->bind(
			'Followups_update',
			$authorize,
			fn( int $actor, array $params, array $body ): array => $this->update->handle( $scope, $body ),
			$identity,
			$query
		);
	}
}
