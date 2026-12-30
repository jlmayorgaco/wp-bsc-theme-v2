<?php
/**
 * Adaptador REST de las herramientas de la bandeja: respuestas rápidas, pospuestos, etiquetas, filtros y adjuntos.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Inbox\QuickReplies;
use BSC\Chat\Application\Inbox\Snooze;
use BSC\Chat\Application\Inbox\Tags;
use BSC\Chat\Application\OperationRejected;
use Closure;

/**
 * Conecta QuickReplies, Snooze y Tags a las once rutas de CX06.
 *
 * El ámbito de un hilo se lee del servidor. Los rechazos de negocio sin código HTTP propio (atajo repetido, versión
 * cambiada, límite) se traducen a `conflict`, como dice el contrato.
 */
final readonly class InboxToolsController {
	/** Códigos de negocio que el contrato publica como conflicto. */
	private const CONFLICTS = array( 'duplicate_shortcut', 'version_conflict', 'limit_reached' );

	/**
	 * Recibe los casos de uso y el ámbito autorizado.
	 *
	 * @param QuickReplies $replies Respuestas rápidas y adjuntos.
	 * @param Snooze       $snooze Pospuestos.
	 * @param Tags         $tags Etiquetas y filtros.
	 * @param Closure      $actor Persona autenticada con sus capacidades: (int) => Actor.
	 * @param Closure      $thread_scope Ámbito del hilo leído del servidor: (array) => array{account:int,team:int,channel:string,assignee:?int}.
	 * @param int          $account Cuenta autorizada.
	 * @param int          $team Equipo autorizado.
	 * @param string       $channel Canal que acota las rutas sin hilo.
	 */
	public function __construct(
		private QuickReplies $replies,
		private Snooze $snooze,
		private Tags $tags,
		private Closure $actor,
		private Closure $thread_scope,
		private int $account,
		private int $team,
		private string $channel
	) {}

	/**
	 * Registra las once rutas.
	 *
	 * @param Routes $routes Registro de rutas.
	 * @throws Errors Si una operación no puede conectarse.
	 */
	public function bind( Routes $routes ): void {
		// Las rutas sin hilo no tienen responsable: la política exige que quien responde sea el responsable, así que el ámbito es el propio actor.
		$general  = fn( int $user ): array => array(
			'account'  => $this->account,
			'team'     => $this->team,
			'channel'  => $this->channel,
			'assignee' => $user,
		);
		$thread   = fn( int $user, array $params ): array => ( $this->thread_scope )( $params );
		$identity = static fn( array $data ): array => $data;
		$bind     = function ( string $operation, Closure $scope, Closure $handle ) use ( $routes, $identity ): void {
			$routes->bind(
				$operation,
				$scope,
				function ( int $user, array $params, array $body, array $query ) use ( $handle ): array {
					try {
						return $handle( $this->person( $user ), $params, $body, $query );
					} catch ( OperationRejected $error ) {
						throw self::translate( $error );
					}
				},
				$identity,
				$identity
			);
		};
		$bind( 'QuickReplies_list', $general, fn( Actor $actor, array $params, array $body, array $query ): array => array( 'items' => $this->replies->match( $actor, (string) ( $query['q'] ?? '' ) ) ) );
		$bind( 'QuickReplies_save', $general, fn( Actor $actor, array $params, array $body ): array => $this->replies->save( $actor, $body['shortcut'], $body['body'], $body['id'] ?? null, $body['version'] ?? null ) );
		$bind(
			'QuickReplies_delete',
			$general,
			function ( Actor $actor, array $params, array $body ): array {
				if ( true !== $body['confirm'] ) {
					throw new Errors( 'invalid_request' );
				}
				return array( 'deleted' => $this->replies->remove( $actor, (string) $params['reply_id'] ) );
			}
		);
		$bind(
			'Inbox_snooze',
			$thread,
			function ( Actor $actor, array $params, array $body ): array {
				$scope = ( $this->thread_scope )( $params );
				return $this->snooze->snooze( $actor, (string) $params['thread_id'], $body['until'], $scope['account'], $scope['channel'] );
			}
		);
		$bind(
			'Inbox_unsnooze',
			$thread,
			function ( Actor $actor, array $params, array $body ): array {
				if ( true !== $body['confirm'] ) {
					throw new Errors( 'invalid_request' );
				}
				$scope = ( $this->thread_scope )( $params );
				return array( 'resumed' => $this->snooze->resume( $actor, (string) $params['thread_id'], $scope['account'], $scope['channel'] ) );
			}
		);
		$bind(
			'Inbox_tag',
			$thread,
			function ( Actor $actor, array $params, array $body ): array {
				$scope = ( $this->thread_scope )( $params );
				$id    = (string) $params['thread_id'];
				$tags  = 'add' === $body['action']
					? $this->tags->add( $actor, $id, $scope['account'], $scope['channel'], $body['tag'] )
					: $this->tags->remove( $actor, $id, $scope['account'], $scope['channel'], $body['tag'] );
				return array( 'tags' => $tags );
			}
		);
		$bind(
			'Attachments_product',
			$general,
			function ( Actor $actor, array $params, array $body, array $query ): array {
				if ( ! isset( $query['product_id'] ) ) {
					throw new Errors( 'invalid_request' );
				}
				return $this->replies->attach_product( $actor, (int) $query['product_id'], isset( $query['variation_id'] ) ? (int) $query['variation_id'] : null );
			}
		);
		$bind(
			'Attachments_coupon',
			$general,
			function ( Actor $actor, array $params, array $body, array $query ): array {
				if ( ! isset( $query['code'] ) || ! is_string( $query['code'] ) ) {
					throw new Errors( 'invalid_request' );
				}
				return $this->replies->attach_coupon( $actor, $query['code'] );
			}
		);
		$bind( 'Filters_list', $general, fn( Actor $actor ): array => array( 'items' => $this->tags->filters( $actor ) ) );
		$bind(
			'Filters_save',
			$general,
			fn( Actor $actor, array $params, array $body ): array => array( 'items' => $this->tags->save_filter( $actor, $body['name'], array_intersect_key( $body, array_flip( array( 'state', 'tag', 'mine', 'query' ) ) ) ) )
		);
		$bind( 'Filters_delete', $general, fn( Actor $actor, array $params, array $body ): array => array( 'deleted' => $this->tags->delete_filter( $actor, $body['name'] ) ) );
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

	/**
	 * Traduce un rechazo de negocio a un error con código HTTP.
	 *
	 * @param OperationRejected $error Rechazo de la aplicación.
	 */
	private static function translate( OperationRejected $error ): OperationRejected|Errors {
		if ( in_array( $error->reason, self::CONFLICTS, true ) ) {
			return new Errors( 'conflict' );
		}
		return 'thread_not_found' === $error->reason ? new Errors( 'not_found' ) : $error;
	}
}
