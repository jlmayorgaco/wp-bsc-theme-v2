<?php
/** Entrada explícita e independiente de los ocho endpoints de simulación sin red. */
declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Simulation\PracticeSession;
use BSC\Chat\Infrastructure\Simulation\MetaSandbox;
use Closure;

final readonly class PracticeAdviceController implements RouteHandler {
	public function __construct(
		private SimulationController $simulation,
		private Closure $enabled,
		private Closure $advisor,
		private ?Closure $canReadCatalog = null,
		private ?Closure $store = null
	) {}

	public function scope( int $actor, array $params, array $body ): array {
		return $this->simulation->scope( $actor, $params, $body );
	}

	public function turn( int $actor, array $params, array $body, array $query ): array {
		$catalog = 'bsc' === ( $body['catalog'] ?? '' );
		$paid = true === ( $body['allow_deepseek'] ?? false );
		if ( $actor < 1 || ( ! $catalog && ! $paid ) || ( $paid && ! ( $this->enabled )( $actor ) )
			|| ( $catalog && ( ! $this->store || ! $this->canReadCatalog || ! ( $this->canReadCatalog )( $actor ) ) ) ) {
			throw new Errors( 'forbidden' );
		}
		if ( ! $catalog && ( isset( $body['role'] ) || isset( $body['action'] ) ) ) {
			throw new Errors( 'invalid_request' );
		}
		$role = $body['role'] ?? 'customer';
		$action = $body['action'] ?? 'message';
		if ( ( 'message' === $action ) !== isset( $body['text'] ) || ( $paid && ( 'message' !== $action || 'customer' !== $role ) ) ) {
			throw new Errors( 'invalid_request' );
		}
		$run = $this->simulation->open( (string) $params['run_id'], $actor );
		$command = array(
			'command'          => 'practice',
			'role'             => $role,
			'action'           => $action,
			'event_id'         => $body['event_id'],
			'expected_version' => $body['expected_version'],
			'channel'          => $body['channel'],
		);
		if ( isset( $body['text'] ) ) {
			$command['text'] = $body['text'];
		}
		if ( isset( $body['quote_cop'] ) ) {
			if ( ! $catalog || 'special_reply' !== $action || 'agent' !== $role ) {
				throw new Errors( 'invalid_request' );
			}
			$command['quote_cop'] = $body['quote_cop'];
		}
		if ( $catalog ) {
			return PracticeSession::command( $run, $command, MetaSandbox::exchange( ... ), $paid ? $this->advisor : null, null, $this->store );
		}
		return $this->simulation->practice( $run, $command, $this->advisor );
	}
}
