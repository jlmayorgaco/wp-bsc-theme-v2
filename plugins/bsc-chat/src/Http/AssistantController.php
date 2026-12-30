<?php
/**
 * Adaptador REST de configuración.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Assistant\ConfigQueries;
use BSC\Chat\Application\Assistant\PublishConfig;
use BSC\Chat\Application\Assistant\SaveDraft;
use BSC\Chat\Application\Assistant\Simulate;
use InvalidArgumentException;

/** Conecta configuración con la frontera REST. */
final readonly class AssistantController {
	/**
	 * El ámbito proviene de la configuración del servidor.
	 *
	 * @param ConfigQueries $queries Consultas de versiones.
	 * @param SaveDraft     $save Guarda borradores.
	 * @param Simulate      $simulate Simula decisiones.
	 * @param PublishConfig $publish Publica versiones.
	 * @param int           $account Cuenta administrada.
	 * @param int           $team Equipo administrado.
	 * @param string        $channel Canal autorizado.
	 * @throws InvalidArgumentException Si la cuenta, el canal o el equipo son inválidos.
	 */
	public function __construct(
		private ConfigQueries $queries,
		private SaveDraft $save,
		private Simulate $simulate,
		private PublishConfig $publish,
		private int $account,
		private int $team,
		private string $channel
	) {
		if ( $account < 1 || $team < 1 || ! in_array( $channel, array( 'whatsapp', 'instagram' ), true ) ) {
			throw new InvalidArgumentException( 'invalid_config_scope' );
		}
	}

	/**
	 * Registra los casos REST.
	 *
	 * @param Routes $routes Registro de operaciones REST.
	 */
	public function bind( Routes $routes ): void {
		$scope       = fn(): array => array(
			'account'  => $this->account,
			'team'     => $this->team,
			'channel'  => $this->channel,
			'assignee' => null,
		);
		$key         = $this->account . ':' . $this->team . ':' . $this->channel;
		$identity    = static fn( array $result ): array => $result;
		$empty_query = static fn( array $query ): array => $query;
		$routes->bind(
			'Assistant_get',
			$scope,
			function ( int $actor, array $params, array $body, array $query ) use ( $key ): array {
				$cursor = $query['cursor'] ?? null;
				if ( null !== $cursor && ( ! ctype_digit( (string) $cursor ) || (string) (int) $cursor !== (string) $cursor ) ) {
					throw new Errors( 'invalid_request' );
				}
				return $this->queries->versions( $key, null === $cursor ? null : (int) $cursor, (int) ( $query['limit'] ?? 25 ) );
			},
			$identity,
			$empty_query
		);
		$routes->bind(
			'Assistant_save',
			$scope,
			fn( int $actor, array $params, array $body ): array => $this->publish->preview( $key, $this->save->handle( $key, $actor, $body ), $body['version'] ),
			$identity,
			$empty_query
		);
		$routes->bind(
			'Assistant_simulate',
			$scope,
			fn( int $actor, array $params, array $body ): array => $this->simulate->handle( $key, $this->version( $params ), $body ),
			$identity,
			$empty_query
		);
		$routes->bind(
			'Assistant_publish',
			$scope,
			fn( int $actor, array $params, array $body ): array => $this->publish->handle( $key, $actor, $this->version( $params ), $body['version'] ),
			$identity,
			$empty_query
		);
	}

	/**
	 * Valida la versión de la ruta.
	 *
	 * @param array<string,mixed> $params Parámetros de la ruta.
	 * @throws Errors Si la ruta no identifica una versión válida.
	 */
	private function version( array $params ): int {
		$value = $params['version'] ?? '';
		if ( ! is_string( $value ) || ! ctype_digit( $value ) || (string) (int) $value !== $value || (int) $value < 1 ) {
			throw new Errors( 'invalid_request' );
		}
		return (int) $value;
	}
}
