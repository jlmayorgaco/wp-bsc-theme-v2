<?php
/**
 * Almacén de versiones de configuración.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\ConfigStore as ConfigStorePort;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/** Persiste versiones por ámbito. */
final class ConfigStore implements ConfigStorePort {
	/**
	 * Tabla de configuración del sitio.
	 *
	 * @var string
	 */
	private readonly string $table;

	/**
	 * Vincula el almacén y el bloqueo a una conexión.
	 *
	 * @param wpdb       $db Conexión del sitio.
	 * @param UnitOfWork $work Transacción compartida.
	 * @throws InvalidArgumentException Si las conexiones no coinciden.
	 */
	public function __construct( private readonly wpdb $db, private readonly UnitOfWork $work ) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]{1,49}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_database' );
		}
		$this->table = $db->prefix . 'bsc_chat_configs';
	}

	/**
	 * Valida el identificador del ámbito.
	 *
	 * @param string $scope Ámbito de cuenta, equipo y canal.
	 * @throws InvalidArgumentException Si el ámbito es inválido.
	 */
	private function scope( string $scope ): void {
		if ( ! preg_match( '/^[a-zA-Z0-9_:.\-]{1,96}$/D', $scope ) ) {
			throw new InvalidArgumentException( 'invalid_config_scope' );
		}
	}

	/**
	 * Proyecta una versión pública.
	 *
	 * @param array<string,mixed> $row Registro persistido.
	 * @return array<string,mixed> Resultado público.
	 */
	private function project( array $row ): array {
		$data = json_decode( $row['config_json'], true, 32, JSON_THROW_ON_ERROR );
		return array_merge(
			array_intersect_key( $data['config'], array_flip( array( 'instructions', 'topics', 'greeting', 'handoff', 'mode', 'daily_limit_cents', 'channels', 'personality' ) ) ),
			array(
				'version'    => (int) $row['version'],
				'status'     => $row['state'],
				'created_at' => str_replace( ' ', 'T', $row['created_at'] ) . 'Z',
			)
		);
	}

	/**
	 * Lista versiones del ámbito.
	 *
	 * @param string $scope Ámbito de cuenta, equipo y canal.
	 * @param ?int   $before Límite exclusivo de la página.
	 * @param int    $limit Número máximo de versiones.
	 * @return array<string,mixed> Resultado público.
	 * @throws OperationRejected Si los límites son inválidos.
	 * @throws RuntimeException Si falla la consulta.
	 */
	public function versions( string $scope, ?int $before, int $limit ): array {
		$this->scope( $scope );
		if ( $limit < 1 || $limit > 50 || ( null !== $before && $before < 1 ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT version,state,config_json,created_at FROM `{$this->table}` WHERE scope_key=%s AND version < %d ORDER BY version DESC LIMIT %d",
				$scope,
				$before ?? PHP_INT_MAX,
				$limit + 1
			),
			ARRAY_A
		);
		if ( '' !== $this->db->last_error || ! is_array( $rows ) ) {
			throw new RuntimeException( 'config_read_failed' );
		}
		$more = count( $rows ) > $limit;
		$rows = array_slice( $rows, 0, $limit );
		$page = array( 'items' => array_map( array( $this, 'project' ), $rows ) );
		if ( $more ) {
			$page['next_cursor'] = (string) $rows[ count( $rows ) - 1 ]['version'];
		}
		return $page;
	}

	/**
	 * Lee una versión del ámbito.
	 *
	 * @param string $scope Ámbito de cuenta, equipo y canal.
	 * @param int    $version Revisión solicitada.
	 * @return array<string,mixed> Resultado público.
	 * @throws OperationRejected Si no existe la revisión.
	 * @throws RuntimeException Si falla la consulta.
	 */
	public function get( string $scope, int $version ): array {
		$this->scope( $scope );
		$row = $this->db->get_row(
			$this->db->prepare( "SELECT version,state,config_json,created_at FROM `{$this->table}` WHERE scope_key=%s AND version=%d", $scope, $version ),
			ARRAY_A
		);
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'config_read_failed' );
		}
		if ( ! is_array( $row ) ) {
			throw new OperationRejected( 'not_found' );
		}
		return $this->project( $row );
	}

	/**
	 * Obtiene la versión activa bajo bloqueo.
	 *
	 * @param string $scope Ámbito de cuenta, equipo y canal.
	 * @throws RuntimeException Si no se puede leer la versión activa.
	 */
	private function active( string $scope ): int {
		$value = $this->db->get_var( $this->db->prepare( "SELECT version FROM `{$this->table}` WHERE active_scope=%s FOR UPDATE", $scope ) );
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'config_read_failed' );
		}
		return null === $value ? 0 : (int) $value;
	}

	/** Lee la versión efectiva por el índice único, incluso después de más de 50 borradores. */
	public function published( string $scope ): ?array {
		$this->scope( $scope );
		$row = $this->db->get_row(
			$this->db->prepare( "SELECT version,state,config_json,created_at FROM `{$this->table}` WHERE active_scope=%s AND state='active'", $scope ),
			ARRAY_A
		);
		if ( '' !== (string) $this->db->last_error ) {
			throw new RuntimeException( 'config_read_failed' );
		}
		return is_array( $row ) ? $this->project( $row ) : null;
	}

	/**
	 * Guarda un borrador basado en la versión activa.
	 *
	 * @param string              $scope Ámbito de cuenta, equipo y canal.
	 * @param int                 $actor Usuario con permiso de configuración.
	 * @param array<string,mixed> $config Campos editoriales del borrador.
	 * @return array<string,mixed> Resultado público.
	 * @throws OperationRejected Si cambió la versión activa.
	 * @throws RuntimeException Si falla la persistencia.
	 */
	public function draft( string $scope, int $actor, array $config ): array {
		$this->scope( $scope );
		return $this->work->run_or_join(
			function () use ( $scope, $actor, $config ): array {
				$this->work->lock( 'config:' . $scope );
				$connection = $this->work->connection_id();
				$base       = $this->active( $scope );
				if ( max( 1, $base ) !== $config['version'] ) {
					throw new OperationRejected( 'conflict' );
				}
				$last = $this->db->get_var( $this->db->prepare( "SELECT version FROM `{$this->table}` WHERE scope_key=%s ORDER BY version DESC LIMIT 1 FOR UPDATE", $scope ) );
				if ( '' !== $this->db->last_error || (int) $last >= PHP_INT_MAX ) {
					throw new RuntimeException( 'config_read_failed' );
				}
				$version = (int) $last + 1;
				unset( $config['version'] );
				$json = wp_json_encode(
					array(
						'base'   => $base,
						'author' => $actor,
						'config' => $config,
					),
					JSON_THROW_ON_ERROR
				);
				$sql  = $this->db->prepare(
					"INSERT INTO `{$this->table}` (scope_key,version,state,active_scope,config_json,actor_id,created_at) SELECT %s,%d,'draft',NULL,%s,%d,UTC_TIMESTAMP(6) WHERE CONNECTION_ID() = {$connection}",
					$scope,
					$version,
					$json,
					$actor
				);
				if ( 1 !== $this->db->query( $sql ) ) {
					throw new RuntimeException( 'config_write_failed' );
				}
				return $this->get( $scope, $version );
			}
		);
	}

	/**
	 * Publica el borrador si su base sigue vigente.
	 *
	 * @param string $scope Ámbito de cuenta, equipo y canal.
	 * @param int    $actor Usuario con permiso de configuración.
	 * @param int    $draft Versión del borrador.
	 * @param int    $expected Versión publicada al abrir el borrador.
	 * @return array<string,mixed> Resultado público.
	 * @throws OperationRejected Si el borrador ya no es publicable.
	 * @throws RuntimeException Si no se puede confirmar la versión.
	 */
	public function publish( string $scope, int $actor, int $draft, int $expected ): array {
		$this->scope( $scope );
		return $this->work->run_or_join(
			function () use ( $scope, $actor, $draft, $expected ): array {
				$this->work->lock( 'config:' . $scope );
				$connection = $this->work->connection_id();
				$base       = $this->active( $scope );
				$row        = $this->db->get_row(
					$this->db->prepare( "SELECT state,config_json FROM `{$this->table}` WHERE scope_key=%s AND version=%d FOR UPDATE", $scope, $draft ),
					ARRAY_A
				);
				if ( '' !== $this->db->last_error ) {
					throw new RuntimeException( 'config_read_failed' );
				}
				if ( ! is_array( $row ) ) {
					throw new OperationRejected( 'not_found' );
				}
				$data = json_decode( $row['config_json'], true, 32, JSON_THROW_ON_ERROR );
				if ( 'draft' !== $row['state'] || $data['base'] !== $base || max( 1, $base ) !== $expected ) {
					throw new OperationRejected( 'conflict' );
				}
				if ( $base > 0 && 1 !== $this->db->query(
					$this->db->prepare( "UPDATE `{$this->table}` SET state='archived',active_scope=NULL WHERE scope_key=%s AND version=%d AND active_scope=%s AND CONNECTION_ID() = {$connection}", $scope, $base, $scope )
				) ) {
					throw new RuntimeException( 'config_write_failed' );
				}
				if ( 1 !== $this->db->query(
					$this->db->prepare( "UPDATE `{$this->table}` SET state='active',active_scope=%s,actor_id=%d WHERE scope_key=%s AND version=%d AND state='draft' AND CONNECTION_ID() = {$connection}", $scope, $actor, $scope, $draft )
				) ) {
					throw new RuntimeException( 'config_write_failed' );
				}
				return $this->get( $scope, $draft );
			}
		);
	}
}
