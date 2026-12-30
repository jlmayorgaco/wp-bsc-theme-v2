<?php
/**
 * Adaptador REST de la base de conocimiento.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Knowledge\FindAnswer;
use BSC\Chat\Application\Knowledge\SaveEntry;
use BSC\Chat\Application\OperationRejected;
use Closure;

/** Conecta la lectura y la escritura del conocimiento al ámbito autorizado por el montaje. */
final readonly class KnowledgeController {
	/**
	 * Fija el ámbito antes de registrar las rutas.
	 *
	 * @param FindAnswer $read Búsqueda y lectura.
	 * @param SaveEntry  $write Escritura.
	 * @param Closure    $actor Persona autenticada con sus capacidades: (int) => Actor.
	 * @param int        $account Cuenta autorizada.
	 * @param int        $team Equipo autorizado.
	 * @param string     $channel Canal que acota la autorización.
	 */
	public function __construct( private FindAnswer $read, private SaveEntry $write, private Closure $actor, private int $account, private int $team, private string $channel ) {}

	/**
	 * Registra las ocho rutas del conocimiento.
	 *
	 * @param Routes $routes Registro de rutas.
	 * @throws Errors Si una operación no puede conectarse.
	 */
	public function bind( Routes $routes ): void {
		$scope    = fn(): array => array(
			'account'  => $this->account,
			'team'     => $this->team,
			'channel'  => $this->channel,
			'assignee' => null,
		);
		$identity = static fn( array $data ): array => $data;
		$routes->bind(
			'Knowledge_list',
			$scope,
			fn( int $user, array $params, array $body, array $query ): array => $this->guarded( fn(): array => $this->read->entries( $this->person( $user ), $query['topic'], $query['stage'], $query['after'], $query['limit'] ) ),
			$identity,
			fn( array $query ): array => $this->page( $query, array( 'topic', 'stage' ), 'after' )
		);
		$routes->bind(
			'Knowledge_get',
			$scope,
			fn( int $user, array $params ): array => $this->guarded( fn(): array => $this->read->entry( $this->person( $user ), (int) $params['entry_id'] ) ),
			$identity,
			$identity
		);
		$routes->bind(
			'Knowledge_answer',
			$scope,
			fn( int $user, array $params, array $body, array $query ): array => $this->guarded( fn(): array => $this->answer( $this->person( $user ), $query ) ),
			$identity,
			static function ( array $query ): array {
				if ( ! isset( $query['question'] ) || ! is_string( $query['question'] ) ) {
					throw new Errors( 'invalid_request' );
				}
				return $query;
			}
		);
		$routes->bind(
			'Knowledge_gaps',
			$scope,
			fn( int $user, array $params, array $body, array $query ): array => $this->guarded( fn(): array => $this->read->gaps( $this->person( $user ), $query['gap_state'] ?? 'open', $query['after'], $query['limit'] ) ),
			$identity,
			fn( array $query ): array => $this->page( $query, array( 'gap_state' ), 'after' )
		);
		$routes->bind(
			'Knowledge_create',
			$scope,
			fn( int $user, array $params, array $body ): array => $this->guarded( fn(): array => $this->write->save( $this->person( $user ), null, $body, 0, (int) ( $body['gap'] ?? 0 ) ) ),
			$identity,
			$identity
		);
		$routes->bind(
			'Knowledge_update',
			$scope,
			fn( int $user, array $params, array $body ): array => $this->guarded(
				function () use ( $user, $params, $body ): array {
					$version = $body['version'];
					unset( $body['version'] );
					return $this->write->save( $this->person( $user ), (int) $params['entry_id'], $body, (int) $version, (int) ( $body['gap'] ?? 0 ) );
				}
			),
			$identity,
			$identity
		);
		$routes->bind(
			'Knowledge_delete',
			$scope,
			fn( int $user, array $params, array $body ): array => $this->guarded( fn(): array => $this->write->delete( $this->person( $user ), (int) $params['entry_id'], (int) $body['version'] ) ),
			$identity,
			$identity
		);
		$routes->bind(
			'Knowledge_close',
			$scope,
			fn( int $user, array $params, array $body ): array => $this->guarded( fn(): array => $this->write->close_gap( $this->person( $user ), (int) $params['gap_id'], $body['state'], (int) ( $body['entry_id'] ?? 0 ) ) ),
			$identity,
			$identity
		);
	}

	/**
	 * Prueba de lectura de una pregunta: no registra la pregunta si no hay respuesta.
	 *
	 * @param Actor               $actor Persona con `bsc_chat_read`.
	 * @param array<string,mixed> $query Parámetros validados.
	 * @return array<string,mixed>
	 * @throws OperationRejected Con `forbidden`.
	 */
	private function answer( Actor $actor, array $query ): array {
		if ( ! in_array( 'bsc_chat_read', $actor->capabilities, true ) ) {
			throw new OperationRejected( 'forbidden' );
		}
		return $this->read->find( $actor->team_id, (string) $query['question'], isset( $query['topic'] ) ? (string) $query['topic'] : null, false );
	}

	/**
	 * Normaliza la paginación y los filtros opcionales de una consulta.
	 *
	 * @param array<string,mixed> $query Parámetros ya validados por el descriptor.
	 * @param array               $filters Filtros opcionales que se conservan (nulos si faltan).
	 * @phpstan-param list<string> $filters
	 * @param string              $cursor_key Nombre con el que se entrega el cursor numérico.
	 * @return array<string,mixed>
	 * @throws Errors Con `invalid_request` si el cursor no es numérico.
	 */
	private function page( array $query, array $filters, string $cursor_key ): array {
		$cursor = $query['cursor'] ?? '0';
		if ( ! is_string( $cursor ) || ! ctype_digit( $cursor ) || strlen( $cursor ) > 12 ) {
			throw new Errors( 'invalid_request' );
		}
		$out = array(
			$cursor_key => (int) $cursor,
			'limit'     => isset( $query['limit'] ) ? (int) $query['limit'] : 25,
		);
		foreach ( $filters as $filter ) {
			$out[ $filter ] = isset( $query[ $filter ] ) ? (string) $query[ $filter ] : null;
		}
		return $out;
	}

	/**
	 * Traduce los motivos de negocio al error público.
	 *
	 * @param Closure $operation Caso de uso.
	 * @return array<string,mixed>
	 * @throws Errors Con el código público.
	 */
	private function guarded( Closure $operation ): array {
		try {
			return $operation();
		} catch ( OperationRejected $error ) {
			throw new Errors(
				match ( $error->reason ) {
					'forbidden' => 'forbidden',
					'not_found' => 'not_found',
					'invalid_request' => 'invalid_request',
					'version_conflict', 'limit_reached', 'not_draft' => 'conflict',
					default => 'unavailable',
				}
			);
		}
	}

	/**
	 * Persona autenticada con las capacidades que tiene hoy.
	 *
	 * @param int $user Usuario.
	 * @throws Errors Si no se puede resolver.
	 */
	private function person( int $user ): Actor {
		$actor = ( $this->actor )( $user );
		return $actor instanceof Actor ? $actor : throw new Errors( 'unavailable' );
	}
}
