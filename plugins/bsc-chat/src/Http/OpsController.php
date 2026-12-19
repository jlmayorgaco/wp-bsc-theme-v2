<?php
/**
 * Adaptador REST de operaciones.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Operations\HealthQueries;
use BSC\Chat\Application\Operations\PauseChannel;

/** Conecta consultas y pausa al ámbito autorizado por el montaje. */
final readonly class OpsController {
	/**
	 * Fija el ámbito autorizado de las operaciones antes de registrar las rutas.
	 *
	 * @param HealthQueries $health Consultas operativas.
	 * @param PauseChannel  $pause Control de salidas.
	 * @param int           $account Cuenta autorizada.
	 * @param int           $team Equipo autorizado.
	 * @param string        $channel Canal vinculado.
	 * @param string        $mode Modo de atención.
	 */
	public function __construct(
		private HealthQueries $health,
		private PauseChannel $pause,
		private int $account,
		private int $team,
		private string $channel,
		private string $mode
	) {
		HealthQueries::validate( $account, $team, $channel );
	}

	/**
	 * Registra las rutas con su ámbito y permisos.
	 *
	 * @param Routes $routes Registro de rutas.
	 * @throws Errors Si la operación no puede completarse en el ámbito indicado.
	 */
	public function bind( Routes $routes ): void {
		$scope    = fn(): array => array(
			'account'  => $this->account,
			'team'     => $this->team,
			'channel'  => $this->channel,
			'assignee' => null,
		);
		$identity = static fn( array $data ): array => $data;
		$query    = static fn( array $data ): array => $data;
		$routes->bind( 'Ops_status', $scope, fn(): array => $this->health->status( $this->account, $this->team, $this->channel, $this->mode ), $identity, $query );
		$routes->bind(
			'Ops_pause',
			function ( int $actor, array $params, array $body ) use ( $scope ): array {
				if ( $body['channel'] !== $this->channel ) {
					throw new Errors( 'forbidden' );
				}
				return $scope();
			},
			fn( int $actor, array $params, array $body ): array => $this->pause->handle( $this->account, $this->team, $this->channel, $actor, $body['version'], $body['paused'] ),
			$identity,
			$query
		);
	}
}
