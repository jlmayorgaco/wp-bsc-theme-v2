<?php
/**
 * Adaptador REST del campo de pruebas con explicación (ADM06, OPS04).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\OperationRejected;
use Closure;

/**
 * Tres operaciones fijas. El turno solo corre con la simulación encendida; sin ella responde 409 y no ejecuta nada.
 *
 * El ámbito, el permiso (`bsc_chat_configure`) y la repetición por `Idempotency-Key` los resuelve `Routes`.
 */
final readonly class PlaygroundController {
	/**
	 * Fija el ámbito y las tres funciones antes de registrar las rutas.
	 *
	 * @param Closure $state Estado: () => array.
	 * @param Closure $turn Turno: (array $body) => array.
	 * @param Closure $save Guarda un caso: (int $actor, array $body) => array.
	 * @param Closure $simulate Si la simulación está activa: () => bool.
	 * @param int     $account Cuenta autorizada.
	 * @param int     $team Equipo autorizado.
	 * @param string  $channel Canal que acota la autorización.
	 */
	public function __construct( private Closure $state, private Closure $turn, private Closure $save, private Closure $simulate, private int $account, private int $team, private string $channel ) {}

	/**
	 * Registra las tres rutas.
	 *
	 * @param Routes $routes Registro de rutas.
	 * @throws Errors Si una operación no puede conectarse.
	 */
	public function bind( Routes $routes ): void {
		$scope    = fn(): array => array(
			'account'  => $this->account,
			'team'     => $this->team,
			'channel'  => $this->channel,
			'assignee' => null,
		);
		$identity = static fn( array $data ): array => $data;
		$routes->bind( 'Playground_state', $scope, fn(): array => ( $this->state )(), $identity, $identity );
		$routes->bind(
			'Playground_turn',
			$scope,
			function ( int $user, array $params, array $body ): array {
				if ( true !== ( $this->simulate )() ) {
					throw new Errors( 'conflict' );
				}
				return ( $this->turn )( $body );
			},
			$identity,
			$identity
		);
		$routes->bind(
			'Playground_save',
			$scope,
			function ( int $user, array $params, array $body ): array {
				try {
					return ( $this->save )( $user, $body );
				} catch ( \InvalidArgumentException ) {
					throw new OperationRejected( 'invalid_request' );
				}
			},
			$identity,
			$identity
		);
	}
}
