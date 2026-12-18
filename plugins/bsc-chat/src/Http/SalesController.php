<?php
/**
 * Bind sales use cases to the REST boundary.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Sales\CancelCart;
use BSC\Chat\Application\Sales\QuoteCart;
use BSC\Chat\Application\Sales\SalesQueries;
use Closure;

/** Register sales operations with trusted scope resolution. */
final readonly class SalesController {
	/**
	 * Initialize the service.
	 *
	 * @param SalesQueries $queries Read operations.
	 * @param QuoteCart    $quote Quote command.
	 * @param CancelCart   $cancel Cancel command.
	 * @param Closure      $scope Resolve account, team, channel and assignee from server data.
	 * @param Closure      $cursor Encode and decode offsets bound to actor and scope.
	 */
	public function __construct(
		private SalesQueries $queries,
		private QuoteCart $quote,
		private CancelCart $cancel,
		private Closure $scope,
		private Closure $cursor
	) {}

	/**
	 * Connect operations to the guarded REST router.
	 *
	 * @param Routes $routes Guarded router.
	 */
	public function bind( Routes $routes ): void {
		$identity = static fn ( array $data ): array => $data;
		$query    = static fn ( array $data ): array => $data;
		$routes->bind(
			'Sales_search',
			$this->scope,
			function ( int $actor, array $params, array $body, array $query ): array {
				$term   = (string) ( $query['query'] ?? '' );
				$scope  = 'products:' . $term;
				$offset = ( $this->cursor )( $actor, $scope, (string) ( $query['cursor'] ?? '' ), false );
				return $this->queries->products(
					$term,
					$offset,
					(int) ( $query['limit'] ?? 20 ),
					fn ( int $next ): string => ( $this->cursor )( $actor, $scope, $next, true )
				);
			},
			$identity,
			$query
		);
		$routes->bind(
			'Sales_quote',
			$this->scope,
			fn ( int $actor, array $params ): array => $this->queries->cart( $params['thread_id'] ),
			$identity,
			$query
		);
		$routes->bind(
			'Sales_replace',
			$this->scope,
			fn ( int $actor, array $params, array $body ): array => SalesQueries::cart_data(
				$this->quote->handle( $params['thread_id'], $body['version'], $body['cart_version'], $body['lines'] )
			),
			$identity,
			$query
		);
		$routes->bind(
			'Sales_cancel',
			$this->scope,
			fn ( int $actor, array $params, array $body ): array => SalesQueries::cart_data(
				$this->cancel->handle( $params['thread_id'], $body['version'], $body['cart_version'] ),
				'cancelled'
			),
			$identity,
			$query
		);
		$routes->bind(
			'Sales_orders',
			$this->scope,
			function ( int $actor, array $params, array $body, array $query ): array {
				$scope  = 'orders:' . $params['thread_id'];
				$offset = ( $this->cursor )( $actor, $scope, (string) ( $query['cursor'] ?? '' ), false );
				return $this->queries->orders(
					$params['thread_id'],
					$offset,
					(int) ( $query['limit'] ?? 20 ),
					fn ( int $next ): string => ( $this->cursor )( $actor, $scope, $next, true )
				);
			},
			$identity,
			$query
		);
	}
}
