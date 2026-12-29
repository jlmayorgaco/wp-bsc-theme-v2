<?php
/**
 * Adaptador REST de conversaciones.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Inbox\InboxQueries;
use BSC\Chat\Application\Inbox\MarkRead;
use BSC\Chat\Application\Inbox\SendReply;
use BSC\Chat\Application\Inbox\SyncConversation;
use BSC\Chat\Application\Inbox\Transfer;
use BSC\Chat\Domain\Inbox\Message;
use Closure;
use InvalidArgumentException;
use Throwable;

/** Conecta las operaciones Inbox con la frontera REST. */
final class InboxController {
	/**
	 * Resuelve el operador autenticado.
	 *
	 * @var Closure
	 */
	private Closure $actor;
	/**
	 * Comprueba el alcance del operador.
	 *
	 * @var Closure
	 */
	private Closure $scope;
	/**
	 * PERF04: huella barata de la lista (Actor, filtros) o null para no usarla.
	 *
	 * @var Closure|null
	 */
	private ?Closure $revision;

	/**
	 * Recibe las dependencias de la operación.
	 *
	 * @param Routes       $routes Frontera REST.
	 * @param InboxQueries $queries Proyecciones autorizadas.
	 * @param MarkRead     $read Lectura individual.
	 * @param Transfer     $transfer Transiciones.
	 * @param SendReply    $reply Envío local.
	 * @param callable     $actor Resuelve Actor vigente a partir del usuario.
	 * @param callable     $scope Resuelve ámbito vigente por usuario, parámetros y cuerpo.
	 * @param callable|null $revision Huella autorizada de la lista: recibe Actor y filtros y devuelve texto o null.
	 * @param SyncConversation|null $sync CAN05: recuperación incremental por cursor opaco; sin ella `sync` se rechaza.
	 */
	public function __construct(
		private readonly Routes $routes,
		private readonly InboxQueries $queries,
		private readonly MarkRead $read,
		private readonly Transfer $transfer,
		private readonly SendReply $reply,
		callable $actor,
		callable $scope,
		?callable $revision = null,
		private readonly ?SyncConversation $sync = null
	) {
		$this->actor = Closure::fromCallable( $actor );
		$this->scope = Closure::fromCallable( $scope );
		$this->revision = null === $revision ? null : Closure::fromCallable( $revision );
	}

	/**
	 * Registra las operaciones autorizadas.
	 */
	public function bind(): void {
		foreach ( array( 'list', 'changes', 'agents', 'get', 'history', 'send', 'seen', 'take', 'handoff', 'assign', 'resume', 'resolve' ) as $operation ) {
			$this->routes->bind(
				'Inbox_' . $operation,
				self::authorized_scope( $this->actor, $this->scope ),
				fn( int $user, array $params, array $body, array $query ): array => self::validated( fn(): array => $this->handle( $operation, $user, $params, $body, $query ) ),
				static fn( array $result ): array => 'get' === $operation ? self::detail( $result ) : self::project( $result ),
				static fn( array $query ): array => $query,
				'list' === $operation ? fn( int $user, array $query ): ?string => $this->revision( $user, $query ) : null
			);
		}
	}

	/**
	 * PERF04: huella de la lista que verá esta persona, calculada sin leer ni descifrar mensajes.
	 *
	 * Solo para una persona con permiso de lectura vigente y con el mismo ámbito que la lista; ante cualquier fallo devuelve
	 * null y la ruta arma la página completa como antes.
	 *
	 * @param int                 $user Usuario autenticado.
	 * @param array<string,mixed> $query Filtros validados.
	 */
	private function revision( int $user, array $query ): ?string {
		if ( null === $this->revision ) {
			return null;
		}
		try {
			$actor = self::resolve_actor( $this->actor, $user );
			if ( ! in_array( 'bsc_chat_read', $actor->capabilities, true ) ) {
				return null;
			}
			$stamp = ( $this->revision )( $actor, $query );
		} catch ( Throwable $error ) {
			return null;
		}
		return is_string( $stamp ) && '' !== $stamp ? $stamp : null;
	}

