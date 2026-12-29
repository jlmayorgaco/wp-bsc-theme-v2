<?php
/**
 * Estado operativo y métricas sobre tablas existentes.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Application\Data\Change;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\OperationsStore as OperationsStorePort;
use BSC\Chat\Domain\Inbox\Conversation;
use Closure;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/** Guarda el interruptor sin autoload y registra cambios junto al estado. */
final class OperationsStore implements OperationsStorePort {
	/**
	 * Calcula la huella de la cuenta.
	 *
	 * @var Closure(int,string):string
	 */
	private Closure $account_key;

	/**
	 * Consulta la conexión del proveedor.
	 *
	 * @var Closure(int,string):array{connected:bool,inbound:bool,checked_at:string,review:bool}
	 */
	private Closure $probe;

	/**
	 * Vincula la pausa, la auditoría y la salud observada a la misma cuenta.
	 *
	 * @param wpdb                        $db Conexión compartida.
	 * @param UnitOfWork                  $work Transacción compartida.
	 * @param AuditStore                  $audit Auditoría.
	 * @param Clock                       $clock Reloj UTC.
	 * @param callable(int,string):string $account_key Resuelve la huella de la cuenta del proveedor.
	 * @param callable                    $probe Estado observado del canal.
	 * @phpstan-param callable(int,string):array{connected:bool,inbound:bool,checked_at:string,review:bool} $probe
	 * @throws InvalidArgumentException Si la operación no puede completarse en el ámbito indicado.
	 */
	public function __construct(
		private readonly wpdb $db,
		private readonly UnitOfWork $work,
		private readonly AuditStore $audit,
		private readonly Clock $clock,
		callable $account_key,
		callable $probe,
		private readonly ?Closure $approval_scope = null
	) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]{1,40}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_database' );
		}
		$this->account_key = Closure::fromCallable( $account_key );
		$this->probe       = Closure::fromCallable( $probe );
	}

	/**
	 * Valida el ámbito y devuelve la clave de búsqueda.
	 *
	 * @param int    $account Cuenta autorizada.
	 * @param int    $team Equipo autorizado.
	 * @param string $channel Canal vinculado.
	 * @throws OperationRejected Si la operación no puede completarse en el ámbito indicado.
	 */
	private function key( int $account, int $team, string $channel ): string {
		if ( $account < 1 || $team < 1 || ! in_array( $channel, array( 'whatsapp', 'instagram', 'web' ), true ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		// Un número, una app o unas claves nuevas no heredan la salida autorizada para otra configuración.
		$scope = '';
		if ( 'web' !== $channel && null !== $this->approval_scope ) {
			$fingerprint = ( $this->approval_scope )( $channel );
			$scope = ':' . ( is_string( $fingerprint ) && preg_match( '/^[a-f0-9]{64}$/D', $fingerprint ) ? $fingerprint : 'unconfigured' );
		}
		return 'bsc_chat_ops_' . hash( 'sha256', $account . ':' . $team . ':' . $channel . $scope );
	}

	/**
	 * Inicia cada canal de Meta con salidas pausadas. Web arranca activo: ya respondía antes de existir su pausa.
	 *
	 * @param string $channel Canal vinculado.
	 * @return array{version:int,paused:bool,checked_at:string}
	 */
	private function initial( string $channel ): array {
		return array(
			'version'    => 1,
			'paused'     => 'web' !== $channel,
			'checked_at' => '1970-01-01T00:00:00Z',
		);
	}

	/**
	 * Valida el formato del estado persistido.
	 *
	 * @param string $raw Datos persistidos.
	 * @return array{version:int,paused:bool,checked_at:string}
	 * @throws RuntimeException Si la operación no puede completarse en el ámbito indicado.
	 */
	private function decode( string $raw ): array {
		$data = json_decode( $raw, true, 8, JSON_THROW_ON_ERROR );
		if ( ! is_array( $data ) || ! isset( $data['version'], $data['paused'], $data['checked_at'] )
			|| ! is_int( $data['version'] ) || $data['version'] < 1 || ! is_bool( $data['paused'] ) || ! is_string( $data['checked_at'] ) ) {
			throw new RuntimeException( 'invalid_ops_state' );
		}
		return array(
			'version'    => $data['version'],
			'paused'     => $data['paused'],
			'checked_at' => $data['checked_at'],
		);
	}

	/**
	 * Consulta el interruptor vigente para el canal.
	 *
	 * @param int    $account Cuenta autorizada.
	 * @param int    $team Equipo autorizado.
	 * @param string $channel Canal vinculado.
	 * @return array{version:int,paused:bool,checked_at:string}
	 * @throws RuntimeException Si la operación no puede completarse en el ámbito indicado.
	 */
	public function state( int $account, int $team, string $channel ): array {
		$key = $this->key( $account, $team, $channel );
		$raw = $this->db->get_var( $this->db->prepare( "SELECT option_value FROM {$this->db->options} WHERE option_name=%s FOR UPDATE", $key ) );
		if ( $this->read_failed() ) {
			throw new RuntimeException( 'ops_read_failed' );
		}
		return null === $raw ? $this->initial( $channel ) : $this->decode( (string) $raw );
	}

	/**
	 * Calcula la demora y los casos que requieren revisión.
	 *
	 * @param int    $account Cuenta autorizada.
	 * @param int    $team Equipo autorizado.
	 * @param string $channel Canal vinculado.
	 * @return array{queue_lag_seconds:int,failed_jobs:int,review:bool,connected:bool,inbound:bool,checked_at:string,last_result:?string,last_version:?int}
	 * @throws RuntimeException Si la operación no puede completarse en el ámbito indicado.
	 */
	public function metrics( int $account, int $team, string $channel ): array {
		$this->key( $account, $team, $channel );
		$key = ( $this->account_key )( $account, $channel );
		if ( ! preg_match( '/^[a-f0-9]{64}$/D', $key ) ) {
			throw new RuntimeException( 'invalid_account_key' );
		}
		$p   = $this->db->prefix . 'bsc_chat_';
		$row = $this->db->get_row(
			$this->db->prepare(
				"SELECT COALESCE(MAX(CASE WHEN j.state='pending' THEN GREATEST(0,TIMESTAMPDIFF(SECOND,j.due_at,UTC_TIMESTAMP())) ELSE 0 END),0) AS queue_lag,
				COALESCE(SUM(j.state IN ('failed','uncertain')),0) failures,
				COALESCE(SUM(GREATEST(0,CAST(j.attempts AS SIGNED)-1)),0) retries,
				COALESCE(SUM(j.state='uncertain'),0) uncertain,
				MAX(CASE WHEN j.state='done' THEN j.due_at END) last_execution,
				MAX(CASE WHEN j.state='done' THEN GREATEST(0,TIMESTAMPDIFF(SECOND,j.created_at,j.due_at)) END) max_elapsed
				FROM `{$p}jobs` j JOIN `{$p}threads` t ON t.id=j.thread_id
				JOIN `{$p}identities` i ON i.id=t.identity_id
				WHERE t.team_id=%d AND i.channel=%s AND i.account_key=UNHEX(%s)",
				$team,
				$channel,
				$key
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) || $this->read_failed() ) {
			throw new RuntimeException( 'ops_metrics_failed' );
		}
		$recent = $this->db->get_results(
			$this->db->prepare(
				"SELECT j.state,j.version FROM `{$p}jobs` j JOIN `{$p}threads` t ON t.id=j.thread_id
				JOIN `{$p}identities` i ON i.id=t.identity_id WHERE t.team_id=%d AND i.channel=%s
				AND i.account_key=UNHEX(%s) AND j.state IN ('done','failed','uncertain')
				ORDER BY j.due_at DESC,j.id DESC LIMIT 1",
				$team,
				$channel,
				$key
			),
			ARRAY_A
		);
		if ( ! is_array( $recent ) || '' !== $this->db->last_error ) {
			throw new RuntimeException( 'ops_metrics_failed' );
		}
		$last   = $recent[0] ?? null;
		$probe  = ( $this->probe )( $account, $channel );
		$lag    = max( 0, (int) $row['queue_lag'] );
		$failed = max( 0, (int) $row['failures'] );
		return array(
			'queue_lag_seconds' => $lag,
			'failed_jobs'       => $failed,
			'retries'           => (int) $row['retries'],
			'uncertain_jobs'    => (int) $row['uncertain'],
			'last_execution'    => $row['last_execution'] ?? null,
			'max_elapsed_s'     => isset( $row['max_elapsed'] ) ? (int) $row['max_elapsed'] : null,
			'review'            => $probe['review'] || ! $probe['connected'] || $failed > 0 || $lag > 300,
			'connected'         => $probe['connected'],
			'inbound'           => $probe['inbound'],
			'checked_at'        => $probe['checked_at'],
			'last_result'       => is_array( $last ) ? (string) $last['state'] : null,
			'last_version'      => is_array( $last ) ? (int) $last['version'] : null,
		);
	}

	/**
	 * Guarda la pausa con control de versión y auditoría.
	 *
	 * @param int    $account Cuenta autorizada.
	 * @param int    $team Equipo autorizado.
	 * @param string $channel Canal vinculado.
	 * @param int    $version Versión esperada.
	 * @param bool   $paused Pausa solicitada.
	 * @param int    $actor Usuario autenticado.
	 * @throws OperationRejected Si cambia la versión esperada o falta autorización.
	 */
	public function pause( int $account, int $team, string $channel, int $version, bool $paused, int $actor ): int {
		$key = $this->key( $account, $team, $channel );
		if ( $actor < 1 || $version < 1 ) {
			throw new OperationRejected( 'invalid_request' );
		}
		return $this->work->run_or_join(
			function () use ( $key, $account, $team, $channel, $version, $paused, $actor ): int {
				$initial = wp_json_encode( $this->initial( $channel ), JSON_THROW_ON_ERROR );
				$result  = $this->db->query(
					$this->db->prepare( "INSERT IGNORE INTO {$this->db->options} (option_name,option_value,autoload) VALUES (%s,%s,'no')", $key, $initial )
				);
				if ( false === $result ) {
					throw new RuntimeException( 'ops_write_failed' );
				}
				$raw = $this->db->get_var( $this->db->prepare( "SELECT option_value FROM {$this->db->options} WHERE option_name=%s FOR UPDATE", $key ) );
				if ( ! is_string( $raw ) || $this->read_failed() ) {
					throw new RuntimeException( 'ops_read_failed' );
				}
				$state = $this->decode( $raw );
				if ( $state['version'] !== $version ) {
					throw new OperationRejected( 'conflict' );
				}
				$now     = $this->clock->now()->setTimezone( new DateTimeZone( 'UTC' ) );
				$next    = array(
					'version'    => $version + 1,
					'paused'     => $paused,
					'checked_at' => $now->format( 'Y-m-d\TH:i:s\Z' ),
				);
				$written = $this->db->query(
					$this->db->prepare(
						"UPDATE {$this->db->options} SET option_value=%s WHERE option_name=%s AND BINARY option_value=BINARY %s",
						wp_json_encode( $next, JSON_THROW_ON_ERROR ),
						$key,
						$raw
					)
				);
				if ( 1 !== $written ) {
					throw new RuntimeException( 'ops_write_failed' );
				}
				$this->audit->append( new Change( $team, 'channel.' . $channel, $version + 1, $now, null, null, $actor, 'account_' . $account . ( $paused ? '.paused' : '.resumed' ) ) );
				return $version + 1;
			}
		);
	}
	/** Comprueba la lectura más reciente de wpdb. */
	private function read_failed(): bool {
		return '' !== $this->db->last_error;
	}

	/**
	 * Comparte el mismo control de pausa entre el turno y la reserva de salida.
	 *
	 * @param int    $account Cuenta configurada.
	 * @param int    $team Equipo autorizado.
	 * @param string $channel Canal vinculado.
	 * @return Closure(Conversation):bool
	 */
	public function gate( int $account, int $team, string $channel ): Closure {
		$this->key( $account, $team, $channel );
		return function ( Conversation $thread ) use ( $account, $team, $channel ): bool {
			if ( $thread->team_id !== $team ) {
				return false;
			}
			$p     = $this->db->prefix . 'bsc_chat_';
			$match = $this->db->get_var(
				$this->db->prepare(
					"SELECT HEX(i.account_key) FROM `{$p}identities` i JOIN `{$p}threads` t ON t.identity_id=i.id
					WHERE t.id=%s AND t.team_id=%d AND i.id=%s AND i.channel=%s",
					$thread->id,
					$team,
					$thread->identity_id,
					$channel
				)
			);
			return is_string( $match ) && hash_equals( ( $this->account_key )( $account, $channel ), strtolower( $match ) )
				&& ! $this->state( $account, $team, $channel )['paused'];
		};
	}
}
