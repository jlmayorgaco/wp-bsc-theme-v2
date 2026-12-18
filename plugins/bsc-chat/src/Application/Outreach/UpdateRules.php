<?php
/**
 * Actualización de reglas de agenda.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\FollowupStore;

/** Actualiza con control optimista de versión. */
final readonly class UpdateRules {
	/**
	 * Recibe el almacén de reglas.
	 *
	 * @param FollowupStore $store Agenda.
	 */
	public function __construct( private FollowupStore $store ) {}

	/**
	 * Guarda la siguiente versión bajo bloqueo.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito autorizado.
	 * @param array<string,mixed>                        $rules Reglas solicitadas.
	 * @return array<string,mixed> Reglas guardadas.
	 * @throws OperationRejected Si las reglas o versión son inválidas.
	 */
	public function handle( array $scope, array $rules ): array {
		if ( array_diff( array_keys( $rules ), array( 'version', 'cart_enabled', 'delay_minutes', 'max_per_cart', 'template_name' ) )
			|| ! is_int( $rules['version'] ?? null ) || $rules['version'] < 1
			|| ! is_bool( $rules['cart_enabled'] ?? null ) || ! is_int( $rules['delay_minutes'] ?? null )
			|| $rules['delay_minutes'] < 15 || $rules['delay_minutes'] > 10080 || 1 !== ( $rules['max_per_cart'] ?? null )
			|| ( isset( $rules['template_name'] ) && ( ! is_string( $rules['template_name'] ) || '' === $rules['template_name'] || strlen( $rules['template_name'] ) > 128 ) ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		return $this->store->transaction(
			function () use ( $scope, $rules ): array {
				$current = $this->store->rules( $scope );
				if ( ( $current['version'] ?? null ) !== $rules['version'] ) {
					throw new OperationRejected( 'conflict' );
				}
				++$rules['version'];
				$this->store->save_rules( $scope, $rules );
				return $rules;
			}
		);
	}
}