	/**
	 * Ejecuta la operación dentro del ámbito autorizado.
	 *
	 * @param string              $operation Operación registrada.
	 * @param int                 $user Usuario autenticado.
	 * @param array<string,mixed> $params Parámetros de ruta.
	 * @param array<string,mixed> $body Cuerpo validado.
	 * @param array<string,mixed> $query Filtros validados.
	 * @return array<string,mixed>
	 * @throws Errors Si no se puede completar la operación.
	 */
	private function handle( string $operation, int $user, array $params, array $body, array $query ): array {
		$actor  = self::resolve_actor( $this->actor, $user );
		$id     = $params['thread_id'] ?? '';
		$limit  = (int) ( $query['limit'] ?? 25 );
		$cursor = $query['cursor'] ?? null;
		$before = isset( $query['before'] ) ? (int) $query['before'] : null;
		switch ( $operation ) {
			case 'list':
				return $this->queries->list( $actor, $limit, $cursor, $query['channel'] ?? null, $query['state'] ?? null, $query['query'] ?? null, in_array( $query['mine'] ?? false, array( true, 'true', '1' ), true ) );
			case 'changes':
				return $this->queries->changes( $actor, $limit, $cursor );
			case 'agents':
				return $this->queries->agents( $actor );
			case 'get':
				return $this->queries->get( $actor, $id, true );
			case 'history':
				if ( isset( $query['sync'] ) ) {
					if ( null === $this->sync ) {
						throw new Errors( 'invalid_request' );
					}
					return $this->sync->handle( $actor, $id, (string) $query['sync'] );
				}
				return $this->queries->history( $actor, $id, $before, $limit );
			case 'seen':
				return $this->read->handle( $actor, $id, $body['sequence'] );
		}
		$scope = ( $this->scope )( $user, $params, $body );
		if ( ! is_array( $scope ) || ( $scope['team'] ?? null ) !== $actor->team_id
			|| ! is_int( $scope['account'] ?? null ) || ! is_string( $scope['channel'] ?? null ) ) {
			throw new Errors( 'forbidden' );
		}
		$account = $scope['account'];
		$channel = $scope['channel'];
		$version = $body['version'];
		if ( 'send' === $operation ) {
			$message = $this->reply->handle( $actor, $id, $version, $account, $channel, $body['text'] );
			return self::stored_message( $this->queries, $actor, $id, $message, false );
		}
		match ( $operation ) {
			'take' => $this->transfer->take( $actor, $id, $version, $account, $channel ),
			'handoff' => $this->transfer->request( $actor, $id, $version, $account, $channel, $body['reason'] ),
			'assign' => $this->transfer->assign( $actor, $id, $version, $account, $channel, $body['assignee_id'] ),
			'resume' => $this->transfer->resume( $actor, $id, $version, $account, $channel ),
			'resolve' => $this->transfer->resolve( $actor, $id, $version, $account, $channel ),
			default => throw new Errors( 'invalid_request' ),
		};
		return $this->queries->get( $actor, $id );
	}

	/**
	 * Convierte una entrada inválida en error público.
	 *
	 * @param callable $operation Caso de uso.
	 * @return array<string,mixed>
	 * @throws Errors Si no se puede completar la operación.
	 */
	public static function validated( callable $operation ): array {
		try {
			return $operation();
		} catch ( InvalidArgumentException $error ) {
			throw new Errors( 'invalid_request' );
		}
	}

	/**
	 * Resuelve el equipo de la sesión vigente.
	 *
	 * @param Closure $actor Resolutor de identidad.
	 * @param Closure $scope Resolutor de ámbito.
	 */
	public static function authorized_scope( Closure $actor, Closure $scope ): Closure {
		return static function ( int $user, array $params, array $body ) use ( $actor, $scope ): array {
			$identity = self::resolve_actor( $actor, $user );
			$result   = $scope( $user, $params, $body );
			if ( ! is_array( $result ) || ( $result['team'] ?? null ) !== $identity->team_id ) {
				throw new Errors( 'forbidden' );
			}
			return $result;
		};
	}

