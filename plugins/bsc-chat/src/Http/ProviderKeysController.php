<?php
/**
 * Adaptador REST de las claves de proveedores.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Operations\ProviderKeys;

/**
 * Conecta las cuatro operaciones al ámbito de configuración del módulo.
 *
 * Cada una exige `bsc_chat_configure` (lo comprueba el registro de rutas con la política del equipo) y también
 * `manage_options`: las claves del servidor son cosa de quien administra el sitio. El cuerpo con el valor entra al caso de
 * uso y no sale: la respuesta es siempre el estado sin valores.
 */
final readonly class ProviderKeysController {
	/**
	 * Fija el ámbito autorizado antes de registrar las rutas.
	 *
	 * @param ProviderKeys $keys    Caso de uso.
	 * @param int          $account Cuenta autorizada.
	 * @param int          $team    Equipo autorizado.
	 * @param string       $channel Canal con el que se comprueba la pertenencia.
	 */
	public function __construct( private ProviderKeys $keys, private int $account, private int $team, private string $channel ) {}

	/**
	 * Registra las rutas con su ámbito y permisos.
	 *
	 * @param Routes $routes Registro de rutas.
	 * @throws Errors Si la operación no puede conectarse.
	 */
	public function bind( Routes $routes ): void {
		$scope    = function ( int $actor ): array {
			// En multisitio las claves son de la red: solo quien la administra.
			$network = ! function_exists( 'is_multisite' ) || ! is_multisite() || ( function_exists( 'is_super_admin' ) && is_super_admin( $actor ) );
			if ( ! function_exists( 'user_can' ) || ! user_can( $actor, 'manage_options' ) || ! $network ) {
				throw new Errors( 'forbidden' );
			}
			return array(
				'account'  => $this->account,
				'team'     => $this->team,
				'channel'  => $this->channel,
				'assignee' => null,
			);
		};
		$identity = static fn( array $data ): array => $data;
		$routes->bind( 'Providers_status', $scope, fn(): array => $this->keys->status(), $identity, $identity );
		$routes->bind(
			'Providers_save',
			$scope,
			fn( int $actor, array $params, array $body ): array => $this->keys->save( $actor, (string) ( $params['provider'] ?? '' ), (string) $body['value'] ),
			$identity,
			$identity
		);
		$routes->bind(
			'Providers_delete',
			$scope,
			function ( int $actor, array $params, array $body ): array {
				if ( true !== $body['confirm'] ) {
					throw new Errors( 'invalid_request' );
				}
				return $this->keys->delete( $actor, (string) ( $params['provider'] ?? '' ) );
			},
			$identity,
			$identity
		);
		$routes->bind(
			'Providers_generate',
			$scope,
			function ( int $actor, array $params, array $body ): array {
				if ( true !== $body['confirm'] ) {
					throw new Errors( 'invalid_request' );
				}
				return $this->keys->generate_encryption( $actor );
			},
			$identity,
			$identity
		);
	}
}
