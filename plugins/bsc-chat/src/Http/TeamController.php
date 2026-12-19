<?php
/**
 * Adaptador REST del equipo, los horarios y los ajustes del reparto.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Inbox\AutoAssign;
use Closure;

/** Conecta AutoAssign al ámbito autorizado por el montaje. */
final readonly class TeamController {
	/**
	 * Fija el ámbito antes de registrar las rutas.
	 *
	 * @param AutoAssign $assign Equipo y reparto.
	 * @param Closure    $actor Persona autenticada con sus capacidades: (int) => Actor.
	 * @param int        $account Cuenta autorizada.
	 * @param int        $team Equipo autorizado.
	 * @param string     $channel Canal que acota la autorización.
	 */
	public function __construct( private AutoAssign $assign, private Closure $actor, private int $account, private int $team, private string $channel ) {}

	/**
	 * Registra las tres rutas del equipo.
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
		$routes->bind( 'Team_roster', $scope, fn( int $user ): array => $this->assign->roster( $this->person( $user ) ), $identity, $identity );
		$routes->bind(
			'Team_shift',
			$scope,
			fn( int $user, array $params, array $body ): array => $this->assign->save_shift( $this->person( $user ), $body['user_id'], $body['timezone'], $body['windows'], $body['available'] ),
			$identity,
			$identity
		);
		$routes->bind(
			'Team_settings',
			$scope,
			fn( int $user, array $params, array $body ): array => $this->assign->save_settings( $this->person( $user ), $body['auto_assign'], $body['max_wait_seconds'] ),
			$identity,
			$identity
		);
	}

	/**
	 * Persona autenticada con las capacidades que tiene hoy.
	 *
	 * @param int $user Usuario.
	 */
	private function person( int $user ): Actor {
		$actor = ( $this->actor )( $user );
		return $actor instanceof Actor ? $actor : throw new Errors( 'unavailable' );
	}
}
