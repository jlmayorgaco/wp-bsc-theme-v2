<?php
/**
 * Identity command adapter.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Sales\VerifyCustomer;
use Closure;

/** Bind the guarded verification request. */
final readonly class IdentityController {
	/**
	 * Resuelve el ámbito con datos del servidor.
	 *
	 * @param VerifyCustomer $verify Verification service.
	 * @param Closure        $scope Resolve current thread scope from server data.
	 */
	public function __construct( private VerifyCustomer $verify, private Closure $scope ) {}

	/**
	 * Bind the request to the guarded router.
	 *
	 * @param Routes $routes REST router.
	 */
	public function bind( Routes $routes ): void {
		$routes->bind(
			'Identity_request',
			$this->scope,
			fn ( int $actor, array $params, array $body ): array => $this->verify->request( $params['thread_id'], $body['version'] ),
			static fn ( array $result ): array => array(
				'id'    => $result['id'],
				'state' => $result['state'],
			),
			static fn ( array $query ): array => $query
		);
	}
}
