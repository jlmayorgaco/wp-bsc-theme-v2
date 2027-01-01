<?php
/**
 * Almacén y resolutores de identidad de `LinkThreads` (CX04, CON04).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use BSC\Chat\Application\Data\Change;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\ThreadLink;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Ports\AuditStore;
use BSC\Chat\Ports\UnitOfWork;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use wpdb;

/**
 * Lo que `LinkThreads` necesita de la base: las ocho operaciones del almacén de vínculos y los resolutores de identidad.
 *
 * El vínculo da continuidad a la conversación, no identidad (ARQUITECTURA §7). Quien identifica a la clienta es una de dos pruebas:
 * la identidad del hilo verificada contra una cuenta, o la sesión del navegador con nonce válido (`PageContext`, WEB03), que
 * `session_of()` lee del contexto que guarda la ruta pública de contexto y nunca de lo que la clienta escribe.
 */
final class ThreadLinks {
	/** Cuenta del canal web en `identities` (la misma que `Module::WEB_ACCOUNT`). */
	private const WEB_ACCOUNT = 'bsc-web';

	/**
	 * Recibe la conexión compartida.
	 *
	 * @param wpdb       $db Conexión de la transacción compartida.
	 * @param UnitOfWork $work Transacción compartida.
	 * @param Encryption $crypto Cifrado de la instalación.
	 * @param AuditStore $audit Auditoría de referencias.
	 * @param Closure    $context `fn( string $sid ): ?array` contexto vigente de la sesión web (`PageContext::current`).
	 * @param int        $team Equipo de la auditoría.
	 * @throws InvalidArgumentException Si la conexión no es la de la transacción.
	 */
	public function __construct(
		private readonly wpdb $db,
		private readonly UnitOfWork $work,
		private readonly Encryption $crypto,
		private readonly AuditStore $audit,
		private readonly Closure $context,
		private readonly int $team = 1
	) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]{1,45}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_database' );
		}
	}

	/**
	 * Operaciones del almacén como las espera `LinkThreads`.
	 *
	 * @return array<string,Closure>
	 */
	public function ops(): array {
		return array(
			'link'    => $this->link( ... ),
			'active'  => $this->active( ... ),
			'find'    => $this->find( ... ),
			'revoke'  => $this->revoke( ... ),
			'erase'   => $this->erase( ... ),
			'reserve' => $this->reserve( ... ),
			'settle'  => $this->settle( ... ),
			'purge'   => $this->purge( ... ),
		);
	}

	/**
	 * Nombre completo de una tabla propia.
	 *
	 * @param string $name Nombre lógico.
	 */
	private function t( string $name ): string {
		return '`' . $this->db->prefix . 'bsc_chat_' . $name . '`';
	}

	/**
	 * Vínculo a partir de una fila.
	 *
	 * @param array<string,mixed> $row Fila.
	 */
	private function hydrate( array $row ): ThreadLink {
		// La fila ya guarda los extremos en orden canónico. Una revocación del sistema llega con cero y sin cliente.
		return new ThreadLink(
			(string) $row['id'],
			(string) $row['thread_a'],
			(string) $row['channel_a'],
			(string) $row['thread_b'],
			(string) $row['channel_b'],
			(string) $row['proof'],
			null === $row['customer_id'] ? null : (int) $row['customer_id'],
			new DateTimeImmutable( '@' . $row['linked_at'] ),
			null === $row['revoked_at'] ? null : new DateTimeImmutable( '@' . $row['revoked_at'] ),
			null === $row['revoked_at'] ? null : (int) $row['revoked_by']
		);
	}

	/**
	 * Inserta el vínculo; la clave única del par decide la repetición, también entre conexiones.
	 *
	 * @param ThreadLink $link Vínculo.
	 * @return string `created`, `exists` o `revoked`.
	 * @throws RuntimeException Si falla por otra causa.
	 */
	public function link( ThreadLink $link ): string {
		$quiet = $this->db->suppress_errors( true );
		try {
			$done  = $this->db->query(
				$this->db->prepare(
					"INSERT INTO {$this->t( 'thread_links' )} (id,thread_a,channel_a,thread_b,channel_b,proof,customer_id,linked_at) VALUES (%s,%s,%s,%s,%s,%s," . ( null === $link->customer_id ? 'NULL' : '%d' ) . ',%d)',
					...array_merge(
						array( $link->id, $link->thread_a, $link->channel_a, $link->thread_b, $link->channel_b, $link->proof ),
						null === $link->customer_id ? array() : array( $link->customer_id ),
						array( $link->linked_at->getTimestamp() )
					)
				)
			);
			$error = $this->db->last_error;
		} finally {
			$this->db->suppress_errors( $quiet );
		}
		if ( false !== $done ) {
			return 'created';
		}
		if ( ! str_contains( $error, 'Duplicate entry' ) ) {
			throw new RuntimeException( 'thread_link_failed' );
		}
		$revoked = $this->db->get_var( $this->db->prepare( "SELECT revoked_at FROM {$this->t( 'thread_links' )} WHERE thread_a=%s AND thread_b=%s", $link->thread_a, $link->thread_b ) );
		return null !== $revoked ? 'revoked' : 'exists';
	}

	/**
	 * Vínculos activos de un hilo, en cualquier extremo.
	 *
	 * @param string $thread Hilo.
	 * @return list<ThreadLink>
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function active( string $thread ): array {
		$rows = $this->db->get_results( $this->db->prepare( "SELECT * FROM {$this->t( 'thread_links' )} WHERE revoked_at IS NULL AND (thread_a=%s OR thread_b=%s) ORDER BY linked_at,id LIMIT 50", $thread, $thread ), ARRAY_A );
		if ( '' !== $this->db->last_error || ! is_array( $rows ) ) {
			throw new RuntimeException( 'thread_link_read_failed' );
		}
		return array_values( array_map( $this->hydrate( ... ), $rows ) );
	}

	/**
	 * Un vínculo por su identificador.
	 *
	 * @param string $id Vínculo.
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function find( string $id ): ?ThreadLink {
		$row = $this->db->get_row( $this->db->prepare( "SELECT * FROM {$this->t( 'thread_links' )} WHERE id=%s", $id ), ARRAY_A );
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'thread_link_read_failed' );
		}
		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/**
	 * Deshace un vínculo con una sola sentencia: gana quien lo revoca primero.
	 *
	 * @param string            $id Vínculo.
	 * @param int               $actor Persona del equipo.
	 * @param DateTimeImmutable $now Instante.
	 */
	public function revoke( string $id, int $actor, DateTimeImmutable $now ): bool {
		return 1 === $this->db->query( $this->db->prepare( "UPDATE {$this->t( 'thread_links' )} SET revoked_at=%d,revoked_by=%d WHERE id=%s AND revoked_at IS NULL", $now->getTimestamp(), $actor, $id ) );
	}

	/**
	 * Borra todos los vínculos de un hilo (borrado OPS02).
	 *
	 * @param string $thread Hilo.
	 */
	public function erase( string $thread ): int {
		$done = $this->db->query( $this->db->prepare( "DELETE FROM {$this->t( 'thread_links' )} WHERE thread_a=%s OR thread_b=%s", $thread, $thread ) );
		return false === $done ? 0 : (int) $done;
	}

	/**
	 * Inserta el intento y después cuenta: dos conexiones a la vez nunca pasan del tope.
	 *
	 * @param string            $sender Remitente (`cuenta:remitente`).
	 * @param DateTimeImmutable $now Instante.
	 * @param int               $window Ventana en segundos.
	 * @param int               $max Tope de intentos en la ventana.
	 * @return string|null Identificador del intento, o nulo si pasa del tope.
	 * @throws RuntimeException Si falla la escritura.
	 */
	public function reserve( #[\SensitiveParameter] string $sender, DateTimeImmutable $now, int $window, int $max ): ?string {
		$fp = bin2hex( $this->crypto->fingerprint( $sender, 'link_attempt:sender' ) );
		$ok = $this->db->query( $this->db->prepare( "INSERT INTO {$this->t( 'link_attempts' )} (sender_fp,at) VALUES (UNHEX(%s),%d)", $fp, $now->getTimestamp() ) );
		if ( false === $ok ) {
			throw new RuntimeException( 'link_attempt_failed' );
		}
		$id    = (int) $this->db->insert_id;
		$count = (int) $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM {$this->t( 'link_attempts' )} WHERE sender_fp=UNHEX(%s) AND at>%d", $fp, $now->getTimestamp() - $window ) );
		if ( $count > $max ) {
			$this->db->query( $this->db->prepare( "DELETE FROM {$this->t( 'link_attempts' )} WHERE id=%d", $id ) );
			return null;
		}
		return (string) $id;
	}

	/**
	 * Cierra un intento: si vinculó se borra; si no, queda como fallido.
	 *
	 * @param string $attempt Intento.
	 * @param bool   $ok Si vinculó.
	 */
	public function settle( string $attempt, bool $ok ): void {
		if ( $ok ) {
			$this->db->query( $this->db->prepare( "DELETE FROM {$this->t( 'link_attempts' )} WHERE id=%d", (int) $attempt ) );
		}
	}

	/**
	 * Borra los intentos fuera de la ventana.
	 *
	 * @param DateTimeImmutable $now Instante.
	 * @param int               $window Ventana en segundos.
	 * @param int               $limit Lote.
	 */
	public function purge( DateTimeImmutable $now, int $window, int $limit ): int {
		$done = $this->db->query( $this->db->prepare( "DELETE FROM {$this->t( 'link_attempts' )} WHERE at<=%d LIMIT %d", $now->getTimestamp() - $window, max( 1, $limit ) ) );
		return false === $done ? 0 : (int) $done;
	}

	/**
	 * Identidad de un hilo (canal, cuenta, remitente y, si está verificada, la clienta).
	 *
	 * @param string $thread Hilo.
	 * @return Identity|null Nula si no existe o fue suprimida.
	 */
	public function identity_of( string $thread ): ?Identity {
		if ( 1 !== preg_match( '/^[A-Za-z0-9-]{1,36}$/D', $thread ) ) {
			return null;
		}
		$row = $this->db->get_row(
			$this->db->prepare(
				"SELECT i.id,i.channel,i.profile_cipher,i.customer_id,CAST(i.verified_at AS CHAR) AS verified_at FROM {$this->t( 'threads' )} t JOIN {$this->t( 'identities' )} i ON i.id=t.identity_id WHERE t.id=%s",
				$thread
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) || '' === (string) $row['profile_cipher'] ) {
			return null;
		}
		try {
			$profile = json_decode( $this->crypto->decrypt( (string) $row['profile_cipher'], 'identity:' . $row['id'] ), true, 8, JSON_THROW_ON_ERROR );
			return new Identity(
				(string) $row['channel'],
				(string) $profile[0],
				(string) $profile[1],
				null === $row['customer_id'] ? null : (int) $row['customer_id'],
				null === $row['verified_at'] ? null : new DateTimeImmutable( (string) $row['verified_at'], new DateTimeZone( 'UTC' ) ),
				(string) $row['id']
			);
		} catch ( Throwable $error ) {
			unset( $error );
			return null;
		}
	}

	/**
	 * Contexto web del hilo con `customer_signed_in` y `customer_id`, que solo son verdaderos si la ruta pública de contexto
	 * recibió la cookie de la clienta con un nonce válido.
	 *
	 * @param string $thread Hilo.
	 * @return array<string,mixed>|null
	 */
	public function session_of( string $thread ): ?array {
		$identity = $this->identity_of( $thread );
		if ( null === $identity || 'web' !== $identity->channel || self::WEB_ACCOUNT !== $identity->account || 1 !== preg_match( '/^[0-9a-f]{32}$/D', $identity->subject ) ) {
			return null;
		}
		$context = ( $this->context )( $identity->subject );
		return is_array( $context ) ? $context : null;
	}

	/**
	 * Hilo de una sesión web.
	 *
	 * @param string $sid Sesión.
	 */
	public function thread_of_session( string $sid ): ?string {
		if ( 1 !== preg_match( '/^[0-9a-f]{32}$/D', $sid ) ) {
			return null;
		}
		$account = bin2hex( $this->crypto->fingerprint( self::WEB_ACCOUNT, 'account:web' ) );
		$subject = bin2hex( $this->crypto->fingerprint( $sid, 'subject:web:' . $account ) );
		$id      = $this->db->get_var(
			$this->db->prepare(
				"SELECT t.id FROM {$this->t( 'identities' )} i JOIN {$this->t( 'threads' )} t ON t.identity_id=i.id WHERE i.channel='web' AND i.account_key=UNHEX(%s) AND i.subject_key=UNHEX(%s)",
				$account,
				$subject
			)
		);
		return is_string( $id ) && '' !== $id ? $id : null;
	}

	/**
	 * Hilos con identidad verificada de una clienta.
	 *
	 * @param int $customer Cliente de WooCommerce.
	 * @return list<array{id:string,channel:string}>
	 */
	public function threads_of_customer( int $customer ): array {
		if ( $customer < 1 ) {
			return array();
		}
		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT t.id,i.channel FROM {$this->t( 'identities' )} i JOIN {$this->t( 'threads' )} t ON t.identity_id=i.id WHERE i.customer_id=%d AND i.verified_at IS NOT NULL ORDER BY t.last_activity_at DESC LIMIT 10",
				$customer
			),
			ARRAY_A
		);
		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'id'      => (string) $row['id'],
				'channel' => (string) $row['channel'],
			);
		}
		return $out;
	}

	/**
	 * Auditoría de una acción de vínculo. La referencia no cabe en el registro de cambios (solo identificadores de hilo), así que
	 * queda la acción y la persona; el vínculo mismo conserva su fecha y quien lo deshizo.
	 *
	 * @param string $action `link_code`, `link_account`, `unlink` o `erase`.
	 * @param int    $actor Persona, o cero si lo hizo el sistema.
	 * @param string $reference Referencia sin datos personales (no se guarda: ver arriba).
	 * @throws RuntimeException Si no se puede escribir.
	 */
	public function audit( string $action, int $actor, string $reference ): void {
		unset( $reference );
		$reason = preg_replace( '/[^a-z0-9_.-]/', '_', strtolower( $action ) );
		$this->work->run_or_join(
			fn() => $this->audit->append( new Change( $this->team, 'thread_link', 1, new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ), null, null, $actor > 0 ? $actor : null, substr( (string) $reason, 0, 64 ) ) )
		);
	}
}
