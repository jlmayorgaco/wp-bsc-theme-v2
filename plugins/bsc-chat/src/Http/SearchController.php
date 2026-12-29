<?php
/** Búsqueda exacta de pedidos vinculados a una identidad verificada. */
declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Inbox\InboxQueries;
use BSC\Chat\Application\Sales\SalesQueries;
use Closure;

final readonly class SearchController {
	public function __construct(
		private InboxQueries $inbox,
		private SalesQueries $sales,
		private Closure $actor,
		private Closure $scope
	) {}

	public function bind( Routes $routes ): void {
		$routes->bind(
			'Search_order',
			InboxController::authorized_scope( $this->actor, $this->scope ),
			fn( int $user, array $params, array $body, array $query ): array =>
				$this->order( InboxController::resolve_actor( $this->actor, $user ), $params['thread_id'], (string) ( $query['query'] ?? '' ) ),
			static fn( array $result ): array => $result,
			static fn( array $query ): array => $query
		);
	}

	/** Consulta solo pedidos del hilo verificado. Una página incompleta no acredita unicidad. */
	public function order( Actor $actor, string $thread, string $number ): array {
		if ( ! in_array( 'bsc_chat_orders', $actor->capabilities, true ) ) {
			throw new Errors( 'forbidden' );
		}
		if ( ! preg_match( '/^[1-9][0-9]{0,12}$/D', $number ) ) {
			throw new Errors( 'invalid_request' );
		}
		$identity = $this->inbox->get( $actor, $thread );
		if ( true !== ( $identity['verified'] ?? false ) ) {
			throw new Errors( 'not_found' );
		}
		// Limita las lecturas de WooCommerce. Si quedan páginas, no se puede acreditar un número único.
		$page = $this->sales->orders( $thread, 0, 20, static fn( int $next ): string => (string) $next );
		if ( isset( $page['next_cursor'] ) ) {
			return array( 'items' => array(), 'limited' => true );
		}
		$matches = array_values( array_filter( $page['items'], static fn( array $order ): bool => $number === $order['number'] ) );
		return 1 === count( $matches )
			? array( 'items' => $matches, 'thread_id' => $thread )
			: array( 'items' => array() );
	}
}
