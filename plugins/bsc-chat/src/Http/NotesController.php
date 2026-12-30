<?php
/**
 * Adaptador REST de notas privadas.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Inbox\AddNote;
use BSC\Chat\Application\Inbox\InboxQueries;
use Closure;

/** Mantiene las notas separadas del historial público. */
final class NotesController {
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
	 * Recibe las dependencias de la operación.
	 *
	 * @param Routes       $routes Frontera REST.
	 * @param AddNote      $note Escritura privada.
	 * @param InboxQueries $queries Lectura autorizada.
	 * @param callable     $actor Resolutor de actor vigente.
	 * @param callable     $scope Resolutor de ámbito vigente.
	 */
	public function __construct(
		private readonly Routes $routes,
		private readonly AddNote $note,
		private readonly InboxQueries $queries,
		callable $actor,
		callable $scope
	) {
		$this->actor = Closure::fromCallable( $actor );
		$this->scope = Closure::fromCallable( $scope );
	}

	/**
	 * Registra las operaciones autorizadas.
	 */
	public function bind(): void {
		foreach ( array( 'list', 'create' ) as $operation ) {
			$this->routes->bind(
				'Notes_' . $operation,
				InboxController::authorized_scope( $this->actor, $this->scope ),
				fn( int $user, array $params, array $body, array $query ): array => InboxController::validated( fn(): array => $this->handle( $operation, $user, $params, $body, $query ) ),
				array( InboxController::class, 'project' ),
				static fn( array $query ): array => $query
			);
		}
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
		$actor = InboxController::resolve_actor( $this->actor, $user );
		$id    = $params['thread_id'];
		if ( 'list' === $operation ) {
			return $this->queries->notes( $actor, $id, isset( $query['before'] ) ? (int) $query['before'] : null, (int) ( $query['limit'] ?? 25 ) );
		}
		$scope = ( $this->scope )( $user, $params, $body );
		if ( ! is_array( $scope ) || ( $scope['team'] ?? null ) !== $actor->team_id
			|| ! is_int( $scope['account'] ?? null ) || ! is_string( $scope['channel'] ?? null ) ) {
			throw new Errors( 'forbidden' );
		}
		$message = $this->note->handle( $actor, $id, $body['version'], $scope['account'], $scope['channel'], $body['text'] );
		return InboxController::stored_message( $this->queries, $actor, $id, $message, true );
	}
}
