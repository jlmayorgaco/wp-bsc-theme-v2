<?php
/**
 * Historial cifrado de conversaciones.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Application\Data\Change;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Ports\ConversationStore;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/** Historial y lectura de conversaciones por equipo. */
final class ChatStore implements ConversationStore {
	/**
	 * Prefijo de las tablas del sitio.
	 *
	 * @var string
	 */
	private readonly string $prefix;

	/**
	 * Vincula la conexión y los servicios del mismo sitio.
	 *
	 * @param wpdb       $db Conexión compartida.
	 * @param UnitOfWork $work Transacción compartida.
	 * @param Encryption $crypto Cifrado autenticado.
	 * @param AuditStore $audit Auditoría compartida.
	 * @param Closure|null $moved Aviso `fn(string $hilo)` cuando el hilo se resuelve o pasa a una asesora (VENTA04).
	 * @throws InvalidArgumentException Si la conexión es inválida.
	 */
	public function __construct( private readonly wpdb $db, private readonly UnitOfWork $work, private readonly Encryption $crypto, private readonly AuditStore $audit, private readonly ?Closure $moved = null ) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]{1,46}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_database' );
		}
		$this->prefix = $db->prefix . 'bsc_chat_';
	}

	/**
	 * Recupera o crea la identidad de esta cuenta y canal.
	 *
	 * @param Identity $identity Identidad del canal.
	 * @throws RuntimeException Si falla la persistencia.
	 */
	public function identity( Identity $identity ): Identity {
		$key     = bin2hex( $this->crypto->fingerprint( $identity->account, 'account:' . $identity->channel ) );
		$subject = bin2hex( $this->crypto->fingerprint( $identity->subject, 'subject:' . $identity->channel . ':' . $key ) );
		$id      = self::uuid();
		$cipher  = $this->crypto->encrypt( wp_json_encode( array( $identity->account, $identity->subject ), JSON_THROW_ON_ERROR ), 'identity:' . $id );
		$table   = $this->prefix . 'identities';
		return $this->work->run_or_join(
			function () use ( $identity, $key, $subject, $id, $cipher, $table ): Identity {
				$conn = $this->work->connection_id();
				$this->write(
					$this->db->prepare(
						"INSERT INTO `{$table}` (id,channel,account_key,subject_key,profile_cipher,created_at) SELECT %s,%s,UNHEX(%s),UNHEX(%s),%s,UTC_TIMESTAMP(6) WHERE CONNECTION_ID()={$conn} ON DUPLICATE KEY UPDATE id=id",
						$id,
						$identity->channel,
						$key,
						$subject,
						$cipher
					)
				);
				$row = $this->one( $this->db->prepare( "SELECT * FROM `{$table}` WHERE channel=%s AND account_key=UNHEX(%s) AND subject_key=UNHEX(%s) FOR UPDATE", $identity->channel, $key, $subject ) );
				if ( null === $row ) {
					throw new RuntimeException( 'identity_lookup_failed' );
				}
				// Tras una supresión solo quedan las huellas de enrutamiento y las bajas.
				if ( '' === $row['profile_cipher'] && null === $row['customer_id'] && null === $row['verified_at'] ) {
					$restored = $this->crypto->encrypt( wp_json_encode( array( $identity->account, $identity->subject ), JSON_THROW_ON_ERROR ), 'identity:' . $row['id'] );
					$this->write( $this->db->prepare( "UPDATE `{$table}` SET profile_cipher=%s WHERE id=%s AND profile_cipher='' AND CONNECTION_ID()={$conn}", $restored, $row['id'] ), true );
					return new Identity( $identity->channel, $identity->account, $identity->subject, null, null, $row['id'] );
				}
				$profile = json_decode( $this->crypto->decrypt( $row['profile_cipher'], 'identity:' . $row['id'] ), true, 512, JSON_THROW_ON_ERROR );
				return new Identity( $identity->channel, $profile[0], $profile[1], isset( $row['customer_id'] ) ? (int) $row['customer_id'] : null, self::date( $row['verified_at'] ), $row['id'] );
			}
		);
	}

	/**
	 * Localiza el único hilo de una identidad del equipo.
	 *
	 * @param string $identity_id Identidad existente.
	 * @param int    $team_id Equipo inicial.
	 * @throws InvalidArgumentException Si el equipo no es válido.
	 */
	public function thread( string $identity_id, int $team_id ): Conversation {
		self::validate_id( $identity_id );
		if ( $team_id < 1 ) {
			throw new InvalidArgumentException( 'invalid_team' );
		}
		return $this->work->run_or_join(
			function () use ( $identity_id, $team_id ): Conversation {
				$threads    = $this->prefix . 'threads';
				$identities = $this->prefix . 'identities';
				$id         = self::uuid();
				$conn       = $this->work->connection_id();
				$inserted   = $this->write(
					$this->db->prepare(
						"INSERT INTO `{$threads}` (id,identity_id,team_id,state,last_activity_at) SELECT %s,id,%d,'bot',UTC_TIMESTAMP(6) FROM `{$identities}` WHERE id=%s AND CONNECTION_ID()={$conn} ON DUPLICATE KEY UPDATE id=`{$threads}`.id",
						$id,
						$team_id,
						$identity_id
					)
				);
				$row        = $this->one( $this->db->prepare( "SELECT * FROM `{$threads}` WHERE identity_id=%s FOR UPDATE", $identity_id ) );
				if ( null === $row ) {
					throw new RuntimeException( 'identity_not_found' );
				}
				if ( $team_id !== (int) $row['team_id'] ) {
						throw new DomainException( 'thread_team_mismatch' );
				}
				if ( $id === $row['id'] && 1 === $inserted ) {
					$this->audit->append( new Change( $team_id, 'thread', 1, self::now(), $id, $id ) );
				}
				return self::hydrate( $row );
			}
		);
	}

	/**
	 * Consulta un hilo del equipo autorizado.
	 *
	 * @param string $id Hilo.
	 * @param int    $team_id Equipo autorizado.
	 * @throws RuntimeException Si falla la consulta.
	 */
	public function get( string $id, int $team_id ): ?Conversation {
		self::validate_id( $id );
		$table = $this->prefix . 'threads';
		$row   = $this->one( $this->db->prepare( "SELECT * FROM `{$table}` WHERE id=%s AND team_id=%d", $id, $team_id ) );
		return null === $row ? null : self::hydrate( $row );
	}

	/**
	 * Actualiza el hilo y publica su cambio en la misma transacción.
	 *
	 * @param Conversation $thread Nueva revisión.
	 * @param int          $expected Versión anterior.
	 * @param int|null     $actor_id Agente.
	 * @throws InvalidArgumentException Si no es la siguiente revisión.
	 */
	public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void {
		self::validate_id( $thread->id );
		if ( $thread->version !== $expected + 1 ) {
			throw new InvalidArgumentException( 'invalid_version' );
		}
		$this->work->run_or_join(
			function () use ( $thread, $expected, $actor_id ): void {
				$current = $this->get( $thread->id, $thread->team_id );
				if ( null === $current || $current->identity_id !== $thread->identity_id || $current->sequence_no !== $thread->sequence_no ) {
						throw new DomainException( 'stale_thread' );
				}
				$this->update( $thread, $expected );
				if ( null !== $this->moved && $current->state !== $thread->state && ConversationState::Bot !== $thread->state ) {
					try {
						( $this->moved )( $thread->id );
					} catch ( \Throwable ) {
						// El olvido del presupuesto nunca rompe el cambio de estado; el tope caduca solo.
					}
				}
				$this->audit->append( new Change( $thread->team_id, 'thread', $thread->version, self::now(), $thread->id, $thread->id, $actor_id ) );
			}
		);
	}

	/**
	 * Registra el mensaje con la siguiente secuencia del hilo.
	 *
	 * @param string  $id Hilo.
	 * @param int     $team_id Equipo.
	 * @param Message $message Mensaje.
	 * @param int     $expected Versión anterior.
	 * @throws DomainException Si la versión o secuencia está vencida.
	 */
	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation {
		return $this->work->run_or_join(
			function () use ( $id, $team_id, $message, $expected ): Conversation {
				$current = $this->get( $id, $team_id );
				if ( null === $current ) {
						throw new DomainException( 'stale_thread' );
				}
				$current->assert_version( $expected );
				$next = $current->next_message();
				if ( $message->sequence_no !== $next->sequence_no ) {
					throw new DomainException( 'stale_sequence' );
				}
				$this->update( $next, $expected );
				$mid    = self::uuid();
				$cipher = $this->crypto->encrypt( $message->body, 'message:' . $id . ':' . $mid );
				$actor  = null === $message->actor_id ? 'NULL' : (string) $message->actor_id;
				$table  = $this->prefix . 'messages';
				$conn   = $this->work->connection_id();
				$this->write(
					$this->db->prepare(
						"INSERT INTO `{$table}` (id,thread_id,sequence_no,author,actor_id,kind,body_cipher,delivery,created_at) SELECT %s,%s,%d,%s,{$actor},%s,%s,%s,UTC_TIMESTAMP(6) WHERE CONNECTION_ID()={$conn}",
						$mid,
						$id,
						$message->sequence_no,
						$message->author,
						$message->kind,
						$cipher,
						$message->delivery->value
					),
					true
				);
				$this->audit->append( new Change( $team_id, $message->is_note() ? 'note' : 'message', $next->version, self::now(), $id, $mid, $message->actor_id ) );
				return $next;
			}
		);
	}

	/**
	 * Lee los mensajes posteriores al cursor de un equipo.
	 *
	 * @param string $id Hilo.
	 * @param int    $team_id Equipo.
	 * @param int    $after Cursor.
	 * @return list<Message> Mensajes posteriores.
	 * @throws InvalidArgumentException Si el cursor es inválido.
	 */
	public function messages( string $id, int $team_id, int $after ): array {
		self::validate_id( $id );
		if ( $after < 0 ) {
			throw new InvalidArgumentException( 'invalid_cursor' );
		}
		$m      = $this->prefix . 'messages';
		$t      = $this->prefix . 'threads';
		$rows   = $this->rows( $this->db->prepare( "SELECT m.* FROM `{$m}` m JOIN `{$t}` t ON t.id=m.thread_id WHERE t.id=%s AND t.team_id=%d AND m.sequence_no>%d ORDER BY m.sequence_no LIMIT 100", $id, $team_id, $after ) );
		$result = array();
		foreach ( $rows as $row ) {
			$result[] = new Message( (int) $row['sequence_no'], $row['author'], $row['kind'], $this->crypto->decrypt( $row['body_cipher'], 'message:' . $id . ':' . $row['id'] ), Delivery::from( $row['delivery'] ), isset( $row['actor_id'] ) ? (int) $row['actor_id'] : null );
		}
		return $result;
	}

	/**
	 * Avanza la lectura de un agente sin retroceder.
	 *
	 * @param string $id Hilo.
	 * @param int    $team_id Equipo.
	 * @param int    $agent_id Agente.
	 * @param int    $sequence Posición leída.
	 * @throws InvalidArgumentException Si el agente o la posición son inválidos.
	 */
	public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void {
		if ( $agent_id < 1 || $sequence < 0 ) {
			throw new InvalidArgumentException( 'invalid_read' );
		}
		$this->work->run_or_join(
			function () use ( $id, $team_id, $agent_id, $sequence ): void {
				$thread = $this->get( $id, $team_id );
				if ( null === $thread || $sequence > $thread->sequence_no ) {
						throw new DomainException( 'invalid_read' );
				}
				$table = $this->prefix . 'reads';
				$conn  = $this->work->connection_id();
				$this->write( $this->db->prepare( "INSERT INTO `{$table}` (thread_id,agent_id,last_sequence) SELECT %s,%d,%d WHERE CONNECTION_ID()={$conn} ON DUPLICATE KEY UPDATE last_sequence=GREATEST(last_sequence,VALUES(last_sequence))", $id, $agent_id, $sequence ) );
			}
		);
	}

	/**
	 * Consulta el cursor privado de lectura.
	 *
	 * @param string $id Hilo.
	 * @param int    $team_id Equipo.
	 * @param int    $agent_id Agente.
	 */
	public function read_position( string $id, int $team_id, int $agent_id ): int {
		self::validate_id( $id );
		$r   = $this->prefix . 'reads';
		$t   = $this->prefix . 'threads';
		$row = $this->one( $this->db->prepare( "SELECT r.last_sequence FROM `{$r}` r JOIN `{$t}` t ON t.id=r.thread_id WHERE t.id=%s AND t.team_id=%d AND r.agent_id=%d", $id, $team_id, $agent_id ) );
		return (int) ( $row['last_sequence'] ?? 0 );
	}

	/**
	 * Actualiza solo si coincide la versión almacenada.
	 *
	 * @param Conversation $thread Revisión nueva.
	 * @param int          $expected Versión anterior.
	 * @throws DomainException Si falla la comparación.
	 */
	private function update( Conversation $thread, int $expected ): void {
		$table    = $this->prefix . 'threads';
		$conn     = $this->work->connection_id();
		$owner    = null === $thread->owner_id ? 'NULL' : (string) $thread->owner_id;
		$reason   = null === $thread->reason ? 'NULL' : $this->db->prepare( '%s', $thread->reason );
		$waiting  = null === $thread->waiting_since ? 'NULL' : $this->db->prepare( '%s', self::format( $thread->waiting_since ) );
		$resolved = null === $thread->resolved_at ? 'NULL' : $this->db->prepare( '%s', self::format( $thread->resolved_at ) );
		$sql      = $this->db->prepare( "UPDATE `{$table}` SET state=%s,owner_id={$owner},version=%d,generation=%d,sequence_no=%d,reason={$reason},waiting_since={$waiting},resolved_at={$resolved},last_activity_at=UTC_TIMESTAMP(6) WHERE id=%s AND team_id=%d AND version=%d AND CONNECTION_ID()={$conn}", $thread->state->value, $thread->version, $thread->generation, $thread->sequence_no, $thread->id, $thread->team_id, $expected );
		if ( 1 !== $this->write( $sql ) ) {
			throw new DomainException( 'stale_thread' );
		}
	}

	/**
	 * Ejecuta la escritura y comprueba las filas afectadas.
	 *
	 * @param string $sql Escritura preparada.
	 * @param bool   $required Exige una fila.
	 * @throws RuntimeException Si falla la escritura.
	 */
	private function write( string $sql, bool $required = false ): int {
		$result = $this->db->query( $sql );
		if ( false === $result || ( $required && 1 !== $result ) ) {
			throw new RuntimeException( 'chat_write_failed' );
		}
		return (int) $result;
	}

	/**
	 * Lee las filas de una consulta preparada.
	 *
	 * @param string $sql Consulta preparada.
	 * @return list<array<string,mixed>> Filas.
	 * @throws RuntimeException Si falla la consulta.
	 */
	private function rows( string $sql ): array {
		$rows = $this->db->get_results( $sql, ARRAY_A );
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'chat_read_failed' );
		}
		return $rows;
	}

	/**
	 * Obtiene la primera fila si existe.
	 *
	 * @param string $sql Consulta.
	 * @return array<string,mixed>|null Fila.
	 */
	private function one( string $sql ): ?array {
		return $this->rows( $sql )[0] ?? null;
	}

	/**
	 * Reconstruye el estado de la conversación.
	 *
	 * @param array<string,mixed> $r Fila persistida.
	 */
	public static function hydrate( array $r ): Conversation {
		return new Conversation( $r['id'], $r['identity_id'], (int) $r['team_id'], ConversationState::from( $r['state'] ), isset( $r['owner_id'] ) ? (int) $r['owner_id'] : null, (int) $r['version'], (int) $r['generation'], (int) $r['sequence_no'], $r['reason'], self::date( $r['waiting_since'] ), self::date( $r['resolved_at'] ) );
	}

	/**
	 * Interpreta la fecha almacenada como UTC.
	 *
	 * @param string|null $value Fecha UTC.
	 */
	private static function date( ?string $value ): ?DateTimeImmutable {
		return null === $value ? null : new DateTimeImmutable( $value, new DateTimeZone( 'UTC' ) );
	}

	/**
	 * Convierte la fecha a UTC con precisión de microsegundos.
	 *
	 * @param DateTimeImmutable $date Fecha.
	 */
	private static function format( DateTimeImmutable $date ): string {
		return $date->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s.u' );
	}

	/** Obtiene la fecha actual en UTC. */
	private static function now(): DateTimeImmutable {
		return new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
	}

	/**
	 * Valida el identificador de la conversación.
	 *
	 * @param string $id Identificador interno.
	 * @throws InvalidArgumentException Si es inválido.
	 */
	private static function validate_id( string $id ): void {
		if ( ! preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $id ) ) {
			throw new InvalidArgumentException( 'invalid_id' );
		}
	}

	/**
	 * Genera un identificador aleatorio de versión cuatro.
	 *
	 * @throws \Random\RandomException Si falla la fuente aleatoria.
	 */
	private static function uuid(): string {
		$hex = bin2hex( random_bytes( 16 ) );
		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20 );
	}
}