	/**
	 * Verifica la identidad del operador.
	 *
	 * @param Closure $resolve Resolutor de actor.
	 * @param int     $user Usuario autenticado.
	 * @throws Errors Si no se puede completar la operación.
	 */
	public static function resolve_actor( Closure $resolve, int $user ): Actor {
		$actor = $resolve( $user );
		if ( ! $actor instanceof Actor || $actor->id !== $user ) {
			throw new Errors( 'forbidden' );
		}
		return $actor;
	}

	/**
	 * Recupera la proyección del mensaje persistido.
	 *
	 * @param InboxQueries $queries Lector autorizado.
	 * @param Actor        $actor Actor.
	 * @param string       $id Hilo.
	 * @param Message      $message Mensaje creado.
	 * @param bool         $notes Vista privada.
	 * @return array<string,mixed>
	 * @throws Errors Si no se puede completar la operación.
	 */
	public static function stored_message( InboxQueries $queries, Actor $actor, string $id, Message $message, bool $notes ): array {
		$page = $notes ? $queries->notes( $actor, $id, $message->sequence_no + 1, 1 ) : $queries->history( $actor, $id, $message->sequence_no + 1, 1 );
		$item = $page['items'][0] ?? null;
		if ( ! is_array( $item ) || $item['sequence'] !== $message->sequence_no ) {
			throw new Errors( 'unavailable' );
		}
		return $item;
	}

	/**
	 * Construye episodios a partir de hechos verificados.
	 *
	 * @param array<string,mixed> $result Proyección de aplicación.
	 * @return array<string,mixed>
	 */
	public static function project( array $result ): array {
		if ( array_key_exists( 'items', $result ) ) {
			$page = array( 'items' => array_map( array( self::class, 'project_item' ), $result['items'] ) );
			if ( isset( $result['next_cursor'] ) ) {
				$page['next_cursor'] = $result['next_cursor'];
			}
			// CAN05: cursor de recuperación y marcas de instantánea / hueco.
			foreach ( array( 'cursor', 'snapshot', 'gap' ) as $field ) {
				if ( isset( $result[ $field ] ) ) {
					$page[ $field ] = $result[ $field ];
				}
			}
			return $page;
		}
		return self::project_item( $result );
	}

	/**
	 * Selecciona las propiedades permitidas.
	 *
	 * @param array<string,mixed> $item Vista individual.
	 * @return array<string,mixed>
	 */
	private static function detail( array $item ): array {
		$result = self::project_item( $item );
		if ( 'web' === ( $result['channel'] ?? null ) ) {
			$result['callback'] = null;
		}
		$data   = $item['callback'] ?? null;
		if ( is_array( $data ) && false === ( $data['verified'] ?? null )
			&& in_array( $data['preference'] ?? null, array( 'whatsapp', 'call' ), true )
			&& is_string( $data['phone'] ?? null ) && preg_match( '/^\+57[0-9]{10}$/D', $data['phone'] ) ) {
			$result['callback'] = array_intersect_key( $data, array_flip( array( 'phone', 'preference', 'verified' ) ) );
		}
		return $result;
	}

	/** Proyección compartida por listas y recibos, siempre sin datos de devolución de llamada. */
	public static function project_item( array $item ): array {
		return array_intersect_key(
			$item,
			array_flip( array( 'id', 'channel', 'state', 'version', 'display_name', 'owner_id', 'owner', 'window', 'waiting_since', 'reason', 'preview', 'last_at', 'window_until', 'unread', 'verified', 'thread_id', 'sequence', 'author', 'kind', 'body', 'delivery', 'cancel_reason', 'at', 'actor_name', 'cursor', 'entity', 'user_id' ) )
		);
	}
}
