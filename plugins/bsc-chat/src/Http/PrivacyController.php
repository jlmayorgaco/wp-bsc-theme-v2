<?php
/**
 * Adaptador REST de privacidad.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Outreach\WithdrawConsent;
use BSC\Chat\Domain\Outreach\Consent;
use BSC\Chat\Ports\ConsentStore;
use Closure;

/** Conecta rutas con un resolutor de ámbito confiable. */
final class PrivacyController {
	/**
	 * Resolutor interno de conversación y permisos.
	 *
	 * @var Closure
	 */
	private readonly Closure $resolve;

	/**
	 * El resolutor recibe actor e hilo y devuelve el ámbito persistido, junto a account_id y assignee.
	 *
	 * @param ConsentStore    $store Historial.
	 * @param WithdrawConsent $withdraw Caso de baja.
	 * @param callable        $resolve Resolutor autorizado.
	 */
	public function __construct( private readonly ConsentStore $store, private readonly WithdrawConsent $withdraw, callable $resolve ) {
		$this->resolve = Closure::fromCallable( $resolve );
	}

	/**
	 * Registra ambas operaciones mediante la frontera común.
	 *
	 * @param Routes $routes Registro REST.
	 */
	public function bind( Routes $routes ): void {
		foreach ( array( 'Privacy_list', 'Privacy_withdraw' ) as $operation ) {
			$routes->bind(
				$operation,
				function ( int $actor, array $params ): array {
					$scope = ( $this->resolve )( $actor, $params['thread_id'] );
					return array(
						'account'  => $scope['account_id'],
						'team'     => $scope['team'],
						'channel'  => $scope['channel'],
						'assignee' => $scope['assignee'],
					);
				},
				function ( int $actor, array $params, array $body ) use ( $operation ): array|Consent {
					$scope = ( $this->resolve )( $actor, $params['thread_id'] );
					if ( $scope['thread_id'] !== $params['thread_id'] ) {
						throw new Errors( 'forbidden' );
					}
					if ( 'Privacy_list' === $operation ) {
						return $this->store->transaction( fn(): array => $this->store->list( $scope ) );
					}
					return $this->withdraw->handle( $scope, $body['purpose'], $body['version'] );
				},
				static function ( array|Consent $result ): array {
					if ( $result instanceof Consent ) {
						return $result->public_data();
					}
					return array( 'items' => array_map( static fn( Consent $item ): array => $item->public_data(), $result ) );
				},
				static fn( array $query ): array => $query
			);
		}
	}
}
