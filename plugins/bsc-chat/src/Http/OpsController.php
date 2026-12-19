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
	 * @param array         $channels Canales que se pueden pausar. Vacío es solo el canal vinculado.
	 * @phpstan-param list<string> $channels
	 */
	public function __construct(
		private HealthQueries $health,
		private PauseChannel $pause,
		private int $account,
		private int $team,
		private string $channel,
		private string $mode,
		private array $channels = array()
	) {
		HealthQueries::validate( $account, $team, $channel );
		foreach ( $channels as $item ) {
			HealthQueries::validate( $account, $team, $item );
		}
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
		$allowed = array() === $this->channels ? array( $this->channel ) : $this->channels;
		$routes->bind(
			'Ops_pause',
			function ( int $actor, array $params, array $body ) use ( $scope, $allowed ): array {
				// Cada canal autorizado se pausa por separado y el permiso se comprueba sobre el canal pedido.
				if ( ! in_array( $body['channel'], $allowed, true ) ) {
					throw new Errors( 'forbidden' );
				}
				return array( 'channel' => $body['channel'] ) + $scope();
			},
			fn( int $actor, array $params, array $body ): array => $this->pause->handle( $this->account, $this->team, $body['channel'], $actor, $body['version'], $body['paused'] ),
			$identity,
			$query
		);
	}
}
