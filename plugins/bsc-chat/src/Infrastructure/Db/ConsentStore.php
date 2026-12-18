<?php
/**
 * Historial cifrado y bajas transaccionales.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Domain\Outreach\Consent;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Ports\ConsentStore as ConsentStorePort;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use wpdb;

/** Persiste permisos por identidad de cuenta y canal. */
final class ConsentStore implements ConsentStorePort {
	/**
	 * Prefijo de tablas del sitio.
	 *
	 * @var string
	 */
	private readonly string $prefix;

	/**
	 * Vincula conexión, transacción y cifrado.
	 *
	 * @param wpdb       $db Conexión compartida.
	 * @param UnitOfWork $work Transacción compartida.
	 * @param Encryption $crypto Cifrado y huellas.
	 * @throws InvalidArgumentException Si el ámbito de conexión es inválido.
	 */
	public function __construct( private readonly wpdb $db, private readonly UnitOfWork $work, private readonly Encryption $crypto ) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]{1,49}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_database' );
		}
		$this->prefix = $db->prefix . 'bsc_chat_';
	}

	/**
	 * Ejecuta o comparte la transacción del comando.
	 *
	 * @template T
	 * @param callable(): T $operation Operación local.
	 * @return T
	 */
	public function transaction( callable $operation ): mixed {
		return $this->work->run_or_join( $operation );
	}

	/**
	 * Comprueba la versión actual del hilo.
	 *
	 * @param array{thread_id:string,identity_id:string,account:string,channel:string,team:int} $scope Ámbito.
	 * @param int                                                                               $version Versión del hilo.
	 * @throws OperationRejected Si cambia la versión o el ámbito es inválido.
	 */
	public function assert_version( array $scope, int $version ): void {
		if ( $version !== $this->lock_scope( $scope ) ) {
			throw new OperationRejected( 'conflict' );
		}
	}

	/**
	 * Devuelve la última decisión de cada finalidad.
	 *
	 * @param array{thread_id:string,identity_id:string,account:string,channel:string,team:int} $scope Ámbito.
	 * @return list<Consent>
	 */
	public function list( array $scope ): array {
		$this->lock_scope( $scope );
		$table = $this->prefix . 'consents';
		$rows  = $this->db->get_results(
			$this->db->prepare( "SELECT * FROM `{$table}` WHERE identity_id=%s ORDER BY purpose,version DESC", $scope['identity_id'] ),
			ARRAY_A
		);
		$this->check_read();
		$result = array();
		foreach ( $rows as $row ) {
			if ( ! isset( $result[ $row['purpose'] ] ) ) {
				$result[ $row['purpose'] ] = $this->hydrate( $scope, $row );
			}
		}
		return array_values( $result );
	}

	/**
	 * Lee una finalidad bajo el bloqueo de identidad.
	 *
	 * @param array{thread_id:string,identity_id:string,account:string,channel:string,team:int} $scope Ámbito.
	 * @param string                                                                            $purpose Finalidad.
	 * @throws InvalidArgumentException Si la finalidad es inválida.
	 */
	public function latest( array $scope, string $purpose ): ?Consent {
		if ( ! in_array( $purpose, array( 'marketing', 'order_updates' ), true ) ) {
			throw new InvalidArgumentException( 'invalid_purpose' );
		}
		$this->lock_scope( $scope );
		$table = $this->prefix . 'consents';
		$row   = $this->db->get_row(
			$this->db->prepare( "SELECT * FROM `{$table}` WHERE identity_id=%s AND purpose=%s ORDER BY version DESC LIMIT 1 FOR UPDATE", $scope['identity_id'], $purpose ),
			ARRAY_A
		);
		$this->check_read();
		return null === $row ? null : $this->hydrate( $scope, $row );
	}

	/**
	 * Inserta historial y cancela trabajos antes de confirmar.
	 *
	 * @param array{thread_id:string,identity_id:string,account:string,channel:string,team:int} $scope Ámbito.
	 * @param Consent                                                                           $consent Decisión.
	 * @param string|null                                                                       $evidence Evidencia privada.
	 * @throws OperationRejected Si hay conflicto.
	 * @throws RuntimeException Si falla la escritura.
	 */
	public function append( array $scope, Consent $consent, #[SensitiveParameter] ?string $evidence ): void {
		$last = $this->latest( $scope, $consent->purpose );
		if ( $consent->identity_id !== $scope['identity_id'] || $consent->channel !== $scope['channel']
			|| ( $last->version ?? 0 ) + 1 !== $consent->version
			|| ( 'granted' === $consent->state && null === $evidence ) ) {
			throw new OperationRejected( 'conflict' );
		}
		$table = $this->prefix . 'consents';
		$conn  = $this->work->connection_id();
		$id    = wp_generate_uuid4();
		if ( null !== $evidence ) {
			// Una prueba ya usada no puede reactivar el permiso después de una baja.
			$key = bin2hex( $this->crypto->fingerprint( $scope['identity_id'] . ':' . $consent->purpose . ':' . $evidence, 'consent_evidence' ) );
			$id  = sprintf( '%s-%s-%s-%s-%s', substr( $key, 0, 8 ), substr( $key, 8, 4 ), substr( $key, 12, 4 ), substr( $key, 16, 4 ), substr( $key, 20, 12 ) );
		}
		$date     = $consent->recorded_at->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s.u' );
		$cipher   = null === $evidence ? 'NULL' : $this->db->prepare(
			'%s',
			$this->crypto->encrypt( $evidence, 'consent:' . $scope['identity_id'] . ':' . $consent->purpose . ':' . $consent->version )
		);
		$sql      = $this->db->prepare(
			"INSERT INTO `{$table}` (id,identity_id,purpose,version,decision,source,policy_version,evidence_cipher,created_at) SELECT %s,%s,%s,%d,%s,%s,%s,{$cipher},%s WHERE CONNECTION_ID()={$conn} ON DUPLICATE KEY UPDATE id=id",
			$id,
			$scope['identity_id'],
			$consent->purpose,
			$consent->version,
			$consent->state,
			$consent->source,
			$consent->policy_version,
			$date
		);
		$inserted = $this->db->query( $sql );
		if ( 0 === $inserted ) {
			throw new OperationRejected( 'conflict' );
		}
		if ( 1 !== $inserted ) {
			throw new RuntimeException( 'consent_insert_failed' );
		}
		if ( 'withdrawn' === $consent->state ) {
			$jobs = $this->prefix . 'jobs';
			$sql  = $this->db->prepare(
				"UPDATE `{$jobs}` SET state='cancelled',lease_id=NULL,lease_until=NULL,last_reason='consent_withdrawn',version=version+1 WHERE thread_id=%s AND purpose=%s AND state IN ('pending','leased','held') AND CONNECTION_ID()={$conn}",
				$scope['thread_id'],
				$consent->purpose
			);
			if ( false === $this->db->query( $sql ) ) {
				throw new RuntimeException( 'consent_cancel_failed' );
			}
		}
	}

	/**
	 * Verifica cuenta, canal, persona y equipo en la misma conexión bloqueada.
	 *
	 * @param array{thread_id:string,identity_id:string,account:string,channel:string,team:int} $scope Ámbito.
	 * @return int Versión del hilo.
	 * @throws OperationRejected Si no pertenece al ámbito.
	 */
	private function lock_scope( array $scope ): int {
		$this->work->connection_id();
		if ( $scope['team'] < 1 || ! in_array( $scope['channel'], array( 'whatsapp', 'instagram' ), true )
			|| '' === $scope['account'] ) {
			throw new OperationRejected( 'forbidden' );
		}
		$threads = $this->prefix . 'threads';
		$ids     = $this->prefix . 'identities';
		$key     = bin2hex( $this->crypto->fingerprint( $scope['account'], 'account:' . $scope['channel'] ) );
		$row     = $this->db->get_row(
			$this->db->prepare(
				"SELECT t.version FROM `{$threads}` t INNER JOIN `{$ids}` i ON i.id=t.identity_id WHERE t.id=%s AND t.identity_id=%s AND t.team_id=%d AND i.channel=%s AND i.account_key=UNHEX(%s) FOR UPDATE",
				$scope['thread_id'],
				$scope['identity_id'],
				$scope['team'],
				$scope['channel'],
				$key
			),
			ARRAY_A
		);
		$this->check_read();
		if ( null === $row ) {
			throw new OperationRejected( 'forbidden' );
		}
		return (int) $row['version'];
	}

	/**
	 * Reconstruye una decisión sin descifrar su evidencia.
	 *
	 * @param array{thread_id:string,identity_id:string,account:string,channel:string,team:int} $scope Ámbito.
	 * @param array<string,mixed>                                                               $row Fila.
	 */
	private function hydrate( array $scope, array $row ): Consent {
		return new Consent(
			$scope['identity_id'],
			$scope['channel'],
			$row['purpose'],
			(int) $row['version'],
			$row['decision'],
			$row['source'],
			$row['policy_version'],
			new DateTimeImmutable( $row['created_at'], new DateTimeZone( 'UTC' ) )
		);
	}

	/**
	 * Propaga errores de lectura sin incluir SQL.
	 *
	 * @throws RuntimeException Si falla la lectura.
	 */
	private function check_read(): void {
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'consent_lookup_failed' );
		}
	}
}
