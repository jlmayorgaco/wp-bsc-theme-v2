<?php
/**
 * Adaptador REST de las acciones internas extensibles (OPS06).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Extensions\ExtensionActions;
use BSC\Chat\Application\OperationRejected;
use Closure;

/**
 * Conecta tres operaciones fijas al registro cerrado de acciones.
 *
 * El marcador `{action}` de la ruta solo se compara con la lista cerrada del registro: no elige clases. La capacidad
 * de cada acción se comprueba dentro del caso de uso con las capacidades del actor, además de la capacidad base del
 * descriptor, de modo que una ruta directa sin esa capacidad recibe 403.
 */
final readonly class ExtensionsController {
	/**
	 * Fija el ámbito antes de registrar las rutas.
	 *
	 * @param ExtensionActions $actions Registro cerrado de acciones.
	 * @param Closure          $actor Persona autenticada con sus capacidades: (int) => Actor.
	 * @param int              $account Cuenta autorizada.
	 * @param int              $team Equipo autorizado.
	 * @param string           $channel Canal que acota la autorización.
	 */
	public function __construct( private ExtensionActions $actions, private Closure $actor, private int $account, private int $team, private string $channel ) {}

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
		$routes->bind( 'Extensions_list', $scope, $this->list( ... ), $identity, $identity );
		$routes->bind( 'Extensions_preview', $scope, $this->preview( ... ), $identity, $identity );
		$routes->bind( 'Extensions_confirm', $scope, $this->confirm( ... ), $identity, $identity );
	}

	/**
	 * Acciones visibles para la persona, su modo y lo último hecho.
	 *
	 * @param int $user Persona autenticada.
	 * @return array<string,mixed>
	 * @throws OperationRejected Si la persona no tiene permisos.
	 */
	public function list( int $user ): array {
		return $this->actions->catalog( $this->person( $user ) );
	}

	/**
	 * Vista previa sin efectos.
	 *
	 * @param int                 $user Persona autenticada.
	 * @param array<string,mixed> $params Marcadores: `action`.
	 * @param array<string,mixed> $body Campos de la acción.
	 * @return array<string,mixed>
	 * @throws OperationRejected Con el motivo del rechazo.
	 */
	public function preview( int $user, array $params, array $body ): array {
		return $this->actions->preview( $this->person( $user ), (string) ( $params['action'] ?? '' ), $body );
	}

	/**
	 * Confirmación ligada a una vista previa.
	 *
	 * @param int                 $user Persona autenticada.
	 * @param array<string,mixed> $params Marcadores: `action`.
	 * @param array<string,mixed> $body Campos de la acción más `version`, `token` y `key`.
	 * @return array<string,mixed>
	 * @throws OperationRejected Con el motivo del rechazo.
	 * @throws Errors Si la vista previa ya se usó (409).
	 */
	public function confirm( int $user, array $params, array $body ): array {
		$version = $body['version'] ?? null;
		$token   = $body['token'] ?? null;
		$request = $body['key'] ?? null;
		if ( ! is_int( $version ) || ! is_string( $token ) || ! is_string( $request ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		unset( $body['version'], $body['token'], $body['key'] );
		try {
			return $this->actions->confirm( $this->person( $user ), (string) ( $params['action'] ?? '' ), $body, $version, $token, $request );
		} catch ( OperationRejected $error ) {
			// Una vista previa ya gastada es un conflicto para el cliente (409): la pantalla pide otra.
			throw 'preview_used' === $error->reason ? new Errors( 'conflict' ) : $error;
		}
	}

	/**
	 * Persona autenticada con las capacidades que tiene hoy.
	 *
	 * @param int $user Usuario.
	 * @throws OperationRejected Si no se puede resolver.
	 */
	private function person( int $user ): Actor {
		$actor = ( $this->actor )( $user );
		return $actor instanceof Actor ? $actor : throw new OperationRejected( 'forbidden' );
	}
}
